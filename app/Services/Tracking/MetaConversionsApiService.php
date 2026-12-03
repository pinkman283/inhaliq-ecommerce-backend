<?php

namespace App\Services\Tracking;

use App\Models\ConversionDispatch;
use App\Models\Integration;
use App\Models\Order;
use Illuminate\Support\Facades\Http;

class MetaConversionsApiService
{
    private const EVENT_NAME_MAP = [
        ConversionDispatch::EVENT_PURCHASE => 'Purchase',
        ConversionDispatch::EVENT_ORDER_PLACED => 'OrderPlaced',
        ConversionDispatch::EVENT_ORDER_CANCELLED => 'OrderCancelled',
        ConversionDispatch::EVENT_DELIVERY_FAILED => 'DeliveryFailed',
    ];

    public function getIntegration(): ?Integration
    {
        return Integration::where('provider', 'meta_pixel')->first();
    }

    public function getGraphVersion(): string
    {
        $raw = (string) config('services.meta.graph_version', 'v26.0');
        $clean = trim($raw);
        if (!preg_match('/^v\d+\.\d+$/', $clean)) {
            return 'v26.0';
        }
        return $clean;
    }

    public function isConfigured(?Integration $integration = null): bool
    {
        $integration = $integration ?? $this->getIntegration();
        if (!$integration || !$integration->is_enabled) {
            return false;
        }

        $creds = is_array($integration->credentials) ? $integration->credentials : [];
        $pixelId = trim((string) ($creds['pixel_id'] ?? ''));
        $accessToken = trim((string) ($creds['access_token'] ?? ''));

        return $pixelId !== '' && $accessToken !== '';
    }

    public static function mapEventName(string $canonicalEventName): ?string
    {
        return self::EVENT_NAME_MAP[$canonicalEventName] ?? null;
    }

