<?php

namespace App\Runs;

use App\Models\ProcessingRun;

/**
 * Pekerjaan satu jenis run (deteksi, hapus, ekspor, ...). Dijalankan oleh job ProcessRun di antrean.
 *
 * Handler hanya mengerjakan isinya; status, progres, waktu total, pembatalan, coba ulang galat vision
 * sementara, dan pemetaan galat ke kode aman diurus ProcessRun. Handler WAJIB idempoten: bila vision
 * sibuk/terputus, handle() dipanggil ulang dari awal.
 */
interface RunHandler
{
    /**
     * Aturan validasi untuk `params` (tanpa awalan `params.`), dipakai StoreRunRequest.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array;

    /**
     * Kerjakan run. Lempar RunFailure untuk galat dengan kode aman, VisionException untuk galat vision.
     *
     * @return array<string, mixed> hasil yang disimpan di processing_runs.result dan dikirim ke browser
     */
    public function handle(ProcessingRun $run, RunContext $context): array;
}
