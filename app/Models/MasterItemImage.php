<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class MasterItemImage extends Model
{
    use HasFactory;

    protected $fillable = [
        'master_item_id',
        'image_path',
        'image_url',
        'is_primary',
        'sort_order',
    ];

    protected $casts = [
        'is_primary' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * Hapus file fisik gambar saat record foto dihapus.
     *
     * Disk aktif mengikuti konfigurasi product_photos_disk; disk public tetap
     * diperiksa agar foto lama yang masih tersimpan lokal ikut bersih.
     */
    protected static function booted(): void
    {
        static::deleting(function (MasterItemImage $image) {
            if (! $image->image_path) {
                return;
            }

            $disks = array_unique([
                (string) config('filesystems.product_photos_disk', 'public'),
                'public',
            ]);

            foreach ($disks as $disk) {
                if (Storage::disk($disk)->exists($image->image_path)) {
                    Storage::disk($disk)->delete($image->image_path);
                }
            }
        });
    }

    public function masterItem(): BelongsTo
    {
        return $this->belongsTo(MasterItem::class, 'master_item_id');
    }
}
