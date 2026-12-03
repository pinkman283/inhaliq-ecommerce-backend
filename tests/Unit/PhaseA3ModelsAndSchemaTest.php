<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Models\TrafficSession;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PhaseA3ModelsAndSchemaTest extends TestCase
{
    public function test_orders_and_traffic_sessions_have_phase_a3_device_os_browser_and_ga_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('orders', [
            'device_type',
            'os',
            'browser',
            'telemetry_session_id',
            'ga_client_id',
            'ga_session_id',
        ]));

        $this->assertTrue(Schema::hasColumns('traffic_sessions', [
            'os',
            'browser',
            'ga_client_id',
            'ga_session_id',
        ]));
    }

    public function test_order_hides_ga_and_telemetry_identifiers_in_default_serialization_unless_explicitly_visible(): void
    {
        $order = new Order([
            'order_number' => 'ORD-A3-TEST',
            'device_type' => 'mobile',
            'os' => 'Android',
            'browser' => 'Chrome',
            'telemetry_session_id' => 'sess_a3_1234',
            'ga_client_id' => '1234567890.1700000000',
            'ga_session_id' => '1700000100',
        ]);

        $publicArray = $order->toArray();
        $this->assertSame('mobile', $publicArray['device_type']);
        $this->assertSame('Android', $publicArray['os']);
        $this->assertSame('Chrome', $publicArray['browser']);
        $this->assertArrayNotHasKey('telemetry_session_id', $publicArray);
        $this->assertArrayNotHasKey('ga_client_id', $publicArray);
        $this->assertArrayNotHasKey('ga_session_id', $publicArray);

        $adminArray = $order->makeVisible(['telemetry_session_id', 'ga_client_id', 'ga_session_id'])->toArray();
        $this->assertSame('sess_a3_1234', $adminArray['telemetry_session_id']);
        $this->assertSame('1234567890.1700000000', $adminArray['ga_client_id']);
        $this->assertSame('1700000100', $adminArray['ga_session_id']);

        $session = new TrafficSession([
            'os' => 'iOS',
            'browser' => 'Safari',
            'ga_client_id' => '555.666',
            'ga_session_id' => '777',
        ]);
        $this->assertSame('iOS', $session->os);
        $this->assertSame('Safari', $session->browser);
    }
}
