<?php

namespace App\Domain\Document;

use App\Models\Asset;
use App\Models\Project;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Memvalidasi dokumen editor (schemaVersion 1) sebelum disimpan sebagai revisi.
 *
 * Aturan: struktur & kunci yang diizinkan, batas jumlah lapisan, panjang teks, rentang angka, asset id milik
 * proyek yang sama, dan aturan label minimum. Mematikan label (`enabled: false`) hanya diterima lewat endpoint
 * konfirmasi khusus (opsi `allowLabelDisable`), atau bila label proyek memang sudah nonaktif sebelumnya.
 *
 * `mask` (T-17, opsional): masker hapus seukuran gambar yang diubah kuas (`assetId`) dan masker yang sudah
 * diterapkan patch (`appliedAssetId`, null = gabungan masker patch). "Hapus ulang" memproses selisih keduanya.
 */
final class DocumentValidator
{
    /** ULID huruf kecil, sesuai yang disimpan HasUlids Laravel. */
    private const ULID = 'regex:/^[0-9a-hjkmnp-tv-z]{26}$/';

    private const COLOR = 'regex:/^#[0-9A-Fa-f]{6}([0-9A-Fa-f]{2})?$/';

    private const FONT_ID = 'regex:/^[a-z0-9][a-z0-9-]{0,79}$/';

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>|null  $previous  dokumen revisi aktif saat ini (null untuk proyek baru)
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(
        array $document,
        Project $project,
        ?array $previous = null,
        bool $allowLabelDisable = false,
    ): array {
        $limits = DocumentSchema::limits();

        $this->guardSize($document, $limits['max_bytes']);
        $this->guardTopLevelKeys($document);

        $rules = $this->rules($limits);
        if (is_array($document['mask'] ?? null)) {
            $rules['mask.assetId'] = ['required', 'string', self::ULID];
            $rules['mask.appliedAssetId'] = ['present', 'nullable', 'string', self::ULID];
        }

        $validator = Validator::make($document, $rules, [
            'textLayers.*.text.max' => 'Teks maksimal :max karakter per lapisan.',
            'label.opacity.min' => 'Opasitas label minimal :min.',
            'label.size.min' => 'Ukuran label terlalu kecil.',
        ]);

        $validator->after(function ($validator) use ($document, $project, $previous, $allowLabelDisable, $limits): void {
            if ($validator->errors()->isNotEmpty()) {
                return; // struktur salah: jangan lanjutkan pemeriksaan yang mengandalkan struktur
            }

            $this->checkLabel($validator, $document, $project, $previous, $allowLabelDisable, $limits['label']);
            $this->checkAssets($validator, $document, $project);
        });

        $validator->validate();

        return $document;
    }

