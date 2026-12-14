<?php

namespace App\Console\Commands;

use App\Services\Fonts\FontLibrary;
use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;
use Illuminate\Console\Command;
use RuntimeException;

class SyncFonts extends Command
{
    protected $signature = 'menimpa:fonts-sync
        {--dry-run : Hanya tampilkan perubahan tanpa menyimpan}';

    protected $description = 'Samakan tabel fonts dengan fonts/manifest.json (idempoten; aman dijalankan berulang).';

    public function handle(FontLibrary $library, VisionClient $vision): int
    {
        try {
            $s = $library->sync((bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($s['skipped'] as $id => $problems) {
            $this->warn("Dilewati {$id}: ".implode(', ', $problems));
        }
        $this->line(sprintf(
            '%s: %d baru, %d diperbarui, %d tetap, %d dihapus, %d dilewati.',
            $this->option('dry-run') ? 'Akan disinkronkan' : 'Font disinkronkan',
            $s['added'],
            $s['updated'],
            $s['unchanged'],
            $s['removed'],
            count($s['skipped']),
        ));

        if (! $this->option('dry-run') && $s['skipped'] === [] && (! app()->runningUnitTests() || config('services.vision.url') !== 'http://127.0.0.1:8100')) {
            try {
                $res = $vision->call('/v1/fonts/index', timeout: 10);
                $this->line(sprintf('Indeks fitur font vision diperbarui (%d font).', (int) ($res->data['count'] ?? 0)));
            } catch (VisionException) {
                $this->line('Layanan vision belum aktif; indeks fitur font akan dibangun otomatis saat pencocokan.');
            }
        }

        return $s['skipped'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
