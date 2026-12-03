<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class OrderAttributionService
{
    private const CHANNEL_SLUGS = [
        'Facebook' => 'fb',
        'Instagram' => 'ig',
        'Google Ads' => 'google_ads',
        'Google Maps' => 'google_maps',
        'Google Organic' => 'google_organic',
        'TikTok' => 'tiktok',
        'YouTube' => 'youtube',
        'WhatsApp' => 'whatsapp',
        'SMS' => 'sms',
        'Mobile App / API' => 'api',
        'Referral' => 'referral',
        'Direct' => 'direct',
    ];

    /**
     * Classify an incoming session or order into a canonical acquisition channel label.
     */
    public static function determineDisplayChannel(
        ?string $referrer,
        ?string $utmSource,
        ?string $utmMedium,
        ?string $fbclid = null,
        ?string $gclid = null,
        ?string $ttclid = null
    ): string {
        $source = strtolower(trim((string) ($utmSource ?? '')));
        $medium = strtolower(trim((string) ($utmMedium ?? '')));
        $ref = strtolower(trim((string) ($referrer ?? '')));

        if (!empty($gclid) || $medium === 'cpc' || str_contains($source, 'googleads') || str_contains($ref, 'adservice.google')) {
            return 'Google Ads';
        }
        if (str_contains($source, 'maps') || str_contains($ref, 'maps.google')) {
            return 'Google Maps';
        }
        if (str_contains($source, 'google') || str_contains($ref, 'google.')) {
            return 'Google Organic';
        }
        if (!empty($ttclid) || str_contains($source, 'tiktok') || str_contains($ref, 'tiktok.com')) {
            return 'TikTok';
        }
        if ($source === 'ig' || str_contains($source, 'instagram') || str_contains($ref, 'instagram.com') || str_contains($ref, 'l.instagram.com')) {
            return 'Instagram';
        }
        if (!empty($fbclid) || $source === 'fb' || str_contains($source, 'facebook') || str_contains($ref, 'facebook.com') || str_contains($ref, 'fb.com') || str_contains($ref, 'l.facebook.com')) {
            return 'Facebook';
        }
        if (str_contains($source, 'youtube') || str_contains($ref, 'youtube.com') || str_contains($ref, 'youtu.be')) {
            return 'YouTube';
        }
        if (str_contains($source, 'whatsapp') || str_contains($ref, 'whatsapp') || str_contains($ref, 'wa.me')) {
            return 'WhatsApp';
        }
        if (str_contains($source, 'sms')) {
            return 'SMS';
        }
        if (str_contains($source, 'app') || $medium === 'api') {
            return 'Mobile App / API';
        }
        if ($ref !== '' && !str_contains($ref, 'localhost') && !str_contains($ref, 'inhaliq') && !str_contains($ref, '127.0.0.1')) {
            return 'Referral';
        }

        return 'Direct';
    }

    /**
     * Convert a human-readable channel label into a compact filterable slug (e.g. 'fb', 'ig').
     */
    public static function toCompactSlug(string $displayChannel): string
    {
        return self::CHANNEL_SLUGS[$displayChannel] ?? 'direct';
    }

    /**
     * Extract a sanitized hostname from an Origin, Referer, or URL string.
     */
    public static function extractHost(?string $urlOrHost): ?string
    {
        if (!is_string($urlOrHost)) {
            return null;
        }
        $trimmed = trim($urlOrHost);
        if ($trimmed === '') {
            return null;
        }

        $candidate = str_contains($trimmed, '://') ? $trimmed : "https://{$trimmed}";
        $host = parse_url($candidate, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }

        $clean = strtolower(preg_replace('/[^a-zA-Z0-9.-]/', '', $host) ?? '');
        if ($clean === '') {
            return null;
        }

        return substr($clean, 0, 150);
    }

    /**
     * Shared validation rules for optional attribution parameters across orders, leads, and telemetry.
     *
     * @return array<string, string>
     */
    public static function attributionValidationRules(): array
    {
        return [
            'utm_source' => 'nullable|string|max:100',
            'utm_medium' => 'nullable|string|max:100',
            'utm_campaign' => 'nullable|string|max:100',
            'utm_term' => 'nullable|string|max:150',
            'utm_content' => 'nullable|string|max:150',
            'referrer' => 'nullable|string|max:500',
            'fbclid' => 'nullable|string|max:160',
            'gclid' => 'nullable|string|max:160',
            'gbraid' => 'nullable|string|max:160',
            'wbraid' => 'nullable|string|max:160',
            'ttclid' => 'nullable|string|max:160',
            'landing_page' => 'nullable|string|max:255',
            'first_touch_source' => 'nullable|string|max:100',
            'first_touch_medium' => 'nullable|string|max:100',
            'first_touch_campaign' => 'nullable|string|max:100',
            'first_touch_term' => 'nullable|string|max:150',
            'first_touch_content' => 'nullable|string|max:150',
            'first_touch_referrer' => 'nullable|string|max:500',
            'first_touch_landing_page' => 'nullable|string|max:255',
            'first_touch_fbclid' => 'nullable|string|max:160',
            'first_touch_gclid' => 'nullable|string|max:160',
            'first_touch_ttclid' => 'nullable|string|max:160',
            'first_touch_at' => 'nullable|date|max:64',
            'last_touch_at' => 'nullable|date|max:64',
            'device_type' => 'nullable|string|in:mobile,tablet,desktop',
            'telemetry_session_id' => 'nullable|string|max:64',
            'ga_client_id' => 'nullable|string|max:64',
            'ga_session_id' => 'nullable|string|max:64',
            'analytics_consent' => 'nullable|boolean',
            'marketing_consent' => 'nullable|boolean',
            'fbp' => 'nullable|string|max:120',
        ];
    }

    /**
     * Sanitize short free-text UTM tokens.
     */
    public static function sanitizeToken(?string $value, int $maxLength = 100): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '');
        if ($clean === '') {
            return null;
        }

        return substr($clean, 0, $maxLength);
    }

    /**
     * Normalize a URL or path down to its sanitized pathname (never retaining query tokens/PII).
     */
    public static function sanitizePath(?string $urlOrPath, int $maxLength = 255): ?string
    {
        if (!is_string($urlOrPath)) {
            return null;
        }
        $trimmed = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $urlOrPath) ?? '');
        if ($trimmed === '') {
            return null;
        }

        $parsedPath = str_contains($trimmed, '://')
            ? parse_url($trimmed, PHP_URL_PATH)
            : parse_url('https://placeholder.local/' . ltrim($trimmed, '/'), PHP_URL_PATH);

        if (!is_string($parsedPath) || $parsedPath === '') {
            return '/';
        }

        $normalized = '/' . ltrim($parsedPath, '/');
        return substr($normalized, 0, $maxLength);
    }

    /**
     * Parse an ISO/HTTP timestamp string safely into an app-timezone datetime string.
     */
    public static function sanitizeTimestamp(mixed $value): ?string
    {
        if (!is_string($value) && !$value instanceof \DateTimeInterface) {
            return null;
        }
        if (is_string($value) && trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)
                ->setTimezone((string) config('app.timezone', 'UTC'))
                ->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Extract normalized last-touch and immutable first-touch fields from validated request input.
     *
     * @param array<string, mixed> $validated
     * @return array<string, ?string>
     */
    public static function resolveTouchFields(array $validated = [], ?string $fallbackReferrer = null): array
    {
        $utmSource = self::sanitizeToken($validated['utm_source'] ?? null);
        $utmMedium = self::sanitizeToken($validated['utm_medium'] ?? null);
        $utmCampaign = self::sanitizeToken($validated['utm_campaign'] ?? null);
        $utmTerm = self::sanitizeToken($validated['utm_term'] ?? null, 150);
        $utmContent = self::sanitizeToken($validated['utm_content'] ?? null, 150);

        $fbclid = self::sanitizeToken($validated['fbclid'] ?? null, 160);
        $gclid = self::sanitizeToken(
            $validated['gclid'] ?? ($validated['gbraid'] ?? ($validated['wbraid'] ?? null)),
            160
        );
        $ttclid = self::sanitizeToken($validated['ttclid'] ?? null, 160);

        $rawReferrer = $validated['referrer'] ?? $fallbackReferrer;
        $referrerStr = is_string($rawReferrer) ? $rawReferrer : null;
        $referrerHost = self::extractHost($referrerStr);
        $landingPage = self::sanitizePath($validated['landing_page'] ?? null);

        $ftSource = self::sanitizeToken($validated['first_touch_source'] ?? null);
        $ftMedium = self::sanitizeToken($validated['first_touch_medium'] ?? null);
        $ftCampaign = self::sanitizeToken($validated['first_touch_campaign'] ?? null);
        $ftTerm = self::sanitizeToken($validated['first_touch_term'] ?? null, 150);
        $ftContent = self::sanitizeToken($validated['first_touch_content'] ?? null, 150);
        $ftReferrerRaw = is_string($validated['first_touch_referrer'] ?? null)
            ? $validated['first_touch_referrer']
            : (is_string($validated['first_touch_referrer_host'] ?? null) ? $validated['first_touch_referrer_host'] : null);
        $ftReferrerHost = self::extractHost($ftReferrerRaw);
        $ftLandingPage = self::sanitizePath($validated['first_touch_landing_page'] ?? null);
        $ftFbclid = self::sanitizeToken($validated['first_touch_fbclid'] ?? null, 160);
        $ftGclid = self::sanitizeToken($validated['first_touch_gclid'] ?? null, 160);
        $ftTtclid = self::sanitizeToken($validated['first_touch_ttclid'] ?? null, 160);

        $hasFirstTouchSignal = $ftSource !== null
            || $ftMedium !== null
            || $ftCampaign !== null
            || $ftReferrerHost !== null
            || $ftLandingPage !== null
            || $ftFbclid !== null
            || $ftGclid !== null
            || $ftTtclid !== null
            || !empty($validated['first_touch_at']);

        $firstTouchChannel = null;
        if ($hasFirstTouchSignal) {
            $ftDisplay = self::determineDisplayChannel(
                $ftReferrerRaw,
                $ftSource,
                $ftMedium,
                $ftFbclid,
                $ftGclid,
                $ftTtclid
            );
            $firstTouchChannel = self::toCompactSlug($ftDisplay);
        }

        return [
            'utm_source' => $utmSource,
            'utm_medium' => $utmMedium,
            'utm_campaign' => $utmCampaign,
            'utm_term' => $utmTerm,
            'utm_content' => $utmContent,
            'fbclid' => $fbclid,
            'gclid' => $gclid,
            'ttclid' => $ttclid,
            'referrer_host' => $referrerHost,
            'landing_page' => $landingPage,
            'first_touch_channel' => $firstTouchChannel,
            'first_touch_source' => $ftSource,
            'first_touch_medium' => $ftMedium,
            'first_touch_campaign' => $ftCampaign,
            'first_touch_term' => $ftTerm,
            'first_touch_content' => $ftContent,
            'first_touch_referrer_host' => $ftReferrerHost,
            'first_touch_landing_page' => $ftLandingPage,
            'first_touch_at' => self::sanitizeTimestamp($validated['first_touch_at'] ?? null),
            'last_touch_at' => self::sanitizeTimestamp($validated['last_touch_at'] ?? null),
            '_raw_referrer' => $referrerStr,
        ];
    }

    /**
     * Resolve authoritative origin and acquisition attribution from an incoming order request.
     *
     * @param array<string, mixed> $validated
     * @return array<string, ?string>
     */
    public static function resolveFromRequest(Request $request, array $validated = [], string $defaultOriginType = 'web'): array
    {
        $touches = self::resolveTouchFields(
            $validated,
            is_string($request->header('Referer')) ? $request->header('Referer') : null
        );
        $rawReferrer = $touches['_raw_referrer'];
        unset($touches['_raw_referrer']);

        // Determine server-verified origin_type: headless API key / inh_ token / explicit api medium -> 'api'
        $originType = $defaultOriginType;
        if ($defaultOriginType === 'web') {
            $bearer = $request->bearerToken() ?? '';
            $hasHeadlessApiKey = !empty($request->header('X-API-Key')) || str_starts_with($bearer, 'inh_');
            if ($hasHeadlessApiKey || strtolower((string) $touches['utm_medium']) === 'api') {
                $originType = 'api';
            }
        }

        // Source domain derived strictly from trusted request headers or host
        $sourceDomain = self::extractHost($request->header('X-Event-Source-Url'))
            ?? self::extractHost($request->header('Origin'))
            ?? self::extractHost($request->header('Referer'))
            ?? self::extractHost($request->getHost());

        if (in_array($originType, ['pos', 'admin'], true)) {
            $acquisitionChannel = $originType;
            $touches['first_touch_channel'] = null;
            $deviceFields = [
                'device_type' => null,
                'os' => null,
                'browser' => null,
                'telemetry_session_id' => null,
                'ga_client_id' => null,
                'ga_session_id' => null,
                'analytics_consent' => null,
                'marketing_consent' => null,
                'fbp' => null,
            ];
        } else {
            $displayChannel = self::determineDisplayChannel(
                $rawReferrer,
                $touches['utm_source'],
                $touches['utm_medium'],
                $touches['fbclid'],
                $touches['gclid'],
                $touches['ttclid']
            );
            $acquisitionChannel = self::toCompactSlug($displayChannel);
            if ($acquisitionChannel === 'direct' && $originType === 'api') {
                $acquisitionChannel = 'api';
            }
            $parsedDevice = DeviceInfoService::parse($request->userAgent(), $validated['device_type'] ?? null);
            $analyticsConsent = array_key_exists('analytics_consent', $validated) && $validated['analytics_consent'] !== null
                ? (bool) $validated['analytics_consent']
                : null;
            $marketingConsent = array_key_exists('marketing_consent', $validated) && $validated['marketing_consent'] !== null
                ? (bool) $validated['marketing_consent']
                : null;
            $rawFbp = is_string($validated['fbp'] ?? null) ? trim($validated['fbp']) : '';
            $fbp = ($marketingConsent === true && $rawFbp !== '' && preg_match('/^fb\.\d+\.\d+\.[a-zA-Z0-9_-]{3,80}$/', $rawFbp))
                ? substr($rawFbp, 0, 120)
                : null;

            // Enforce marketing consent server-side: never store click IDs if marketing_consent === false
            if ($marketingConsent === false) {
                $touches['fbclid'] = null;
                $touches['gclid'] = null;
                $touches['ttclid'] = null;
            }

            $deviceFields = [
                'device_type' => $parsedDevice['device_type'],
                'os' => $parsedDevice['os'],
                'browser' => $parsedDevice['browser'],
                'telemetry_session_id' => ($analyticsConsent !== false)
                    ? DeviceInfoService::sanitizeSessionId($validated['telemetry_session_id'] ?? null)
                    : null,
                'ga_client_id' => ($analyticsConsent !== false)
                    ? DeviceInfoService::sanitizeGaId($validated['ga_client_id'] ?? null)
                    : null,
                'ga_session_id' => ($analyticsConsent !== false)
                    ? DeviceInfoService::sanitizeGaId($validated['ga_session_id'] ?? null)
                    : null,
                'analytics_consent' => $analyticsConsent,
                'marketing_consent' => $marketingConsent,
                'fbp' => $fbp,
            ];
        }

        return array_merge([
            'origin_type' => $originType,
            'source_domain' => $sourceDomain,
            'acquisition_channel' => $acquisitionChannel,
        ], $touches, $deviceFields);
    }

    /**
     * Resolve sanitized last/first-touch attribution fields for captured leads.
     *
     * @param array<string, mixed> $validated
     * @return array<string, ?string>
     */
    public static function resolveForLead(Request $request, array $validated = []): array
    {
        $touches = self::resolveTouchFields(
            $validated,
            is_string($request->header('Referer')) ? $request->header('Referer') : null
        );
        $rawReferrer = $touches['_raw_referrer'];

        $displayChannel = self::determineDisplayChannel(
            $rawReferrer,
            $touches['utm_source'],
            $touches['utm_medium'],
            $touches['fbclid'],
            $touches['gclid'],
            $touches['ttclid']
        );

        return [
            'acquisition_channel' => self::toCompactSlug($displayChannel),
            'utm_source' => $touches['utm_source'],
            'utm_medium' => $touches['utm_medium'],
            'utm_campaign' => $touches['utm_campaign'],
            'utm_term' => $touches['utm_term'],
            'utm_content' => $touches['utm_content'],
            'fbclid' => $touches['fbclid'],
            'gclid' => $touches['gclid'],
            'ttclid' => $touches['ttclid'],
            'referrer_host' => $touches['referrer_host'],
            'landing_page' => $touches['landing_page'],
            'first_touch_channel' => $touches['first_touch_channel'],
            'first_touch_source' => $touches['first_touch_source'],
            'first_touch_campaign' => $touches['first_touch_campaign'],
            'first_touch_landing_page' => $touches['first_touch_landing_page'],
            'first_touch_at' => $touches['first_touch_at'],
            'last_touch_at' => $touches['last_touch_at'],
        ];
    }
}
