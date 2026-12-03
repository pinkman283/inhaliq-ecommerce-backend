<?php

namespace App\Services\Tracking;

use App\Models\ConversionDispatch;
use App\Models\Integration;
use App\Models\Order;
use Illuminate\Support\Facades\Http;

class Ga4MeasurementProtocolService
{
    public const LIVE_ENDPOINT = 'https://www.google-analytics.com/mp/collect';
    public const DEBUG_ENDPOINT = 'https://www.google-analytics.com/debug/mp/collect';

    public function getIntegration(): ?Integration
    {
        return Integration::where('provider', 'ga4')->first();
    }

    public function isConfigured(?Integration $integration = null): bool
    {
        $integration = $integration ?? $this->getIntegration();
        if (!$integration || !$integration->is_enabled) {
            return false;
        }

        $creds = is_array($integration->credentials) ? $integration->credentials : [];
        $measurementId = trim((string) ($creds['measurement_id'] ?? ''));
        $apiSecret = trim((string) ($creds['api_secret'] ?? ''));

        return $measurementId !== '' && $apiSecret !== '';
    }

    public function isDebugMode(?Integration $integration = null): bool
    {
        $integration = $integration ?? $this->getIntegration();
        if (!$integration) {
            return false;
        }
        $settings = is_array($integration->settings) ? $integration->settings : [];
        return (bool) ($integration->is_test_mode || ($settings['debug_mode'] ?? false));
    }

    /**
     * Build a strictly non-PII GA4 Measurement Protocol payload for an order event.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function buildOrderPayload(Order $order, string $eventName, string $eventId, array $context = []): array
    {
        $order->loadMissing('items');

        $clientId = $this->sanitizeId($order->ga_client_id);
        $sessionId = $this->sanitizeNumericSessionId($order->ga_session_id);
        $value = round((float) ($context['value'] ?? $order->total_amount ?? 0), 2);
        $currency = 'BDT';

        $params = [
            'transaction_id' => (string) $order->order_number,
            'currency' => $currency,
            'value' => $value,
            'engagement_time_msec' => 1,
            'server_event_id' => $eventId,
        ];

        if ($sessionId !== null) {
            $params['session_id'] = $sessionId;
        }

        if (in_array($eventName, [ConversionDispatch::EVENT_PURCHASE, ConversionDispatch::EVENT_ORDER_PLACED], true)) {
            $params['shipping'] = round((float) ($order->shipping_amount ?? 0), 2);
            $params['tax'] = round((float) ($order->tax_amount ?? 0), 2);
            if (!empty($order->coupon_code)) {
                $params['coupon'] = substr((string) $order->coupon_code, 0, 100);
            }
            $params['items'] = $this->mapOrderItems($order);
        } elseif ($eventName === ConversionDispatch::EVENT_REFUND) {
            // GA4 MP omits items on partial concessions/goodwill adjustments unless exact full item lines are explicitly included.
            if (!empty($context['include_items']) && !empty($context['items']) && is_array($context['items'])) {
                $params['items'] = array_values(array_slice($context['items'], 0, 100));
            }
        } else {
            // order_cancelled / delivery_failed non-revenue lifecycle signals
            if (!empty($context['reason']) && is_string($context['reason'])) {
                $params['reason'] = substr(trim($context['reason']), 0, 100);
            }
        }

        $timestampMicros = (string) (int) (microtime(true) * 1000000);

        return [
            'client_id' => $clientId,
            'timestamp_micros' => $timestampMicros,
            'non_personalized_ads' => $order->marketing_consent !== true,
            'events' => [
                [
                    'name' => $eventName,
                    'params' => $params,
                ],
            ],
        ];
    }

    /**
     * Send an order lifecycle event to GA4 Measurement Protocol.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function sendOrderEvent(
        Order $order,
        string $eventName,
        string $eventId,
        array $context = [],
        ?Integration $integration = null
    ): array {
        $integration = $integration ?? $this->getIntegration();
        if (!$this->isConfigured($integration)) {
            return [
                'ok' => false,
                'skipped_status' => ConversionDispatch::STATUS_SKIPPED_DISABLED,
                'retryable' => false,
                'http_status' => null,
                'error' => 'GA4 Measurement Protocol is disabled or missing measurement_id / api_secret.',
                'sanitized_payload' => null,
                'response_excerpt' => null,
            ];
        }

        $payload = $this->buildOrderPayload($order, $eventName, $eventId, $context);
        if (empty($payload['client_id'])) {
            return [
                'ok' => false,
                'skipped_status' => ConversionDispatch::STATUS_SKIPPED_MISSING_ID,
                'retryable' => false,
                'http_status' => null,
                'error' => 'Missing ga_client_id on order for GA4 Measurement Protocol matching.',
                'sanitized_payload' => $this->sanitizePayloadSummary($payload),
                'response_excerpt' => null,
            ];
        }

        $creds = is_array($integration->credentials) ? $integration->credentials : [];
        $measurementId = trim((string) $creds['measurement_id']);
        $apiSecret = trim((string) $creds['api_secret']);
        $debug = array_key_exists('debug', $context)
            ? (bool) $context['debug']
            : $this->isDebugMode($integration);

        $result = $this->dispatchPayload($measurementId, $apiSecret, $payload, $debug);
        $result['sanitized_payload'] = $this->sanitizePayloadSummary($payload, $debug);

        return $result;
    }

    /**
     * Verify GA4 credentials safely using Google's /debug/mp/collect validation endpoint.
     * Does not record events into live Google Analytics reports.
     *
     * @param array<string, mixed> $credentials
     * @return array<string, mixed>
     */
    public function testConnection(array $credentials): array
    {
        $measurementId = trim((string) ($credentials['measurement_id'] ?? ''));
        $apiSecret = trim((string) ($credentials['api_secret'] ?? ''));

        if ($measurementId === '' || $apiSecret === '') {
            return [
                'ok' => false,
                'http_status' => null,
                'error' => 'Both measurement_id and api_secret are required to validate GA4 Measurement Protocol.',
                'validation_messages' => [],
            ];
        }

        $payload = [
            'client_id' => '999999999.1700000000',
            'non_personalized_ads' => true,
            'events' => [
                [
                    'name' => 'page_view',
                    'params' => [
                        'engagement_time_msec' => 1,
                        'page_title' => 'Inhaliq Admin Validation Probe',
                        'debug_mode' => true,
                    ],
                ],
            ],
        ];

        return $this->dispatchPayload($measurementId, $apiSecret, $payload, true);
    }

