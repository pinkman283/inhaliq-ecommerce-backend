<?php

namespace Tests\Unit;

use App\Services\DeviceInfoService;
use Tests\TestCase;

class PhaseA3DeviceInfoServiceTest extends TestCase
{
    public function test_parses_windows_chrome_edge_macos_safari_and_mobile_user_agents(): void
    {
        $winEdge = DeviceInfoService::parse(
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0'
        );
        $this->assertSame(['device_type' => 'desktop', 'os' => 'Windows', 'browser' => 'Edge'], $winEdge);

        $androidChrome = DeviceInfoService::parse(
            'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36'
        );
        $this->assertSame(['device_type' => 'mobile', 'os' => 'Android', 'browser' => 'Chrome'], $androidChrome);

        $iosSafari = DeviceInfoService::parse(
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1'
        );
        $this->assertSame(['device_type' => 'mobile', 'os' => 'iOS', 'browser' => 'Safari'], $iosSafari);

        $ipadTablet = DeviceInfoService::parse(
            'Mozilla/5.0 (iPad; CPU OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1'
        );
        $this->assertSame(['device_type' => 'tablet', 'os' => 'iOS', 'browser' => 'Safari'], $ipadTablet);

        $macFirefox = DeviceInfoService::parse(
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:132.0) Gecko/20100101 Firefox/132.0'
        );
        $this->assertSame(['device_type' => 'desktop', 'os' => 'macOS', 'browser' => 'Firefox'], $macFirefox);
    }

    public function test_never_invents_device_or_browser_when_ua_missing_and_validates_ga_ids(): void
    {
        $empty = DeviceInfoService::parse('');
        $this->assertSame(['device_type' => null, 'os' => null, 'browser' => null], $empty);

        $explicitOnly = DeviceInfoService::parse(null, 'mobile');
        $this->assertSame(['device_type' => 'mobile', 'os' => null, 'browser' => null], $explicitOnly);

        $this->assertSame('1234567890.1700000000', DeviceInfoService::sanitizeGaId('1234567890.1700000000'));
        $this->assertSame('1700000100', DeviceInfoService::sanitizeGaId('1700000100'));
        $this->assertNull(DeviceInfoService::sanitizeGaId('<script>alert(1)</script>'));
        $this->assertNull(DeviceInfoService::sanitizeGaId('   '));
        $this->assertSame('sess_abc12345', DeviceInfoService::sanitizeSessionId('sess_abc12345'));
        $this->assertNull(DeviceInfoService::sanitizeSessionId('bad!'));
    }
}