    public static function normalizeAndHashEmail(?string $email): ?string
    {
        if (!is_string($email)) {
            return null;
        }
        $clean = strtolower(trim($email));
        if ($clean === '' || !filter_var($clean, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        if (str_ends_with($clean, '@guest.store') || str_ends_with($clean, '@guest.local')) {
            return null;
        }
        return hash('sha256', $clean);
    }

    public static function normalizeAndHashPhone(?string $phone): ?string
    {
        if (!is_string($phone)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        // Normalize standard 11-digit Bangladesh local mobile numbers (01XXXXXXXXX -> 8801XXXXXXXXX)
        if (strlen($digits) === 11 && str_starts_with($digits, '01')) {
            $digits = '880' . substr($digits, 1);
        }
        if (strlen($digits) < 7 || strlen($digits) > 16) {
            return null;
        }
        return hash('sha256', $digits);
    }

    public static function normalizeAndHashText(?string $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = strtolower(trim(preg_replace('/\s+/', '', $value) ?? ''));
        if ($clean === '') {
            return null;
        }
        return hash('sha256', $clean);
    }

    public static function normalizeAndHashCountry(?string $country): ?string
    {
        if (!is_string($country)) {
            return null;
        }
        $clean = strtolower(trim($country));
        if ($clean === '') {
            return null;
        }
        $iso = match ($clean) {
            'bangladesh', 'bd' => 'bd',
            default => strlen($clean) === 2 ? $clean : null,
        };
        return $iso ? hash('sha256', $iso) : null;
    }

    /**
     * Build Meta CAPI user_data block ONLY when marketing consent is explicitly true.
     * Returns empty array when consent is missing/false.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function buildUserData(Order $order, array $context = []): array
    {
        if ($order->marketing_consent !== true) {
            return [];
        }

        $userData = [];

        $em = self::normalizeAndHashEmail($order->customer_email);
        if ($em) {
            $userData['em'] = [$em];
        }

        $ph = self::normalizeAndHashPhone($order->customer_phone);
        if ($ph) {
            $userData['ph'] = [$ph];
        }

        $nameParts = preg_split('/\s+/', trim((string) ($order->customer_name ?? ''))) ?: [];
        if (!empty($nameParts[0])) {
            $fn = self::normalizeAndHashText($nameParts[0]);
            if ($fn) {
                $userData['fn'] = [$fn];
            }
        }
        if (count($nameParts) > 1) {
            $ln = self::normalizeAndHashText(end($nameParts));
            if ($ln) {
                $userData['ln'] = [$ln];
            }
        }

        $shipping = is_array($order->shipping_address) ? $order->shipping_address : [];
        $ct = self::normalizeAndHashText($shipping['city'] ?? null);
        if ($ct) {
            $userData['ct'] = [$ct];
        }
        $country = self::normalizeAndHashCountry($shipping['country'] ?? 'Bangladesh');
        if ($country) {
            $userData['country'] = [$country];
        }

        if ($order->user_id) {
            $userData['external_id'] = [hash('sha256', 'user_' . $order->user_id)];
        }

        if (is_string($order->fbp) && preg_match('/^fb\.\d+\.\d+\.[a-zA-Z0-9_-]{3,80}$/', $order->fbp)) {
            $userData['fbp'] = $order->fbp;
        }

        if (is_string($order->fbclid) && trim($order->fbclid) !== '') {
            $tsMs = $order->last_touch_at
                ? $order->last_touch_at->getTimestampMs()
                : ($order->created_at ? $order->created_at->getTimestampMs() : (int) (microtime(true) * 1000));
            $userData['fbc'] = 'fb.1.' . $tsMs . '.' . trim($order->fbclid);
        }

        if (is_string($order->ip_address) && filter_var($order->ip_address, FILTER_VALIDATE_IP)) {
            $userData['client_ip_address'] = $order->ip_address;
        }

        if (!empty($context['user_agent']) && is_string($context['user_agent'])) {
            $userData['client_user_agent'] = substr(trim($context['user_agent']), 0, 255);
        }

        return $userData;
    }

    /**
     * Build outbound Meta CAPI request body.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function buildOrderPayload(
        Order $order,
        string $canonicalEventName,
        string $eventId,
        array $context = [],
        ?Integration $integration = null
    ): array {
        $order->loadMissing('items');
        $metaEventName = self::mapEventName($canonicalEventName) ?? $canonicalEventName;
        $value = round((float) ($context['value'] ?? $order->total_amount ?? 0), 2);

        $contents = [];
        $contentIds = [];
        $numItems = 0;
        foreach ($order->items->take(100) as $item) {
            $qty = max(1, (int) ($item->quantity ?? 1));
            $id = (string) ($item->product_id ?? $item->id);
            $contentIds[] = $id;
            $numItems += $qty;
            $contents[] = [
                'id' => $id,
                'quantity' => $qty,
                'item_price' => round((float) ($item->unit_price ?? 0), 2),
            ];
        }

        $eventTime = time();
        if ($canonicalEventName === ConversionDispatch::EVENT_PURCHASE && $order->delivered_at) {
            // Keep event_time fresh within Meta 7-day window; fallback to now if older
            $candidate = $order->delivered_at->getTimestamp();
            if (($eventTime - $candidate) <= 6 * 86400 && $candidate <= $eventTime) {
                $eventTime = $candidate;
            }
        }

        $eventData = [
            'event_name' => $metaEventName,
            'event_time' => $eventTime,
            'event_id' => $eventId,
            'action_source' => 'website',
            'user_data' => $this->buildUserData($order, $context),
            'custom_data' => [
                'currency' => 'BDT',
                'value' => $value,
                'order_id' => (string) $order->order_number,
                'content_type' => 'product',
                'content_ids' => $contentIds,
                'contents' => $contents,
                'num_items' => $numItems,
            ],
        ];

        $eventSourceUrl = $this->buildEventSourceUrl($order);
        if ($eventSourceUrl !== null) {
            $eventData['event_source_url'] = $eventSourceUrl;
        }

        if (!empty($context['reason']) && is_string($context['reason'])) {
            $eventData['custom_data']['reason'] = substr(trim($context['reason']), 0, 100);
        }

        $body = [
            'data' => [$eventData],
        ];

        $integration = $integration ?? $this->getIntegration();
        if ($integration && $integration->is_test_mode) {
            $creds = is_array($integration->credentials) ? $integration->credentials : [];
            $settings = is_array($integration->settings) ? $integration->settings : [];
            $testEventCode = trim((string) ($creds['test_event_code'] ?? $settings['test_event_code'] ?? ''));
            if ($testEventCode !== '') {
                $body['test_event_code'] = substr($testEventCode, 0, 80);
            }
        }

        return $body;
    }

    /**
     * Dispatch a canonical order lifecycle event to Meta Conversions API.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function sendOrderEvent(
        Order $order,
        string $canonicalEventName,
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
                'error' => 'Meta CAPI is disabled or missing pixel_id / access_token.',
                'sanitized_payload' => null,
                'response_excerpt' => null,
            ];
        }

        if ($order->marketing_consent !== true) {
            return [
                'ok' => false,
                'skipped_status' => ConversionDispatch::STATUS_SKIPPED_NO_CONSENT,
                'retryable' => false,
                'http_status' => null,
                'error' => 'Marketing consent not granted on order.',
                'sanitized_payload' => null,
                'response_excerpt' => null,
            ];
        }

        $payload = $this->buildOrderPayload($order, $canonicalEventName, $eventId, $context, $integration);
        $userData = $payload['data'][0]['user_data'] ?? [];
        if (empty($userData)) {
            return [
                'ok' => false,
                'skipped_status' => ConversionDispatch::STATUS_SKIPPED_MISSING_ID,
                'retryable' => false,
                'http_status' => null,
                'error' => 'Insufficient matched user identifiers for Meta CAPI.',
                'sanitized_payload' => $this->sanitizePayloadSummary($payload),
                'response_excerpt' => null,
            ];
        }

        $creds = is_array($integration->credentials) ? $integration->credentials : [];
        $pixelId = trim((string) $creds['pixel_id']);
        $accessToken = trim((string) $creds['access_token']);

        $result = $this->dispatchPayload($pixelId, $accessToken, $payload);
        $result['sanitized_payload'] = $this->sanitizePayloadSummary($payload);

        return $result;
    }

    /**
     * Test Meta Conversions API credentials by dispatching a diagnostic Ping event.
     * Requires test_event_code to keep Meta Events Manager diagnostics isolated when configured.
     *
     * @param array<string, mixed> $credentials
     * @return array<string, mixed>
     */
    public function testConnection(array $credentials, bool $isTestMode = true): array
    {
        $pixelId = trim((string) ($credentials['pixel_id'] ?? ''));
        $accessToken = trim((string) ($credentials['access_token'] ?? ''));
        $testEventCode = trim((string) ($credentials['test_event_code'] ?? ''));

        if ($pixelId === '' || $accessToken === '') {
            return [
                'ok' => false,
                'http_status' => null,
                'error' => 'Both pixel_id and access_token are required to test Meta Conversions API.',
            ];
        }

        $payload = [
            'data' => [
                [
                    'event_name' => 'InhaliqDiagnosticPing',
                    'event_time' => time(),
                    'event_id' => 'diag_' . bin2hex(random_bytes(8)),
                    'action_source' => 'website',
                    'user_data' => [
                        'country' => [hash('sha256', 'bd')],
                        'external_id' => [hash('sha256', 'inhaliq_admin_probe')],
                    ],
                ],
            ],
        ];

        if ($isTestMode && $testEventCode !== '') {
            $payload['test_event_code'] = substr($testEventCode, 0, 80);
        }

        return $this->dispatchPayload($pixelId, $accessToken, $payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function dispatchPayload(string $pixelId, string $accessToken, array $payload): array
    {
        $version = $this->getGraphVersion();
        $endpoint = "https://graph.facebook.com/{$version}/{$pixelId}/events";

        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->asJson()
                ->withToken($accessToken)
                ->post($endpoint, $payload);

            $status = $response->status();
            $body = (string) $response->body();
            $excerpt = $body !== '' ? substr($body, 0, 500) : null;

            if ($response->successful()) {
                return [
                    'ok' => true,
                    'http_status' => $status,
                    'retryable' => false,
                    'graph_version' => $version,
                    'error' => null,
                    'response_excerpt' => $excerpt,
                ];
            }

            $json = $response->json();
            $metaErr = is_array($json['error'] ?? null)
                ? trim((string) ($json['error']['message'] ?? ''))
                : '';

            $retryable = $status === 429 || $status >= 500;
            return [
                'ok' => false,
                'http_status' => $status,
                'retryable' => $retryable,
                'graph_version' => $version,
                'error' => $this->redactSecrets(
                    $metaErr !== '' ? "Meta Graph HTTP {$status}: {$metaErr}" : "Meta Graph returned HTTP {$status}",
                    [$accessToken]
                ),
                'response_excerpt' => $excerpt,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'http_status' => null,
                'retryable' => true,
                'graph_version' => $version,
                'error' => $this->redactSecrets($e->getMessage(), [$accessToken]),
                'response_excerpt' => null,
            ];
        }
    }

    /**
     * Produce a strictly non-PII diagnostic summary (no emails, phones, hashes, IPs, or tokens).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function sanitizePayloadSummary(array $payload): array
    {
        $event = $payload['data'][0] ?? [];
        $userData = is_array($event['user_data'] ?? null) ? $event['user_data'] : [];
        $customData = is_array($event['custom_data'] ?? null) ? $event['custom_data'] : [];

        return [
            'graph_version' => $this->getGraphVersion(),
            'event_name' => $event['event_name'] ?? null,
            'event_id' => $event['event_id'] ?? null,
            'action_source' => $event['action_source'] ?? 'website',
            'currency' => $customData['currency'] ?? 'BDT',
            'value' => $customData['value'] ?? 0,
            'order_id' => $customData['order_id'] ?? null,
            'num_items' => $customData['num_items'] ?? 0,
            'has_em' => !empty($userData['em']),
            'has_ph' => !empty($userData['ph']),
            'has_fbp' => !empty($userData['fbp']),
            'has_fbc' => !empty($userData['fbc']),
            'has_ip' => !empty($userData['client_ip_address']),
            'is_test_event' => !empty($payload['test_event_code']),
        ];
    }

    private function buildEventSourceUrl(Order $order): ?string
    {
        $domain = trim((string) ($order->source_domain ?? ''));
        if ($domain === '' || !preg_match('/^[a-z0-9.-]+$/i', $domain)) {
            return null;
        }
        $path = trim((string) ($order->landing_page ?? '/'));
        if ($path === '' || !str_starts_with($path, '/')) {
            $path = '/' . ltrim($path, '/');
        }
        return 'https://' . strtolower($domain) . substr($path, 0, 200);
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
