<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Ping ringan ke halaman riwayat/status sewa customer.
 *
 * Event hanya membawa alasan dan kode booking; klien memuat ulang data dari
 * server sehingga payload selalu ringan dan tidak membocorkan detail transaksi.
 * Dikirim lewat queue setelah commit agar data yang dibaca klien konsisten.
 */
class CustomerRealtimePing implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $customerId,
        public string $reason,
        public ?string $bookingCode = null,
        public ?string $status = null,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('customer.'.$this->customerId)];
    }

    public function broadcastAs(): string
    {
        return 'rental.ping';
    }

    /**
     * @return array{reason: string, booking_code: string|null, status: string|null, occurred_at: string}
     */
    public function broadcastWith(): array
    {
        return [
            'reason' => $this->reason,
            'booking_code' => $this->bookingCode,
            'status' => $this->status,
            'occurred_at' => now()->toIso8601String(),
        ];
    }
}
