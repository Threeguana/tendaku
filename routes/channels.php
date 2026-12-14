<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Kanal privat per vendor dipakai oleh bell notifikasi di layout kasir/owner.
| Hanya staf vendor yang sama dengan pemilik kanal yang boleh berlangganan.
|
*/

Broadcast::channel('vendor.{vendorId}', function (User $user, int $vendorId): bool {
    return $user->isVendorStaff()
        && $user->vendor_id !== null
        && (int) $user->vendor_id === $vendorId;
});

Broadcast::channel('customer.{customerId}', function (User $user, int $customerId): bool {
    return (int) $user->id === $customerId;
});
