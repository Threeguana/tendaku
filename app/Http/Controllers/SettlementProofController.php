<?php

namespace App\Http\Controllers;

use App\Models\Settlement;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class SettlementProofController extends Controller
{
    /**
     * Sajikan bukti transfer settlement dari disk privat.
     *
     * Hanya super admin dan owner vendor pemilik batch yang boleh membuka.
     */
    public function __invoke(Request $request, Settlement $settlement): Response
    {
        $user = $request->user();

        abort_unless(
            $user?->isSuperAdmin() || (int) $user?->vendor_id === (int) $settlement->vendor_id,
            403,
            'Anda tidak berhak membuka bukti transfer ini.',
        );

        abort_if(blank($settlement->proof_url), 404, 'Bukti transfer belum tersedia.');

        // Data lama menyimpan URL publik, bukan path.
        if (filter_var($settlement->proof_url, FILTER_VALIDATE_URL)) {
            return redirect()->away($settlement->proof_url);
        }

        foreach ($this->proofDisks() as $disk) {
            if ($disk->exists($settlement->proof_url)) {
                return $disk->response($settlement->proof_url);
            }
        }

        abort(404, 'File bukti transfer tidak ditemukan.');
    }

    /**
     * Disk tempat bukti transfer mungkin disimpan.
     *
     * @return array<int, FilesystemAdapter>
     */
    private function proofDisks(): array
    {
        return array_map(
            fn (string $disk): FilesystemAdapter => Storage::disk($disk),
            array_unique([
                (string) config('filesystems.documents_disk', 'public'),
                'public',
            ]),
        );
    }
}
