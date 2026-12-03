<?php

namespace App\Services;

class DeviceInfoService
{
    private const VALID_DEVICE_TYPES = ['mobile', 'tablet', 'desktop'];

    /**
     * Parse coarse device_type, OS, and browser from a request User-Agent string.
     * Returns null fields when unavailable (e.g. POS/headless requests) rather than inventing data.
     *
     * @return array{device_type: ?string, os: ?string, browser: ?string}
     */
    public static function parse(?string $userAgent, ?string $explicitDeviceType = null): array
    {
        $ua = trim((string) ($userAgent ?? ''));
        $normalizedExplicit = is_string($explicitDeviceType) ? strtolower(trim($explicitDeviceType)) : null;
        if (!in_array($normalizedExplicit, self::VALID_DEVICE_TYPES, true)) {
            $normalizedExplicit = null;
        }

        if ($ua === '') {
            return [
                'device_type' => $normalizedExplicit,
                'os' => null,
                'browser' => null,
            ];
        }

        $deviceType = $normalizedExplicit ?? self::detectDeviceType($ua);

        return [
            'device_type' => $deviceType,
            'os' => self::detectOs($ua),
            'browser' => self::detectBrowser($ua),
        ];
    }

    public static function detectDeviceType(string $ua): ?string
    {
        if (preg_match('/(tablet|ipad|playbook|silk)|(android(?!.*mobi))/i', $ua)) {
            return 'tablet';
        }
        if (preg_match('/(android|bb\d+|meego).+mobile|avantgo|bada\/|blackberry|blazer|compal|elaine|fennec|hiptop|iemobile|ip(hone|od)|iris|kindle|lge |maemo|midp|mmp|mobile.+firefox|netfront|opera m(ob|in)i|palm( os)?|phone|p(ixi|re)\/|plucker|pocket|psp|series(4|6)0|symbian|treo|up\.(browser|link)|vodafone|wap|windows ce|xda|xiino/i', $ua)) {
            return 'mobile';
        }
        if (preg_match('/(windows nt|macintosh|mac os x|cros|x11|linux x86_64|ubuntu)/i', $ua)) {
            return 'desktop';
        }

        return null;
    }

    public static function detectOs(string $ua): ?string
    {
        // Order matters: iOS UAs contain "like Mac OS X"; Android UAs contain "Linux"
        if (preg_match('/(iphone|ipad|ipod|cpu iphone os|cpu os)/i', $ua)) {
            return 'iOS';
        }
        if (preg_match('/android/i', $ua)) {
            return 'Android';
        }
        if (preg_match('/windows nt|win64|wow64|windows phone/i', $ua)) {
            return 'Windows';
        }
        if (preg_match('/cros/i', $ua)) {
            return 'ChromeOS';
        }
        if (preg_match('/macintosh|mac os x/i', $ua)) {
            return 'macOS';
        }
        if (preg_match('/linux|ubuntu|fedora/i', $ua)) {
            return 'Linux';
        }

        return null;
    }

    public static function detectBrowser(string $ua): ?string
    {
        // Chromium forks & mobile wrappers must be matched before Chrome and Safari
        if (preg_match('/(edg\/|edga\/|edgios\/|edge\/)/i', $ua)) {
            return 'Edge';
        }
        if (preg_match('/(opr\/|opera)/i', $ua)) {
            return 'Opera';
        }
        if (preg_match('/samsungbrowser\//i', $ua)) {
            return 'Samsung Internet';
        }
        if (preg_match('/ucbrowser\//i', $ua)) {
            return 'UC Browser';
        }
        if (preg_match('/(firefox\/|fxios\/)/i', $ua)) {
            return 'Firefox';
        }
        if (preg_match('/(chrome\/|crios\/)/i', $ua)) {
            return 'Chrome';
        }
        if (preg_match('/safari\//i', $ua)) {
            return 'Safari';
        }

        return null;
    }

    public static function sanitizeGaId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '');
        if ($clean === '' || !preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $clean)) {
            return null;
        }

        return $clean;
    }

    public static function sanitizeSessionId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $clean = trim($value);
        if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $clean)) {
            return null;
        }

        return $clean;
    }
}
