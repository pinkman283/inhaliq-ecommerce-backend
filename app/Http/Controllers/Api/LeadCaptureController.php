<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Services\OrderAttributionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeadCaptureController extends Controller
{
    public function capture(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lead_id' => 'nullable|integer',
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:50',
            'email' => 'nullable|string|email|max:255',
            'address' => 'nullable|string|max:1000',
            'city' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:50',
            'cart_items' => 'nullable|array',
            'total_amount' => 'nullable|numeric|min:0',
            ...OrderAttributionService::attributionValidationRules(),
        ]);

        $user = $request->user('sanctum');
        $lead = null;

        // 1. If lead_id is supplied, verify ownership to prevent unauthenticated IDOR tampering
        if (!empty($validated['lead_id'])) {
            $candidate = Lead::where('id', $validated['lead_id'])
                ->where('status', '!=', 'converted')
                ->first();

            if ($candidate) {
                $isOwner = false;
                if ($user && $candidate->user_id && (int) $candidate->user_id === (int) $user->id) {
                    $isOwner = true;
                } elseif (!empty($candidate->phone) && preg_replace('/\D/', '', (string) $candidate->phone) === preg_replace('/\D/', '', (string) $validated['phone'])) {
                    $isOwner = true;
                } elseif (!empty($validated['email']) && !empty($candidate->email) && strtolower(trim($candidate->email)) === strtolower(trim($validated['email']))) {
                    $isOwner = true;
                }

                if ($isOwner) {
                    $lead = $candidate;
                } else {
                    return response()->json([
                        'message' => 'Unauthorized to update this lead.',
                    ], 403);
                }
            }
        }

        // 2. Otherwise, look for a recent unconverted lead matching phone (within last 4 hours)
        if (!$lead) {
            $lead = Lead::where('phone', $validated['phone'])
                ->where('status', '!=', 'converted')
                ->where('created_at', '>=', Carbon::now()->subHours(4))
                ->latest()
                ->first();
        }

        $attribution = OrderAttributionService::resolveForLead($request, $validated);

        $leadData = [
            'name' => $validated['name'],
            'phone' => $validated['phone'],
            'email' => $validated['email'] ?? ($lead ? $lead->email : null),
            'address' => $validated['address'] ?? ($lead ? $lead->address : null),
            'city' => $validated['city'] ?? ($lead ? $lead->city : null),
            'postal_code' => $validated['postal_code'] ?? ($lead ? $lead->postal_code : null),
            'cart_items' => $validated['cart_items'] ?? ($lead ? $lead->cart_items : []),
            'total_amount' => $validated['total_amount'] ?? ($lead ? $lead->total_amount : 0.00),
            'user_id' => $user ? $user->id : ($lead ? $lead->user_id : null),
            'source' => 'checkout_abandonment',
            'acquisition_channel' => ($attribution['acquisition_channel'] !== 'direct' || !$lead)
                ? $attribution['acquisition_channel']
                : ($lead->acquisition_channel ?? $attribution['acquisition_channel']),
            'utm_source' => $attribution['utm_source'] ?? ($lead?->utm_source),
            'utm_medium' => $attribution['utm_medium'] ?? ($lead?->utm_medium),
            'utm_campaign' => $attribution['utm_campaign'] ?? ($lead?->utm_campaign),
            'utm_term' => $attribution['utm_term'] ?? ($lead?->utm_term),
            'utm_content' => $attribution['utm_content'] ?? ($lead?->utm_content),
            'fbclid' => $attribution['fbclid'] ?? ($lead?->fbclid),
            'gclid' => $attribution['gclid'] ?? ($lead?->gclid),
            'ttclid' => $attribution['ttclid'] ?? ($lead?->ttclid),
            'referrer_host' => $attribution['referrer_host'] ?? ($lead?->referrer_host),
            'landing_page' => $attribution['landing_page'] ?? ($lead?->landing_page),
            'first_touch_channel' => $lead?->first_touch_channel ?? $attribution['first_touch_channel'],
            'first_touch_source' => $lead?->first_touch_source ?? $attribution['first_touch_source'],
            'first_touch_campaign' => $lead?->first_touch_campaign ?? $attribution['first_touch_campaign'],
            'first_touch_landing_page' => $lead?->first_touch_landing_page ?? $attribution['first_touch_landing_page'],
            'first_touch_at' => $lead?->first_touch_at ?? $attribution['first_touch_at'],
            'last_touch_at' => $attribution['last_touch_at'] ?? ($lead?->last_touch_at),
        ];

        if ($lead) {
            $lead->update($leadData);
        } else {
            $leadData['status'] = 'new';
            $lead = Lead::create($leadData);

            // Notify authorized staff & admins of new incoming lead
            \App\Services\AdminNotificationService::notifyNewLead($lead);
        }

        return response()->json([
            'message' => 'Checkout lead captured successfully',
            'lead_id' => $lead->id,
            'status' => $lead->status,
        ]);
    }
}
