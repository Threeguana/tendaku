<?php

namespace Tests\Feature;

use App\Events\VendorRealtimePing;
use App\Models\NotificationLog;
use App\Models\Rental;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class VendorRealtimeNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
        ]);
    }

    public function test_new_rental_pings_the_vendor_channel(): void
    {
        Event::fake([VendorRealtimePing::class]);

        $rental = Rental::factory()->create();

        Event::assertDispatched(VendorRealtimePing::class, function (VendorRealtimePing $event) use ($rental): bool {
            return $event->vendorId === (int) $rental->vendor_id
                && $event->reason === 'rental.created'
                && $event->bookingCode === $rental->booking_code;
        });
    }

    public function test_rental_status_change_pings_the_vendor_channel(): void
    {
        $rental = Rental::factory()->create(['status' => 'pending']);

        Event::fake([VendorRealtimePing::class]);

        $rental->update(['status' => 'confirmed']);

        Event::assertDispatched(VendorRealtimePing::class, function (VendorRealtimePing $event) use ($rental): bool {
            return $event->vendorId === (int) $rental->vendor_id
                && $event->reason === 'rental.status_changed'
                && $event->bookingCode === $rental->booking_code;
        });
    }

    public function test_lost_unit_notification_pings_the_vendor_channel(): void
    {
        $rental = Rental::factory()->create();

        Event::fake([VendorRealtimePing::class]);

        NotificationLog::query()->create([
            'vendor_id' => $rental->vendor_id,
            'rental_id' => $rental->id,
            'channel' => 'in_app',
            'type' => 'lost_unit',
            'message' => 'Unit dilaporkan hilang.',
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        Event::assertDispatched(VendorRealtimePing::class, function (VendorRealtimePing $event) use ($rental): bool {
            return $event->vendorId === (int) $rental->vendor_id
                && $event->reason === 'notification.lost_unit'
                && $event->bookingCode === $rental->booking_code;
        });
    }

    public function test_no_ping_is_sent_when_realtime_is_disabled(): void
    {
        config(['broadcasting.default' => 'log']);

        Event::fake([VendorRealtimePing::class]);

        Rental::factory()->create();

        Event::assertNotDispatched(VendorRealtimePing::class);
    }
}
