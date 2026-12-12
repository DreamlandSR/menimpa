<?php

namespace App\Services\Projects;

use App\Enums\RegionGranularity;
use App\Enums\RegionSource;
use App\Enums\RunType;
use App\Models\Project;
use App\Models\TextRegion;
use App\Runs\RunLauncher;
use App\Runs\RunPresenter;
use App\Support\Geometry\Quad;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Area teks proyek: daftar untuk browser (hasil deteksi + status run deteksi terakhir) dan perubahan manual
 * (T-14): tambah, ubah titik/teks, hapus, gabung menjadi blok, dan pisah kembali.
 *
 * Hierarki: kata → baris (parent_id), baris/area manual → blok. Perubahan area tidak masuk riwayat undo:
 * tabel ini fakta tentang gambar asli, sedangkan editan gambar ada di dokumen revisi.
 */
final class TextRegions
{
    public function __construct(private readonly RunLauncher $runs) {}

    /**
     * @return list<array{id: int, source: string, granularity: string, parent_id: int|null, polygon: list<array{0: float|int, 1: float|int}>, text: string|null, score: float|null}>
     */
    public function list(Project $project): array
    {
        return $project->textRegions()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (TextRegion $r): array => [
                'id' => $r->id,
                'source' => $r->source->value,
                'granularity' => $r->granularity->value,
                'parent_id' => $r->parent_id,
                'polygon' => $r->polygon,
                'text' => $r->ocr_text,
                'score' => $r->ocr_score === null ? null : (float) $r->ocr_score,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{regions: list<array<string, mixed>>, detect_run: array<string, mixed>|null}
     */
    public function state(Project $project): array
    {
        $run = $this->runs->latest($project, RunType::Detect);

        return [
            'regions' => $this->list($project),
            'detect_run' => $run === null ? null : RunPresenter::toArray($run),
        ];
    }

    /**
     * @param  list<array{0: float, 1: float}>  $polygon
     */
    public function create(Project $project, array $polygon, ?string $text): TextRegion
    {
        return $project->textRegions()->create([
            'source' => RegionSource::Manual,
            'granularity' => RegionGranularity::Line,
            'polygon' => $polygon,
            'ocr_text' => $text,
            'ocr_score' => null,
            'sort_order' => ((int) $project->textRegions()->max('sort_order')) + 1,
        ]);
    }

    /**
     * Ubah titik sudut dan/atau isi teks. Kata hasil OCR di dalam baris yang titiknya diubah dibuang karena
     * posisinya tidak lagi cocok (mode Kata lalu menampilkan barisnya utuh).
     *
     * @param  array{polygon?: list<array{0: float, 1: float}>, ocr_text?: string|null}  $changes
     */
    public function update(TextRegion $region, array $changes): TextRegion
    {
        if ($region->granularity === RegionGranularity::Word && isset($changes['polygon'])) {
            throw ValidationException::withMessages(['polygon' => __('editor.region_errors.word_locked')]);
        }

        return DB::transaction(function () use ($region, $changes) {
            if (isset($changes['polygon']) && $changes['polygon'] !== $region->polygon) {
                $region->children()->where('granularity', RegionGranularity::Word)->delete();
            }
            $region->fill($changes)->save();

            return $region;
        });
    }

    /** Hapus area beserta turunannya (kata; anggota blok). */
    public function delete(TextRegion $region): void
    {
        $region->delete(); // FK parent_id cascade
    }

    /**
     * Gabungkan area tingkat atas (baris/area manual/blok) menjadi satu blok. Blok yang ikut digabung
     * dibubarkan dan anggotanya pindah ke blok baru. Poligon blok = persegi berotasi terkecil.
     *
     * @param  list<int>  $ids
     */
    public function merge(Project $project, array $ids): TextRegion
    {
        return DB::transaction(function () use ($project, $ids) {
            $regions = $project->textRegions()->whereIn('id', $ids)->lockForUpdate()->get();
            $invalid = $regions->count() !== count($ids)
                || $regions->contains(fn (TextRegion $r) => $r->granularity === RegionGranularity::Word || $r->parent_id !== null);
            if ($invalid) {
                throw ValidationException::withMessages(['region_ids' => __('editor.region_errors.merge_invalid')]);
            }

            $oldBlocks = $regions->filter(fn (TextRegion $r) => $r->granularity === RegionGranularity::Block);
            $members = $regions->reject(fn (TextRegion $r) => $r->granularity === RegionGranularity::Block)
                ->concat($oldBlocks->isEmpty() ? [] : $project->textRegions()->whereIn('parent_id', $oldBlocks->modelKeys())->get())
                ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
                ->values();

            $points = $members->flatMap(fn (TextRegion $r) => $r->polygon)->values()->all();
            $texts = $members->map(fn (TextRegion $r) => trim((string) $r->ocr_text))->filter()->values();

            $block = $project->textRegions()->create([
                'source' => $members->contains(fn (TextRegion $r) => $r->source === RegionSource::Manual) ? RegionSource::Manual : RegionSource::Ocr,
                'granularity' => RegionGranularity::Block,
                'polygon' => Quad::minAreaRect($points, $project->width, $project->height),
                'ocr_text' => $texts->isEmpty() ? null : mb_substr($texts->implode("\n"), 0, TextRegion::MAX_TEXT_LENGTH),
                'ocr_score' => null,
                'sort_order' => (int) $members->min('sort_order'),
            ]);

            $project->textRegions()->whereIn('id', $members->modelKeys())->update(['parent_id' => $block->id]);
            if ($oldBlocks->isNotEmpty()) {
                $project->textRegions()->whereIn('id', $oldBlocks->modelKeys())->delete();
            }

            return $block;
        });
    }

    /**
     * Pisah blok: anggotanya kembali menjadi area tingkat atas, blok dihapus.
     *
     * @return list<int> id anggota
     */
    public function split(TextRegion $block): array
    {
        if ($block->granularity !== RegionGranularity::Block) {
            throw ValidationException::withMessages(['region' => __('editor.region_errors.not_a_block')]);
        }

        return DB::transaction(function () use ($block) {
            $ids = $block->children()->orderBy('sort_order')->pluck('id')->map(fn ($id) => (int) $id)->all();
            $block->children()->update(['parent_id' => null]); // lepas dulu: hapus blok tidak berantai
            $block->delete();

            return $ids;
        });
    }
}
