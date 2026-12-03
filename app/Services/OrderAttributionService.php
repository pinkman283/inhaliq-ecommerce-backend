<?php

namespace App\Services;

use Illuminate\Http\Request;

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
        ?string $gclid = null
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
        if ($source === 'ig' || str_contains($source, 'instagram') || str_contains($ref, 'instagram.com') || str_contains($ref, 'l.instagram.com')) {
            return 'Instagram';
        }
        if (!empty($fbclid) || $source === 'fb' || str_contains($source, 'facebook') || str_contains($ref, 'facebook.com') || str_contains($ref, 'fb.com') || str_contains($ref, 'l.facebook.com')) {
            return 'Facebook';
        }
        if (str_contains($source, 'tiktok') || str_contains($ref, 'tiktok.com')) {
            return 'TikTok';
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
     * Resolve authoritative origin and acquisition attribution from an incoming order request.
     *
     * @param array<string, mixed> $validated
     * @return array<string, ?string>
     */
    public static function resolveFromRequest(Request $request, array $validated = [], string $defaultOriginType = 'web'): array
    {
        $utmSource = self::sanitizeToken($validated['utm_source'] ?? null);
        $utmMedium = self::sanitizeToken($validated['utm_medium'] ?? null);
        $utmCampaign = self::sanitizeToken($validated['utm_campaign'] ?? null);
        $fbclid = self::sanitizeToken($validated['fbclid'] ?? null, 120);
        $gclid = self::sanitizeToken($validated['gclid'] ?? null, 120);

        $rawReferrer = $validated['referrer'] ?? $request->header('Referer');
        $referrerHost = self::extractHost(is_string($rawReferrer) ? $rawReferrer : null);

        // Determine server-verified origin_type: headless API key / inh_ token / explicit api medium -> 'api'
        $originType = $defaultOriginType;
        if ($defaultOriginType === 'web') {
            $bearer = $request->bearerToken() ?? '';
            $hasHeadlessApiKey = !empty($request->header('X-API-Key')) || str_starts_with($bearer, 'inh_');
            if ($hasHeadlessApiKey || strtolower((string) $utmMedium) === 'api') {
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
        } else {
            $displayChannel = self::determineDisplayChannel(
                is_string($rawReferrer) ? $rawReferrer : null,
                $utmSource,
                $utmMedium,
                $fbclid,
                $gclid
            );
            $acquisitionChannel = self::toCompactSlug($displayChannel);
            if ($acquisitionChannel === 'direct' && $originType === 'api') {
                $acquisitionChannel = 'api';
            }
        }

        return [
            'origin_type' => $originType,
            'source_domain' => $sourceDomain,
            'acquisition_channel' => $acquisitionChannel,
            'utm_source' => $utmSource,
            'utm_medium' => $utmMedium,
            'utm_campaign' => $utmCampaign,
            'referrer_host' => $referrerHost,
        ];
    }
}
