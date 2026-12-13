<?php

namespace App\Console\Commands;

use App\Services\Fonts\FontLibrary;
use Illuminate\Console\Command;
use RuntimeException;

class SyncFonts extends Command
{
    protected $signature = 'menimpa:fonts-sync
        {--dry-run : Hanya tampilkan perubahan tanpa menyimpan}';

    protected $description = 'Samakan tabel fonts dengan fonts/manifest.json (idempoten; aman dijalankan berulang).';

    public function handle(FontLibrary $library): int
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

        return $s['skipped'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
