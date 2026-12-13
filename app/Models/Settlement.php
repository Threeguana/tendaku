<?php

namespace App\Models;

use App\Traits\BelongsToVendor;
use Database\Factories\SettlementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Settlement extends Model
{
    /** @use HasFactory<SettlementFactory> */
    use BelongsToVendor, HasFactory;

    protected $fillable = [
        'vendor_id', 'period_start', 'period_end', 'status',
        'gross_qris', 'gross_fine_qris', 'commission_total', 'gateway_fee_total',
        'fine_fee_total', 'cash_commission_offset', 'transfer_fee',
        'adjustment_amount', 'net_payout',
        'bank_name', 'bank_account_number', 'bank_account_name',
        'reference_number', 'proof_url', 'approved_by', 'approved_at', 'paid_at', 'notes',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'gross_qris' => 'decimal:2',
        'gross_fine_qris' => 'decimal:2',
        'commission_total' => 'decimal:2',
        'gateway_fee_total' => 'decimal:2',
        'fine_fee_total' => 'decimal:2',
        'cash_commission_offset' => 'decimal:2',
        'transfer_fee' => 'decimal:2',
        'adjustment_amount' => 'decimal:2',
        'net_payout' => 'decimal:2',
        'approved_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SettlementItem::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(VendorInvoice::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(PlatformCommission::class);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    /**
     * URL untuk membuka bukti transfer. Data baru menyimpan path privat,
     * data lama masih menyimpan URL publik dari disk lokal.
     */
    public function proofLink(): ?string
    {
        if (blank($this->proof_url)) {
            return null;
        }

        if (filter_var($this->proof_url, FILTER_VALIDATE_URL)) {
            return $this->proof_url;
        }

        return auth()->user()?->isSuperAdmin()
            ? route('admin.settlements.proof', $this)
            : route('vendor.pendapatan.proof', $this);
    }

    public function hasCompleteBankAccount(): bool
    {
        return filled($this->bank_name)
            && filled($this->bank_account_number)
            && filled($this->bank_account_name);
    }
}
