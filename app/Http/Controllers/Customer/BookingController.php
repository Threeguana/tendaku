<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\Rental;
use App\Services\Booking\BookingReceiptService;
use App\Services\Booking\RentalAccessGuard;
use App\Services\Booking\RentalService;
use App\Services\Payment\MidtransService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class BookingController extends Controller
{
    private const PER_PAGE = 10;

    private const MIDTRANS_CHANNEL = 'midtrans';

    private const RENTAL_PENDING = 'pending';

    private const PAYMENT_PENDING = 'pending';

    private const PAYMENT_PAID = 'paid';

    private const PAYABLE_TYPES = ['full', 'dp'];

    public function __construct(private readonly RentalAccessGuard $accessGuard) {}

    /**
     * Riwayat sewa customer (harus login).
     */
    public function index(Request $request): View|RedirectResponse
    {
        Rental::query()
            ->where('user_id', Auth::id())
            ->where('status', self::RENTAL_PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->get()
            ->each->expireIfPastDue();

        $allowedStatuses = array_keys(config('booking.statuses', []));

        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in($allowedStatuses)],
        ]);

        $status = $validated['status'] ?? '';

        if ($status === 'returned') {
            return redirect()->route('customer.booking.index', ['status' => 'completed']);
        }

        $rentals = Rental::query()
            ->where('user_id', Auth::id())
            ->when(
                $status !== '',
                fn ($query) => $status === 'completed'
                    ? $query->whereIn('status', ['completed', 'returned'])
                    : $query->where('status', $status)
            )
            ->with([
                'vendor:id,name,phone,city',
                'details.masterItem.primaryImage',
                'payments:id,rental_id,status',
            ])
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('customer.booking.index', compact('rentals', 'status'));
    }

    /**
     * Halaman status booking & rental.
     */
    public function status(Request $request, string $code, MidtransService $midtrans): View
    {
        $rental = $this->findAuthorizedRental($request, $code);

        // Otomatis ubah status menjadi expired jika batas waktu pembayaran (5 menit) telah lewat
        $rental->expireIfPastDue();

        $rental->loadMissing([
            'vendor',
            'customer',
            'details.masterItem',
            'details.itemUnit',
            'returnedBy',
            'payments' => fn ($query) => $query->latest('id'),
        ]);

        $latestPayment = $rental->payments->firstWhere('channel', self::MIDTRANS_CHANNEL);

        // Jika payment masih pending, siapkan detail metode yang dipilih pelanggan.
        if ($latestPayment && $latestPayment->status === 'pending') {
            try {
                if ($latestPayment->payment_channel === 'qris') {
                    if (empty($latestPayment->qris_details)) {
                        $midtrans->chargeQris($latestPayment);
                        $latestPayment->refresh();
                        $rental->refresh();
                    }
                } elseif (empty($latestPayment->va_details)) {
                    $bank = $this->resolveBank($latestPayment->payment_channel);
                    if ($bank !== null) {
                        $midtrans->chargeBankTransfer($latestPayment, $bank);
                        $latestPayment->refresh();
                        $rental->refresh();
                    }
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return view('customer.booking.status', compact('rental', 'latestPayment'));
    }

    /**
     * Polling: sinkronkan status pembayaran dengan Midtrans.
     */
    public function syncPayment(Request $request, string $code, MidtransService $midtrans): JsonResponse
    {
        $rental = $this->findAuthorizedRental($request, $code);

        // Ambil payment pending terakhir, atau payment paid terakhir jika sudah lunas
        $payment = $this->midtransPayments($rental)
            ->whereNotNull('order_id')
            ->where('status', self::PAYMENT_PENDING)
            ->latest('id')
            ->first()
            ?? $this->midtransPayments($rental)
                ->whereNotNull('order_id')
                ->latest('id')
                ->first();

        if (! $payment) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tidak ditemukan tagihan pembayaran online aktif untuk rental ini.',
            ], 404);
        }

        // Jika payment belum 'paid', sinkronkan status dengan Midtrans API
        if ($payment->status !== self::PAYMENT_PAID) {
            $payment = $midtrans->syncStatus($payment);
        }

        $rental->refresh();

        $isPaid = $payment->status === self::PAYMENT_PAID
            || $rental->payments()->where('status', self::PAYMENT_PAID)->exists();

        return response()->json([
            'status' => 'success',
            'order_id' => $payment->order_id,
            'payment_status' => $payment->status,
            'rental_status' => $rental->status,
            'is_paid' => $isPaid,
            'paid_at' => $payment->paid_at?->timezone(config('app.timezone', 'Asia/Jakarta'))->translatedFormat('d M Y, H:i T'),
            'paid_at_text' => $payment->paid_at?->timezone(config('app.timezone', 'Asia/Jakarta'))->translatedFormat('d M, H:i'),
            'message' => $isPaid
                ? 'Pembayaran berhasil diverifikasi! Pesanan Anda telah dikonfirmasi.'
                : 'Status pembayaran saat ini: '.$payment->status,
        ]);
    }

    /**
     * Ambil rincian nomor Virtual Account untuk rental yang masih menunggu pembayaran.
     */
    public function pay(Request $request, string $code, MidtransService $midtrans): JsonResponse
    {
        $rental = $this->findAuthorizedRental($request, $code);

        abort_unless(
            $rental->status === self::RENTAL_PENDING,
            422,
            'Rental ini tidak lagi menunggu pembayaran.',
        );

        $payment = $this->midtransPayments($rental)
            ->where('status', self::PAYMENT_PENDING)
            ->whereIn('payment_type', self::PAYABLE_TYPES)
            ->latest('id')
            ->firstOrFail();

        if ($payment->payment_channel === 'qris') {
            $qrisInfo = $payment->qris_details ?? $midtrans->chargeQris($payment);

            return response()->json([
                'status' => 'success',
                'order_id' => $payment->order_id,
                'is_qris' => true,
                'qris_info' => $qrisInfo,
                'amount' => (int) $payment->amount,
            ]);
        }

        $selectedBank = $request->input('bank');
        if (! $selectedBank) {
            $selectedBank = $this->resolveBank($payment->payment_channel);
        }
        abort_unless(
            is_string($selectedBank) && array_key_exists($selectedBank, config('payment.va_banks', [])),
            422,
            'Pilih bank terlebih dahulu.',
        );

        $vaInfo = $payment->va_details;
        if (empty($vaInfo)) {
            $vaInfo = $midtrans->chargeBankTransfer($payment, $selectedBank);
            $payment->refresh();
        }

        return response()->json([
            'status' => 'success',
            'order_id' => $payment->order_id,
            'is_qris' => false,
            'va_info' => $vaInfo,
            'amount' => (int) $payment->amount,
        ]);
    }

    /**
     * Sajikan gambar QRIS Midtrans untuk pemilik booking yang berhak.
     */
    public function qrisImage(Request $request, string $code, MidtransService $midtrans): Response
    {
        $rental = $this->findAuthorizedRental($request, $code);
        $payment = $this->midtransPayments($rental)
            ->where('status', self::PAYMENT_PENDING)
            ->whereIn('payment_type', self::PAYABLE_TYPES)
            ->where('payment_channel', 'qris')
            ->latest('id')
            ->firstOrFail();

        abort_if(empty($payment->qris_details), 404, 'Gambar QRIS belum tersedia.');

        return response($midtrans->getQrisImage($payment), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Receipt order. Secara default langsung diunduh sebagai PDF;
     * tambahkan ?format=html untuk melihat versi halaman web.
     */
    public function receipt(
        Request $request,
        string $code,
        BookingReceiptService $receiptService
    ): View|Response {
        $rental = $this->findAuthorizedRental($request, $code);

        $rental->loadMissing([
            'vendor',
            'customer',
            'pickedUpBy',
            'details.masterItem.category',
            'payments',
        ]);

        $receiptData = array_merge(
            ['rental' => $rental],
            $receiptService->build($rental)
        );

        if ($request->query('format') === 'html') {
            return view('customer.booking.receipt', $receiptData);
        }

        // Pembayaran sudah lunas/DP dan punya bukti: receipt memakai link payment proof.
        $proofUrl = $receiptData['paidPayment']?->payment_proof_url;

        if (is_string($proofUrl) && preg_match('#^https?://#i', $proofUrl)
            && filter_var($proofUrl, FILTER_VALIDATE_URL)) {
            return redirect()->away($proofUrl);
        }

        return Pdf::loadView('customer.booking.receipt-pdf', $receiptData)
            ->setPaper('a5')
            ->download('receipt-'.$rental->booking_code.'.pdf');
    }

    /**
     * Batalkan pesanan sebelum serah terima (form pop-up di langkah serah terima).
     */
    public function cancel(Request $request, string $code, RentalService $rentals, MidtransService $midtrans): RedirectResponse
    {
        $rental = $this->findAuthorizedRental($request, $code);

        $validated = $request->validate([
            'cancel_reason' => ['required', 'string', Rule::in(array_keys(config('booking.cancel_reasons', [])))],
            'cancel_note' => [
                'nullable', 'string', 'max:500',
                Rule::requiredIf(fn () => $request->input('cancel_reason') === 'other'),
            ],
            'confirm_cancel' => ['accepted'],
        ], [
            'cancel_reason.required' => 'Pilih alasan pembatalan.',
            'cancel_note.required' => 'Jelaskan alasan pembatalan Anda.',
            'confirm_cancel.accepted' => 'Centang persetujuan pembatalan terlebih dahulu.',
        ]);

        $hadPaidPayment = $rental->hasPaidPayment();
        $pendingOnline = $this->midtransPayments($rental)
            ->where('status', self::PAYMENT_PENDING)
            ->whereNotNull('order_id')
            ->get();

        try {
            $rentals->cancel($rental, $validated['cancel_reason'], $validated['cancel_note'] ?? null);
        } catch (RuntimeException $exception) {
            return redirect()
                ->route('booking.status', $rental->booking_code)
                ->with('error', $exception->getMessage());
        }

        foreach ($pendingOnline as $payment) {
            $midtrans->cancelTransaction($payment);
        }

        return redirect()
            ->route('booking.status', $rental->booking_code)
            ->with('success', $hadPaidPayment
                ? 'Pesanan dibatalkan. Karena pesanan sudah dibayar, silakan hubungi vendor untuk proses pengembalian dana.'
                : 'Pesanan berhasil dibatalkan.');
    }

    /**
     * Tampilkan foto jaminan KTP (hanya untuk yang berhak).
     */
    public function collateralPhoto(Request $request, string $code): Response
    {
        $rental = $this->findAuthorizedRental($request, $code);
        $photoPath = $rental->ktp_collateral_photo_url;

        abort_if(empty($photoPath), 404, 'Foto jaminan KTP belum tersedia.');

        foreach ($this->collateralDisks() as $disk) {
            if ($disk->exists($photoPath)) {
                return $disk->response($photoPath);
            }
        }

        // Foto disimpan sebagai URL eksternal
        abort_unless(filter_var($photoPath, FILTER_VALIDATE_URL), 404, 'Foto jaminan KTP tidak ditemukan.');

        return redirect()->away($photoPath);
    }

    private function resolveBank(?string $channel): ?string
    {
        if (! $channel) {
            return null;
        }

        $bank = str_replace('_va', '', strtolower($channel));

        return array_key_exists($bank, config('payment.va_banks', [])) ? $bank : null;
    }

    /**
     * Disk tempat foto jaminan mungkin disimpan.
     *
     * @return Filesystem[]
     */
    private function collateralDisks(): array
    {
        return [
            Storage::disk((string) config('filesystems.documents_disk', 'public')),
            Storage::disk('public'),
            Storage::disk(),
        ];
    }

    /**
     * Relasi pembayaran Midtrans milik rental.
     */
    private function midtransPayments(Rental $rental): HasMany
    {
        return $rental->payments()->where('channel', self::MIDTRANS_CHANNEL);
    }

    /**
     * Cari rental dari kode booking, lalu pastikan request berhak mengaksesnya.
     */
    private function findAuthorizedRental(Request $request, string $code): Rental
    {
        $rental = Rental::query()
            ->where('booking_code', strtoupper($code))
            ->firstOrFail();

        $this->accessGuard->authorize($request, $rental);

        return $rental;
    }
}
