<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Ping ringan ke bell notifikasi vendor.
 *
 * Event tidak membawa data query besar; klien hanya diminta mengambil ulang
 * data notifikasi dari server. Dikirim lewat queue setelah commit agar data
 * yang dibaca klien sudah konsisten dan request utama tidak menunggu Pusher.
 */
class VendorRealtimePing implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $vendorId,
        public string $reason,
        public ?string $bookingCode = null,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('vendor.'.$this->vendorId)];
    }

    public function broadcastAs(): string
    {
        return 'notification.ping';
    }

    /**
     * @return array{reason: string, booking_code: string|null, occurred_at: string}
     */
    public function broadcastWith(): array
    {
        return [
            'reason' => $this->reason,
            'booking_code' => $this->bookingCode,
            'occurred_at' => now()->toIso8601String(),
        ];
    }
}
