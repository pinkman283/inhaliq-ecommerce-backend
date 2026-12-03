<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StorefrontPageView;
use App\Models\TrafficSession;
use App\Services\DeviceInfoService;
use App\Services\OrderAttributionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TelemetryController extends Controller
{
    /**
     * Record a storefront page view and visitor session
     */
    public function recordPageView(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]{8,64}$/'],
            'visitor_id' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_-]{8,64}$/'],
            'url_path' => ['required', 'string', 'max:250'],
            'page_title' => ['nullable', 'string', 'max:250'],
            'referrer' => ['nullable', 'string', 'max:500'],
            'utm_source' => ['nullable', 'string', 'max:100'],
            'utm_medium' => ['nullable', 'string', 'max:100'],
            'utm_campaign' => ['nullable', 'string', 'max:100'],
            'utm_term' => ['nullable', 'string', 'max:150'],
            'utm_content' => ['nullable', 'string', 'max:150'],
            'fbclid' => ['nullable', 'string', 'max:160'],
            'gclid' => ['nullable', 'string', 'max:160'],
            'gbraid' => ['nullable', 'string', 'max:160'],
            'wbraid' => ['nullable', 'string', 'max:160'],
            'ttclid' => ['nullable', 'string', 'max:160'],
            'device_type' => ['nullable', 'string', 'in:mobile,desktop,tablet'],
            'ga_client_id' => ['nullable', 'string', 'max:64'],
            'ga_session_id' => ['nullable', 'string', 'max:64'],
        ]);

        $userAgent = (string) ($request->userAgent() ?: '');

        // Ignore obvious automated search/preview crawlers without writing synthetic traffic
        if ($userAgent !== '' && preg_match('/(googlebot|bingbot|baiduspider|yandexbot|slurp|duckduckbot|ahrefsbot|semrushbot|mj12bot|facebookexternalhit)/i', $userAgent)) {
            return response()->json([
                'success' => true,
                'recorded' => false,
                'reason' => 'bot_ignored',
            ]);
        }

        $sessionId = $validated['session_id'] ?? Str::uuid()->toString();
        $visitorId = $validated['visitor_id'] ?? $sessionId;

        // Sanitize URL path: strip scheme, host, query strings, fragments, control characters
        $rawPath = trim((string) $validated['url_path']);
        if (preg_match('/^(javascript|data|vbscript):/i', $rawPath)) {
            return response()->json(['message' => 'Invalid URL path.'], 422);
        }
        $parsedPath = parse_url($rawPath, PHP_URL_PATH);
        $cleanPath = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : '/';
        $cleanPath = preg_replace('/[\x00-\x1F\x7F<>]/', '', $cleanPath) ?: '/';
        if (!str_starts_with($cleanPath, '/')) {
            $cleanPath = '/' . ltrim($cleanPath, '/');
        }
        $cleanPath = substr($cleanPath, 0, 250);

        $rawTitle = strip_tags((string) ($validated['page_title'] ?? 'Storefront'));
        $pageTitle = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $rawTitle) ?? '');
        $pageTitle = substr($pageTitle !== '' ? $pageTitle : 'Storefront', 0, 250);

        // Sanitize referrer to safe external origin+path (strip query tokens & same-host referrers)
        $cleanReferrer = $this->sanitizeReferrer($validated['referrer'] ?? null, $request->getHost());

        $utmSource = OrderAttributionService::sanitizeToken($validated['utm_source'] ?? null);
        $utmMedium = OrderAttributionService::sanitizeToken($validated['utm_medium'] ?? null);
        $utmCampaign = OrderAttributionService::sanitizeToken($validated['utm_campaign'] ?? null);
        $utmTerm = OrderAttributionService::sanitizeToken($validated['utm_term'] ?? null, 150);
        $utmContent = OrderAttributionService::sanitizeToken($validated['utm_content'] ?? null, 150);
        $fbclid = OrderAttributionService::sanitizeToken($validated['fbclid'] ?? null, 160);
        $gclid = OrderAttributionService::sanitizeToken(
            $validated['gclid'] ?? ($validated['gbraid'] ?? ($validated['wbraid'] ?? null)),
            160
        );
        $ttclid = OrderAttributionService::sanitizeToken($validated['ttclid'] ?? null, 160);

        $domain = OrderAttributionService::extractHost($request->header('X-Event-Source-Url'))
            ?? OrderAttributionService::extractHost($request->header('Origin'))
            ?? OrderAttributionService::extractHost($request->getHost())
            ?? 'www.inhaliq.com';

        // Detect coarse device, OS, and browser cleanly from UA and optional validated hint
        $deviceInfo = DeviceInfoService::parse($userAgent, $validated['device_type'] ?? null);
        $deviceType = $deviceInfo['device_type'] ?? 'desktop';
        $gaClientId = DeviceInfoService::sanitizeGaId($validated['ga_client_id'] ?? null);
        $gaSessionId = DeviceInfoService::sanitizeGaId($validated['ga_session_id'] ?? null);

        // Determine Acquisition Channel
        $channel = OrderAttributionService::determineDisplayChannel(
            $cleanReferrer,
            $utmSource,
            $utmMedium,
            $fbclid,
            $gclid,
            $ttclid
        );

        // Determine Page Type
        $pageType = $this->determinePageType($cleanPath);

        // Create or retrieve session safely
        TrafficSession::firstOrCreate(
            ['session_id' => $sessionId],
            [
                'visitor_id' => $visitorId,
                'ip_address' => $request->ip(),
                'user_agent' => substr(preg_replace('/[\x00-\x1F\x7F]/', '', $userAgent) ?? '', 0, 500),
                'device_type' => $deviceType,
                'os' => $deviceInfo['os'],
                'browser' => $deviceInfo['browser'],
                'channel' => $channel,
                'referrer_source' => $cleanReferrer ? substr($cleanReferrer, 0, 250) : 'Direct',
                'landing_page' => $cleanPath,
                'utm_source' => $utmSource,
                'utm_medium' => $utmMedium,
                'utm_campaign' => $utmCampaign,
                'utm_term' => $utmTerm,
                'utm_content' => $utmContent,
                'ttclid' => $ttclid,
                'ga_client_id' => $gaClientId,
                'ga_session_id' => $gaSessionId,
                'domain' => substr($domain, 0, 150),
            ]
        );

        // Short-window deduplication for rapid duplicate pageview triggers (same session + URL within 5s)
        $isDuplicate = StorefrontPageView::where('session_id', $sessionId)
            ->where('url_path', $cleanPath)
            ->where('created_at', '>=', now()->subSeconds(5))
            ->exists();

        if ($isDuplicate) {
            return response()->json([
                'success' => true,
                'recorded' => false,
                'deduplicated' => true,
                'session_id' => $sessionId,
                'visitor_id' => $visitorId,
                'channel' => $channel,
            ]);
        }

        StorefrontPageView::create([
            'session_id' => $sessionId,
            'visitor_id' => $visitorId,
            'url_path' => $cleanPath,
            'page_title' => $pageTitle,
            'page_type' => $pageType,
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'recorded' => true,
            'session_id' => $sessionId,
            'visitor_id' => $visitorId,
            'channel' => $channel,
        ]);
    }

    private function sanitizeReferrer(?string $rawReferrer, ?string $currentHost): ?string
    {
        if (!is_string($rawReferrer) || trim($rawReferrer) === '') {
            return null;
        }
        $parsed = parse_url(trim($rawReferrer));
        if (!is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            return null;
        }
        $scheme = strtolower($parsed['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $host = strtolower($parsed['host']);
        if ($currentHost && $host === strtolower($currentHost)) {
            return null;
        }
        $path = isset($parsed['path']) ? (preg_replace('/[\x00-\x1F\x7F<>]/', '', $parsed['path']) ?? '') : '';
        return substr("{$scheme}://{$host}{$path}", 0, 250);
    }

    private function determinePageType(string $path): string
    {
        $p = strtolower(trim($path, '/'));
        if ($p === '' || $p === 'home') {
            return 'Home';
        }
        if (str_starts_with($p, 'category/') || str_starts_with($p, 'categories/')) {
            return 'Category';
        }
        if (str_starts_with($p, 'subcategory/')) {
            return 'Subcategory';
        }
        if (str_starts_with($p, 'child-category/')) {
            return 'Child Category';
        }
        if (str_starts_with($p, 'products/') || str_starts_with($p, 'product/')) {
            return 'Product';
        }
        if ($p === 'products') {
            return 'Catalog';
        }
        if (str_starts_with($p, 'brand/') || str_starts_with($p, 'brands')) {
            return 'Brand';
        }
        if (str_starts_with($p, 'blog')) {
            return 'Blog';
        }
        if (str_starts_with($p, 'checkout') || str_starts_with($p, 'order-confirmed')) {
            return 'Checkout';
        }
        return 'Other';
    }
}
