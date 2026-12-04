<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderTimelineEvent;
use Illuminate\Support\Collection;

class OrderTimelineService
{
    /**
     * Record an authoritative milestone event on an order.
     */
    public static function recordEvent(
        Order|int $order,
        string $eventType,
        string $title,
        ?string $description = null,
        ?string $actorName = null,
        string $iconType = 'check',
        array $metadata = []
    ): OrderTimelineEvent {
        $orderId = $order instanceof Order ? $order->id : $order;

        return OrderTimelineEvent::create([
            'order_id' => $orderId,
            'event_type' => $eventType,
            'title' => $title,
            'description' => $description,
            'actor_name' => $actorName ?? (auth()->user()?->name ?? 'System'),
            'icon_type' => $iconType,
            'metadata' => $metadata,
        ]);
    }

    /**
     * Retrieve the complete chronological timeline for an order.
     * Merges recorded timeline events with any shipment, return, and audit log milestones.
     */
    public static function getTimeline(Order $order): Collection
    {
        $order->loadMissing(['shipments', 'returns.items']);

        $recordedEvents = $order->timelineEvents()->orderBy('created_at', 'asc')->get();

        // If no explicit timeline events exist yet for this order (legacy/seed order), synthesize milestones
        if ($recordedEvents->isEmpty()) {
            self::seedLegacyMilestones($order);
            $recordedEvents = $order->timelineEvents()->orderBy('created_at', 'asc')->get();
        }

        return $recordedEvents;
    }

    /**
     * Retrieve a complete chronological timeline strictly in read-only memory without mutating the database.
     * Uses recorded OrderTimelineEvents when present, and falls back to synthesized historical milestones.
     */
    public static function buildReadOnlyTimeline(Order $order): Collection
    {
        $order->loadMissing(['timelineEvents', 'shipments', 'returns.items']);

        $recordedEvents = $order->timelineEvents->sortBy('created_at')->values();
        if ($recordedEvents->isNotEmpty()) {
            return $recordedEvents;
        }

        $synthetic = collect();
        $seq = -1;

        foreach (self::synthesizeMilestonePayloads($order) as $item) {
            $event = new OrderTimelineEvent([
                'order_id' => $order->id,
                'event_type' => $item['event_type'],
                'title' => $item['title'],
                'description' => $item['description'],
                'actor_name' => $item['actor_name'],
                'icon_type' => $item['icon_type'],
                'metadata' => $item['metadata'],
            ]);
            $event->setAttribute('id', $seq--);
            $event->setAttribute('created_at', $item['created_at']);
            $synthetic->push($event);
        }

        return $synthetic->sortBy('created_at')->values();
    }