    /**
     * @param  array<string, mixed>  $limits
     * @return array<string, mixed>
     */
    private function rules(array $limits): array
    {
        $coord = ['required', 'numeric', 'between:-'.$limits['max_coordinate'].','.$limits['max_coordinate']];
        $texture = ['enabled' => ['required', 'boolean:strict'], 'strength' => ['required', 'numeric', 'between:0,1']];

        $rules = [
            'schemaVersion' => ['required', 'integer', Rule::in([DocumentSchema::VERSION])],

            'patches' => ['present', 'array', 'list', 'max:'.$limits['max_patches']],
            'patches.*' => [self::keys('patch')],
            'patches.*.assetId' => ['required', 'string', self::ULID],
            'patches.*.x' => ['required', 'integer', 'between:-'.$limits['max_coordinate'].','.$limits['max_coordinate']],
            'patches.*.y' => ['required', 'integer', 'between:-'.$limits['max_coordinate'].','.$limits['max_coordinate']],
            'patches.*.source' => ['required', Rule::in(DocumentSchema::PATCH_SOURCES)],
            'patches.*.maskAssetId' => ['nullable', 'string', self::ULID],

            'textLayers' => ['present', 'array', 'list', 'max:'.$limits['max_text_layers']],
            'textLayers.*' => [self::keys('textLayer')],
            'textLayers.*.id' => ['required', 'string', 'regex:/^tl_[A-Za-z0-9]{1,32}$/', 'distinct:strict'],
            'textLayers.*.regionIds' => ['present', 'array', 'list', 'max:'.$limits['max_regions_per_layer']],
            'textLayers.*.regionIds.*' => ['integer', 'min:1'],
            'textLayers.*.text' => ['present', 'nullable', 'string', 'max:'.$limits['max_text_length']],
            'textLayers.*.quad' => ['required', 'array', 'list', 'size:4'],
            'textLayers.*.quad.*' => ['required', 'array', 'list', 'size:2'],
            'textLayers.*.quad.*.*' => $coord,
            'textLayers.*.font' => ['required', self::keys('font')],
            'textLayers.*.font.id' => ['required', 'string', self::FONT_ID],
            'textLayers.*.font.candidates' => ['present', 'array', 'list', 'max:'.$limits['max_font_candidates']],
            'textLayers.*.font.candidates.*' => ['string', self::FONT_ID],
            'textLayers.*.font.rankSource' => ['required', Rule::in(DocumentSchema::RANK_SOURCES)],
            'textLayers.*.fill' => ['required', 'string', self::COLOR],
            'textLayers.*.stroke' => ['present', 'nullable', self::keys('stroke')],
            'textLayers.*.stroke.color' => ['required_with:textLayers.*.stroke', 'string', self::COLOR],
            'textLayers.*.stroke.width' => ['required_with:textLayers.*.stroke', 'numeric', 'between:0,100'],
            'textLayers.*.shadow' => ['present', 'nullable', self::keys('shadow')],
            'textLayers.*.shadow.color' => ['required_with:textLayers.*.shadow', 'string', self::COLOR],
            'textLayers.*.shadow.dx' => ['required_with:textLayers.*.shadow', 'numeric', 'between:-500,500'],
            'textLayers.*.shadow.dy' => ['required_with:textLayers.*.shadow', 'numeric', 'between:-500,500'],
            'textLayers.*.shadow.blur' => ['required_with:textLayers.*.shadow', 'numeric', 'between:0,200'],
            'textLayers.*.align' => ['required', Rule::in(DocumentSchema::ALIGNS)],
            'textLayers.*.uppercase' => ['required', 'boolean:strict'],
            'textLayers.*.tracking' => ['required', 'numeric', 'between:-1,2'],
            'textLayers.*.lineHeight' => ['required', 'numeric', 'between:0.5,3'],
            'textLayers.*.fit' => ['required', self::keys('fit')],
            'textLayers.*.fit.mode' => ['required', Rule::in(DocumentSchema::FIT_MODES)],
            'textLayers.*.fit.minSize' => ['required', 'integer', 'between:4,1000'],
            'textLayers.*.fit.size' => ['required', 'numeric', 'between:4,2000'],
            'textLayers.*.texture' => ['required', self::keys('texture')],
            'textLayers.*.renderAssetId' => ['present', 'nullable', 'string', self::ULID],

            'overlays' => ['present', 'array', 'list', 'max:'.$limits['max_overlays']],
            'overlays.*' => [self::keys('overlay')],
            'overlays.*.id' => ['required', 'string', 'regex:/^ov_[A-Za-z0-9]{1,32}$/', 'distinct:strict'],
            'overlays.*.assetId' => ['required', 'string', self::ULID],
            'overlays.*.maskAssetId' => ['present', 'nullable', 'string', self::ULID],
            'overlays.*.x' => $coord,
            'overlays.*.y' => $coord,
            'overlays.*.scale' => ['required', 'numeric', 'between:0.01,20'],
            'overlays.*.rotation' => ['required', 'numeric', 'between:-360,360'],
            'overlays.*.flipX' => ['required', 'boolean:strict'],
            'overlays.*.feather' => ['required', 'numeric', 'between:0,200'],
            'overlays.*.opacity' => ['required', 'numeric', 'between:0,1'],
            'overlays.*.colorMatch' => ['required', 'boolean:strict'],
            'overlays.*.texture' => ['required', self::keys('texture')],

            'label' => ['required', self::keys('label')],
            'label.enabled' => ['required', 'boolean:strict'],
            'label.x' => ['required', 'numeric', 'between:0,1'],
            'label.y' => ['required', 'numeric', 'between:0,1'],
            'label.anchor' => ['required', Rule::in(DocumentSchema::LABEL_ANCHORS)],
            'label.size' => ['required', 'numeric', 'min:'.$limits['label']['min_size'], 'max:'.$limits['label']['max_size']],
            'label.opacity' => ['required', 'numeric', 'min:'.$limits['label']['min_opacity'], 'max:1'],
            'label.textKey' => ['required', Rule::in(DocumentSchema::LABEL_TEXT_KEYS)],

            'mask' => ['sometimes', 'nullable', self::keys('mask')],
        ];

        foreach ($texture as $key => $rule) {
            $rules["textLayers.*.texture.$key"] = $rule;
            $rules["overlays.*.texture.$key"] = $rule;
        }

        return $rules;
    }

    private static function keys(string $object): string
    {
        return 'array:'.implode(',', DocumentSchema::KEYS[$object]);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function guardSize(array $document, int $maxBytes): void
    {
        $encoded = json_encode($document);
        if ($encoded === false || strlen($encoded) > $maxBytes) {
            throw ValidationException::withMessages(['document' => 'Dokumen editor terlalu besar.']);
        }
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function guardTopLevelKeys(array $document): void
    {
        $unknown = array_diff(array_keys($document), DocumentSchema::KEYS['document']);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['document' => 'Dokumen berisi kunci yang tidak dikenal.']);
        }
    }

    /**
     * @param  \Illuminate\Validation\Validator  $validator
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>|null  $previous
     * @param  array{min_px: int}  $label
     */
    private function checkLabel($validator, array $document, Project $project, ?array $previous, bool $allowDisable, array $label): void
    {
        $size = (float) Arr::get($document, 'label.size');
        if ($size * $project->height < $label['min_px']) {
            $validator->errors()->add('label.size', "Tinggi label minimal {$label['min_px']} px.");
        }

        $enabled = Arr::get($document, 'label.enabled');
        $wasDisabled = $previous !== null && Arr::get($previous, 'label.enabled') === false;
        if ($enabled === false && ! $allowDisable && ! $wasDisabled) {
            $validator->errors()->add(
                'label.enabled',
                'Label hanya bisa dinonaktifkan lewat dialog konfirmasi.',
            );
        }
    }

    /**
     * Semua asset id di dokumen harus milik proyek yang sama.
     *
     * @param  \Illuminate\Validation\Validator  $validator
     * @param  array<string, mixed>  $document
     */
    private function checkAssets($validator, array $document, Project $project): void
    {
        $refs = [];
        foreach (Arr::dot($document) as $path => $value) {
            if (is_string($value) && preg_match('/(^|\.)(assetId|maskAssetId|renderAssetId|appliedAssetId)$/', (string) $path)) {
                $refs[(string) $path] = $value;
            }
        }
        if ($refs === []) {
            return;
        }

        $owned = Asset::query()
            ->where('project_id', $project->id)
            ->whereIn('id', array_values(array_unique($refs)))
            ->pluck('id')
            ->all();

        foreach ($refs as $path => $id) {
            if (! in_array($id, $owned, true)) {
                $validator->errors()->add($path, 'Berkas tidak ditemukan di proyek ini.');
            }
        }
    }
}
