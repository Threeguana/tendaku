<?php

namespace App\Mail;

use App\Models\Rental;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

class RentalReturnReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Rental $rental) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Pengingat Pengembalian Sewa [{$this->rental->booking_code}] - Tendaku",
        );
    }

    public function content(): Content
    {
        $details = $this->rental->details()->with('masterItem')->get();

        return new Content(
            view: 'emails.rentals.return-reminder',
            with: [
                'rental' => $this->rental,
                'customerName' => $this->rental->customerName(),
                'returnDateTime' => $this->rental->returnDateTime(),
                'vendor' => $this->rental->vendor,
                'items' => $this->groupedItems($details),
                'dueLabel' => $this->dueLabel(),
                'lateFee' => $this->lateFeeSummary($details),
            ],
        );
    }

    /**
     * Gabungkan unit fisik menjadi baris nama barang + jumlah.
     *
     * @return array<int, array{name: string, quantity: int}>
     */
    public function groupedItems(Collection $details): array
    {
        return $details
            ->groupBy(fn ($detail): string => $detail->masterItem?->name ?? 'Peralatan Camping')
            ->map(fn (Collection $group, string $name): array => [
                'name' => $name,
                'quantity' => $group->count(),
            ])
            ->values()
            ->all();
    }

    /**
     * Frasa batas kembali relatif terhadap hari ini (HARI INI / BESOK / N hari).
     */
    public function dueLabel(): string
    {
        $dueDate = $this->rental->returnDateTime()->startOfDay();
        $today = now($dueDate->timezone)->startOfDay();
        $days = (int) $today->diffInDays($dueDate, false);

        return match (true) {
            $days <= 0 => 'HARI INI',
            $days === 1 => 'BESOK',
            default => "dalam {$days} hari",
        };
    }

    /**
     * Ringkasan denda keterlambatan per barang per hari.
     *
     * @return array{
     *     items: array<int, array{name: string, rate: float}>,
     *     daily_total: float,
     *     uniform_rate: float|null,
     *     example_three_days: float
     * }|null
     */
    public function lateFeeSummary(Collection $items): ?array
    {
        $rates = $items
            ->map(fn ($detail): array => [
                'name' => $detail->masterItem?->name ?? 'Barang',
                'rate' => (float) $detail->late_fee_per_day_snapshot,
            ])
            ->filter(fn (array $row): bool => $row['rate'] > 0)
            ->values();

        if ($rates->isEmpty()) {
            return null;
        }

        $dailyTotal = (float) $rates->sum('rate');
        $minRate = (float) $rates->min('rate');
        $maxRate = (float) $rates->max('rate');

        return [
            'items' => $rates->all(),
            'daily_total' => $dailyTotal,
            'uniform_rate' => $minRate === $maxRate ? $minRate : null,
            'example_three_days' => $dailyTotal * 3,
        ];
    }
}
