<?php

namespace App\Console\Commands;

use App\Services\Projects\ProjectPruner;
use App\Support\Bytes;
use Illuminate\Console\Command;

class PruneProjects extends Command
{
    protected $signature = 'menimpa:prune
        {--dry-run : Hanya tampilkan apa yang akan dihapus}
        {--all : Hapus SEMUA proyek yang tidak disimpan, bukan hanya yang kedaluwarsa}';

    protected $description = 'Hapus berkas & data proyek kedaluwarsa (retensi) dan folder proyek yatim. Proyek tersimpan tidak disentuh.';

    public function handle(ProjectPruner $pruner): int
    {
        $dry = (bool) $this->option('dry-run');
        $all = (bool) $this->option('all');
        $summary = $dry ? $pruner->preview($all) : $pruner->prune($all);
        $s = $summary->toArray();

        $verb = $dry ? 'Akan dihapus' : 'Dihapus';
        $this->line(sprintf(
            '%s: %d proyek%s, %d folder yatim, %d berkas (%s).',
            $verb,
            $s['projects'],
            $all ? ' (semua yang tidak disimpan)' : ' kedaluwarsa',
            $s['orphan_directories'],
            $s['files'],
            Bytes::human($s['bytes']),
        ));
        if ($dry) {
            $this->comment('Mode --dry-run: tidak ada yang dihapus.');
        }

        return self::SUCCESS;
    }
}