    /**
     * Build normalized milestone descriptors for legacy/unseeded orders without persisting them.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function synthesizeMilestonePayloads(Order $order): array
    {
        $milestones = [];

        // 1. Order Placed
        $milestones[] = [
            'event_type' => 'order_placed',
            'title' => 'Order Placed',
            'description' => "Customer placed order for " . count($order->items ?? []) . " item(s). Net Collectible: ৳" . number_format((float) $order->total_amount, 2),
            'actor_name' => $order->customer_name ?: 'Customer',
            'icon_type' => 'check',
            'metadata' => ['order_number' => $order->order_number],
            'created_at' => $order->created_at,
        ];

        // 2. Confirmed / Processing
        if (in_array($order->order_status, ['confirmed', 'processing', 'shipped', 'delivered', 'returned', 'rto'])) {
            $milestones[] = [
                'event_type' => 'confirmed',
                'title' => 'Order Confirmed',
                'description' => 'Order confirmed and released for fulfillment.',
                'actor_name' => 'Operations Staff',
                'icon_type' => 'check',
                'metadata' => [],
                'created_at' => $order->created_at,
            ];
        }

        // 3. Shipments
        foreach ($order->shipments as $shipment) {
            $milestones[] = [
                'event_type' => 'courier_booked',
                'title' => "Courier Booked ({$shipment->provider})",
                'description' => "Consignment ID: {$shipment->consignment_id}, Tracking: {$shipment->tracking_code}",
                'actor_name' => 'Logistics',
                'icon_type' => 'truck',
                'metadata' => ['consignment_id' => $shipment->consignment_id, 'tracking_code' => $shipment->tracking_code, 'provider' => $shipment->provider],
                'created_at' => $shipment->booked_at ?? $shipment->created_at ?? $order->shipped_at ?? $order->created_at,
            ];

            if (in_array($shipment->status, ['picked_up', 'in_transit', 'out_for_delivery', 'delivered', 'returned'])) {
                $milestones[] = [
                    'event_type' => 'picked_up',
                    'title' => 'Parcel Picked Up by Courier',
                    'description' => "Package received at {$shipment->provider} hub and in transit.",
                    'actor_name' => ucfirst((string) $shipment->provider),
                    'icon_type' => 'truck',
                    'metadata' => ['tracking_code' => $shipment->tracking_code],
                    'created_at' => $shipment->picked_up_at ?? $shipment->in_transit_at ?? $shipment->created_at ?? $order->created_at,
                ];
            }

            if (in_array($shipment->status, ['out_for_delivery', 'delivered'])) {
                $milestones[] = [
                    'event_type' => 'out_for_delivery',
                    'title' => 'Out for Delivery',
                    'description' => 'Rider assigned for delivery to customer shipping address.',
                    'actor_name' => ucfirst((string) $shipment->provider),
                    'icon_type' => 'truck',
                    'metadata' => [],
                    'created_at' => $shipment->out_for_delivery_at ?? $shipment->created_at ?? $order->created_at,
                ];
            }

            if ($shipment->status === 'delivered') {
                $milestones[] = [
                    'event_type' => 'delivered',
                    'title' => 'Delivered to Customer',
                    'description' => 'Customer accepted delivery and COD settled.',
                    'actor_name' => ucfirst((string) $shipment->provider),
                    'icon_type' => 'check',
                    'metadata' => [],
                    'created_at' => $shipment->delivered_at ?? $order->delivered_at ?? $shipment->updated_at ?? $order->created_at,
                ];
            }

            if (in_array($shipment->status, ['delivery_failed', 'returned', 'return_in_transit'])) {
                $milestones[] = [
                    'event_type' => 'customer_refused',
                    'title' => 'Customer Refused / Delivery Failed',
                    'description' => $shipment->failure_reason ?: 'Customer could not be reached or refused parcel at doorstep.',
                    'actor_name' => ucfirst((string) $shipment->provider),
                    'icon_type' => 'alert',
                    'metadata' => [],
                    'created_at' => $shipment->updated_at ?? $order->created_at,
                ];
                $milestones[] = [
                    'event_type' => 'rto_initiated',
                    'title' => 'RTO Initiated',
                    'description' => 'Courier initiated Return to Origin (RTO) to merchant warehouse.',
                    'actor_name' => ucfirst((string) $shipment->provider),
                    'icon_type' => 'rotate',
                    'metadata' => [],
                    'created_at' => $shipment->returned_at ?? $shipment->updated_at ?? $order->created_at,
                ];
            }
        }

        // 4. Returns & QC
        foreach ($order->returns as $return) {
            $milestones[] = [
                'event_type' => 'returned_to_warehouse',
                'title' => "Returned to Warehouse (Return #{$return->return_number})",
                'description' => 'Parcel arrived at warehouse intake dock for inspection.',
                'actor_name' => 'Intake Dock',
                'icon_type' => 'rotate',
                'metadata' => ['return_number' => $return->return_number],
                'created_at' => $return->received_at ?? $return->created_at ?? $order->created_at,
            ];

            if (in_array($return->status, ['qc_completed', 'resolved'])) {
                $milestones[] = [
                    'event_type' => 'qc_completed',
                    'title' => 'Quality Control (QC) Completed',
                    'description' => "Inspected {$return->items->count()} item(s). Disposition finalized.",
                    'actor_name' => 'QC Inspector',
                    'icon_type' => 'check',
                    'metadata' => ['return_number' => $return->return_number],
                    'created_at' => $return->inspected_at ?? $return->updated_at ?? $order->created_at,
                ];
            }
        }

        // 5. Cancelled
        if ($order->order_status === 'cancelled') {
            $milestones[] = [
                'event_type' => 'cancelled',
                'title' => 'Order Cancelled',
                'description' => $order->notes ?: 'Order cancelled and inventory restored.',
                'actor_name' => 'Admin',
                'icon_type' => 'x',
                'metadata' => [],
                'created_at' => $order->updated_at ?? $order->created_at,
            ];
        }

        return $milestones;
    }

    /**
     * Synthesize timeline milestones for existing orders without recorded events.
     */
    protected static function seedLegacyMilestones(Order $order): void
    {
        foreach (self::synthesizeMilestonePayloads($order) as $item) {
            self::recordEvent(
                order: $order,
                eventType: $item['event_type'],
                title: $item['title'],
                description: $item['description'],
                actorName: $item['actor_name'],
                iconType: $item['icon_type'],
                metadata: $item['metadata']
            );
        }
    }
}
