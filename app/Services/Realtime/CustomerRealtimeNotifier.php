<?php

namespace App\Services\Realtime;

use App\Events\CustomerRealtimePing;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pengirim ping realtime ke kanal privat customer.
 *
 * Semua pemanggilan aman ketika realtime belum dikonfigurasi: ping dilewati
 * tanpa error sehingga alur bisnis tidak bergantung pada layanan eksternal.
 */
class CustomerRealtimeNotifier
{
    public const REASON_RENTAL_CREATED = 'rental.created';

    public const REASON_RENTAL_STATUS_CHANGED = 'rental.status_changed';

    public const REASON_RENTAL_UPDATED = 'rental.updated';

    public const REASON_PAYMENT_CREATED = 'payment.created';

    public const REASON_PAYMENT_STATUS_CHANGED = 'payment.status_changed';

    public static function ping(?int $customerId, string $reason, ?string $bookingCode = null, ?string $status = null): void
    {
        if ($customerId === null || $customerId <= 0 || ! self::enabled()) {
            return;
        }

        try {
            CustomerRealtimePing::dispatch($customerId, $reason, $bookingCode, $status);
        } catch (Throwable $exception) {
            // Realtime bersifat pelengkap; kegagalan kirim tidak boleh
            // membatalkan transaksi utama. Halaman tetap punya fallback polling.
            Log::warning('Realtime: gagal mengirim ping customer.', [
                'customer_id' => $customerId,
                'reason' => $reason,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Realtime hanya aktif bila driver pusher dan kredensialnya lengkap.
     */
    public static function enabled(): bool
    {
        if (config('broadcasting.default') !== 'pusher') {
            return false;
        }

        $connection = config('broadcasting.connections.pusher', []);

        return filled($connection['key'] ?? null)
            && filled($connection['secret'] ?? null)
            && filled($connection['app_id'] ?? null);
    }

    /**
     * Konfigurasi aman untuk dikirim ke browser (tanpa secret).
     *
     * @return array{enabled: bool, customerId: int|null, key: string, cluster: string}
     */
    public static function clientConfig(?int $customerId): array
    {
        return [
            'enabled' => $customerId !== null && self::enabled(),
            'customerId' => $customerId,
            'key' => (string) config('broadcasting.connections.pusher.key', ''),
            'cluster' => (string) config('broadcasting.connections.pusher.options.cluster', 'mt1'),
        ];
    }
}