    /**
     * Execute HTTP POST against GA4 Measurement Protocol live or debug endpoint.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function dispatchPayload(
        string $measurementId,
        string $apiSecret,
        array $payload,
        bool $debug = false
    ): array {
        $endpoint = $debug ? self::DEBUG_ENDPOINT : self::LIVE_ENDPOINT;

        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->asJson()
                ->withQueryParameters([
                    'measurement_id' => $measurementId,
                    'api_secret' => $apiSecret,
                ])
                ->post($endpoint, $payload);

            $status = $response->status();
            $body = (string) $response->body();
            $excerpt = $body !== '' ? substr($body, 0, 500) : null;
            $validationMessages = [];

            if ($debug && $response->successful()) {
                $json = $response->json();
                $validationMessages = is_array($json['validationMessages'] ?? null)
                    ? $json['validationMessages']
                    : [];

                $hasValidationFailure = !empty($validationMessages);
                return [
                    'ok' => !$hasValidationFailure,
                    'http_status' => $status,
                    'retryable' => false,
                    'debug_mode' => true,
                    'error' => $hasValidationFailure
                        ? substr(json_encode($validationMessages), 0, 400)
                        : null,
                    'response_excerpt' => $excerpt,
                    'validation_messages' => $validationMessages,
                ];
            }

            if ($response->successful()) {
                return [
                    'ok' => true,
                    'http_status' => $status,
                    'retryable' => false,
                    'debug_mode' => false,
                    'error' => null,
                    'response_excerpt' => $excerpt,
                    'validation_messages' => [],
                ];
            }

            $retryable = $status === 429 || $status >= 500;
            return [
                'ok' => false,
                'http_status' => $status,
                'retryable' => $retryable,
                'debug_mode' => $debug,
                'error' => "GA4 MP returned HTTP {$status}",
                'response_excerpt' => $excerpt,
                'validation_messages' => [],
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'http_status' => null,
                'retryable' => true,
                'debug_mode' => $debug,
                'error' => $this->redactSecrets($e->getMessage(), [$apiSecret]),
                'response_excerpt' => null,
                'validation_messages' => [],
            ];
        }
    }

    /**
     * Produce a sanitized, zero-PII diagnostic summary safe to persist in conversion_dispatches.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function sanitizePayloadSummary(array $payload, bool $debug = false): array
    {
        $event = $payload['events'][0] ?? [];
        $params = is_array($event['params'] ?? null) ? $event['params'] : [];

        return [
            'endpoint_mode' => $debug ? 'debug' : 'live',
            'event_name' => $event['name'] ?? null,
            'has_client_id' => !empty($payload['client_id']),
            'has_session_id' => isset($params['session_id']),
            'transaction_id' => $params['transaction_id'] ?? null,
            'currency' => $params['currency'] ?? 'BDT',
            'value' => $params['value'] ?? 0,
            'item_count' => is_array($params['items'] ?? null) ? count($params['items']) : 0,
            'non_personalized_ads' => (bool) ($payload['non_personalized_ads'] ?? true),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function mapOrderItems(Order $order): array
    {
        $items = [];
        foreach ($order->items->take(100)->values() as $idx => $item) {
            $entry = [
                'item_id' => (string) ($item->product_id ?? $item->id),
                'item_name' => substr((string) ($item->product_name ?: 'Product'), 0, 100),
                'price' => round((float) ($item->unit_price ?? 0), 2),
                'quantity' => max(1, (int) ($item->quantity ?? 1)),
                'index' => $idx + 1,
            ];
            if (!empty($item->variant_name)) {
                $entry['item_variant'] = substr((string) $item->variant_name, 0, 100);
            }
            $items[] = $entry;
        }
        return $items;
    }

    private function sanitizeId(?string $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = trim($value);
        if ($clean === '' || !preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $clean)) {
            return null;
        }
        return $clean;
    }

    private function sanitizeNumericSessionId(?string $value): ?int
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = trim($value);
        if (!preg_match('/^\d{3,20}$/', $clean)) {
            return null;
        }
        return (int) $clean;
    }

    /**
     * @param array<int, string> $secrets
     */
    private function redactSecrets(string $message, array $secrets): string
    {
        $clean = $message;
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $clean = str_replace($secret, '[REDACTED]', $clean);
            }
        }
        return substr($clean, 0, 400);
    }
}
