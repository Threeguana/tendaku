<?php

namespace App\Services\Realtime;

use App\Events\VendorRealtimePing;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pengirim ping realtime ke kanal privat vendor.
 *
 * Semua pemanggilan aman ketika realtime belum dikonfigurasi: ping dilewati
 * tanpa error sehingga alur bisnis tidak bergantung pada layanan eksternal.
 */
class VendorRealtimeNotifier
{
    public const REASON_RENTAL_CREATED = 'rental.created';

    public const REASON_RENTAL_STATUS_CHANGED = 'rental.status_changed';

    public const REASON_LOST_UNIT_REPORTED = 'notification.lost_unit';

    public static function ping(int $vendorId, string $reason, ?string $bookingCode = null): void
    {
        if ($vendorId <= 0 || ! self::enabled()) {
            return;
        }

        try {
            VendorRealtimePing::dispatch($vendorId, $reason, $bookingCode);
        } catch (Throwable $exception) {
            // Realtime bersifat pelengkap; kegagalan kirim tidak boleh
            // membatalkan transaksi utama. Bell tetap punya fallback polling.
            Log::warning('Realtime: gagal mengirim ping vendor.', [
                'vendor_id' => $vendorId,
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
     * @return array{enabled: bool, vendorId: int|null, key: string, cluster: string}
     */
    public static function clientConfig(?int $vendorId): array
    {
        return [
            'enabled' => $vendorId !== null && self::enabled(),
            'vendorId' => $vendorId,
            'key' => (string) config('broadcasting.connections.pusher.key', ''),
            'cluster' => (string) config('broadcasting.connections.pusher.options.cluster', 'mt1'),
        ];
    }
}
