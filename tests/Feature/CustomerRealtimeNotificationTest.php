<?php

namespace Tests\Feature;

use App\Events\CustomerRealtimePing;
use App\Events\VendorRealtimePing;
use App\Models\Payment;
use App\Models\Rental;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Volt\Volt;
use Tests\TestCase;

class CustomerRealtimeNotificationTest extends TestCase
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
            'services.midtrans.server_key' => 'test-midtrans-server-key',
        ]);
    }

    public function test_new_rental_pings_the_customer_channel(): void
    {
        Event::fake([CustomerRealtimePing::class, VendorRealtimePing::class]);

        $customer = User::factory()->create(['role' => 'customer']);
        $rental = Rental::factory()->create(['user_id' => $customer->id]);

        Event::assertDispatched(CustomerRealtimePing::class, function (CustomerRealtimePing $event) use ($customer, $rental): bool {
            return $event->customerId === $customer->id
                && $event->reason === 'rental.created'
                && $event->bookingCode === $rental->booking_code
                && $event->status === $rental->status;
        });
    }

    public function test_rental_status_change_pings_the_customer_channel(): void
    {
        Event::fake([CustomerRealtimePing::class, VendorRealtimePing::class]);

        $customer = User::factory()->create(['role' => 'customer']);
        $rental = Rental::factory()->create([
            'user_id' => $customer->id,
            'status' => 'pending',
        ]);

        $rental->update(['status' => 'confirmed']);

        Event::assertDispatched(CustomerRealtimePing::class, function (CustomerRealtimePing $event) use ($customer, $rental): bool {
            return $event->customerId === $customer->id
                && $event->reason === 'rental.status_changed'
                && $event->bookingCode === $rental->booking_code
                && $event->status === 'confirmed';
        });
    }

    public function test_rental_field_visible_to_customer_pings_the_customer_channel(): void
    {
        Event::fake([CustomerRealtimePing::class, VendorRealtimePing::class]);

        $customer = User::factory()->create(['role' => 'customer']);
        $rental = Rental::factory()->create(['user_id' => $customer->id]);

        $rental->update(['final_total' => 175000]);

        Event::assertDispatched(CustomerRealtimePing::class, function (CustomerRealtimePing $event) use ($customer, $rental): bool {
            return $event->customerId === $customer->id
                && $event->reason === 'rental.updated'
                && $event->bookingCode === $rental->booking_code;
        });
    }

    public function test_payment_status_change_pings_the_customer_channel(): void
    {
        Event::fake([CustomerRealtimePing::class, VendorRealtimePing::class]);

        $customer = User::factory()->create(['role' => 'customer']);
        $rental = Rental::factory()->create([
            'user_id' => $customer->id,
            'status' => 'pending',
        ]);
        $payment = Payment::factory()->create([
            'rental_id' => $rental->id,
            'vendor_id' => $rental->vendor_id,
            'status' => 'pending',
        ]);

        $payment->update([
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        Event::assertDispatched(CustomerRealtimePing::class, function (CustomerRealtimePing $event) use ($customer, $rental): bool {
            return $event->customerId === $customer->id
                && $event->reason === 'payment.status_changed'
                && $event->bookingCode === $rental->booking_code
                && $event->status === 'pending';
        });
    }

    public function test_guest_rental_does_not_ping_a_customer_channel(): void
    {
        Event::fake([CustomerRealtimePing::class, VendorRealtimePing::class]);

        Rental::factory()->create(['user_id' => null]);

        Event::assertNotDispatched(CustomerRealtimePing::class);
    }

    public function test_no_ping_is_sent_when_realtime_is_disabled(): void
    {
        config(['broadcasting.default' => 'log']);

        Event::fake([CustomerRealtimePing::class, VendorRealtimePing::class]);

        $customer = User::factory()->create(['role' => 'customer']);
        Rental::factory()->create(['user_id' => $customer->id]);

        Event::assertNotDispatched(CustomerRealtimePing::class);
    }

    public function test_customer_channel_only_authorizes_its_owner(): void
    {
        // phpunit memakai BROADCAST_CONNECTION=null saat boot, sedangkan tes ini
        // mengubah driver ke pusher setelah aplikasi dibuat. Daftarkan ulang
        // kanal pada driver aktif agar otorisasi kanal diuji dengan benar.
        require base_path('routes/channels.php');

        $customer = User::factory()->create(['role' => 'customer']);
        $otherCustomer = User::factory()->create(['role' => 'customer']);

        $this->actingAs($customer)
            ->post('/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => 'private-customer.'.$customer->id,
            ])
            ->assertOk();

        $this->actingAs($otherCustomer)
            ->post('/broadcasting/auth', [
                'socket_id' => '1234.5678',
                'channel_name' => 'private-customer.'.$customer->id,
            ])
            ->assertForbidden();
    }

    public function test_history_and_status_pages_expose_customer_realtime_config(): void
    {
        Event::fake([CustomerRealtimePing::class, VendorRealtimePing::class]);

        $customer = User::factory()->create(['role' => 'customer']);
        $rental = Rental::factory()->create([
            'user_id' => $customer->id,
            'booking_code' => 'TDK-LIVE-STATUS',
        ]);

        $this->actingAs($customer)
            ->get(route('customer.booking.index'))
            ->assertOk()
            ->assertSee('data-customer-realtime', false)
            ->assertSee('"customerId":'.$customer->id, false)
            ->assertSee('data-customer-realtime-refresh="history"', false)
            ->assertDontSee('test-secret');

        $this->actingAs($customer)
            ->get(route('booking.status', $rental->booking_code))
            ->assertOk()
            ->assertSee('data-customer-realtime-refresh="status"', false)
            ->assertSee('data-booking-code="TDK-LIVE-STATUS"', false)
            ->assertDontSee('test-secret');
    }

    public function test_public_rental_status_page_has_polling_fallback(): void
    {
        Event::fake([CustomerRealtimePing::class, VendorRealtimePing::class]);

        $rental = Rental::factory()->create([
            'booking_code' => 'TDK-LIVE-PUBLIC',
            'user_id' => null,
        ]);

        $this->get(route('customer.rental-status.show', $rental->booking_code))
            ->assertOk()
            ->assertSee('data-customer-realtime-refresh="rental-status"', false)
            ->assertSee('data-customer-poll="30"', false);
    }

    public function test_my_rentals_refreshes_when_a_customer_ping_event_arrives(): void
    {
        Event::fake([CustomerRealtimePing::class, VendorRealtimePing::class]);

        $customer = User::factory()->create(['role' => 'customer']);
        $rental = Rental::factory()->create([
            'user_id' => $customer->id,
            'booking_code' => 'TDK-LIVE-TRACKER',
            'status' => 'picked_up',
        ]);

        $this->actingAs($customer);

        $component = Volt::test('profile.my-rentals')
            ->assertSee('TDK-LIVE-TRACKER')
            ->assertSee('Sedang Disewa');

        $rental->update(['status' => 'returned']);

        $component->dispatch('customer:refresh')
            ->assertSee('Menunggu penyelesaian');
    }
}
