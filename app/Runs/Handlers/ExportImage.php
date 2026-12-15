<?php

namespace App\Runs\Handlers;

use App\Domain\Document\DefaultDocument;
use App\Enums\AssetKind;
use App\Models\Asset;
use App\Models\ProcessingRun;
use App\Runs\RunContext;
use App\Runs\RunFailure;
use App\Runs\RunHandler;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\VisionClient;
use Illuminate\Validation\Rule;

/**
 * Run `export` (T-25, ExportJob): render seluruh lapisan di vision (/v1/export), bakar label bila aktif,
 * sematkan metadata ARSITEKTUR §4.4, dan simpan hasil sebagai aset `export` untuk diunduh.
 */
final class ExportImage implements RunHandler
{
    public const FORMATS = ['png', 'jpg'];

    public function __construct(
        private readonly VisionClient $vision,
        private readonly ProjectStorage $storage,
    ) {}

    public static function rules(): array
    {
        return [
            'format' => ['sometimes', 'string', Rule::in(self::FORMATS)],
            'quality' => ['sometimes', 'integer', 'between:60,100'],
            'scale' => ['sometimes', 'numeric', 'between:0.25,1'],
        ];
    }

    public function handle(ProcessingRun $run, RunContext $context): array
    {
        $project = $run->loadMissing('project')->project;
        $params = $run->params ?? [];
        $format = in_array($params['format'] ?? null, self::FORMATS, true) ? (string) $params['format'] : 'png';
        $quality = is_numeric($params['quality'] ?? null) ? max(60, min(100, (int) $params['quality'])) : 90;
        $scale = is_numeric($params['scale'] ?? null) ? max(0.25, min(1.0, (float) $params['scale'])) : 1.0;

        $originalId = $project->original_asset_id ?? throw new RunFailure('server_error', 'no_original');
        $revision = $project->revisions()->where('seq', $project->current_revision)->first();
        $document = $revision !== null ? $revision->document : DefaultDocument::forImageHeight($project->height);

        $originalBytes = $context->stage('read', fn () => $this->storage->read($this->storage->find($project, $originalId)));

        $patchMeta = [];
        $patchFiles = [];
        foreach ((array) ($document['patches'] ?? []) as $patch) {
            $asset = $this->storage->find($project, (string) $patch['assetId']);
            $patchFiles[] = $context->stage('read', fn () => $this->storage->read($asset));
            $patchMeta[] = [
                'x' => (int) $patch['x'],
                'y' => (int) $patch['y'],
                'source' => (string) $patch['source'],
            ];
        }
        $context->progress(25);

        $textLayers = array_map(static function (array $layer): array {
            $font = is_array($layer['font'] ?? null) ? $layer['font'] : [];
            $fit = is_array($layer['fit'] ?? null) ? $layer['fit'] : [];
            $texture = is_array($layer['texture'] ?? null) ? $layer['texture'] : [];
            $stroke = is_array($layer['stroke'] ?? null) ? $layer['stroke'] : null;
            $shadow = is_array($layer['shadow'] ?? null) ? $layer['shadow'] : null;

            return [
                'text' => (string) ($layer['text'] ?? ''),
                'quad' => $layer['quad'] ?? [],
                'font_id' => (string) ($font['id'] ?? config('menimpa.default_font', 'anton-regular')),
                'fill' => (string) ($layer['fill'] ?? '#ffffff'),
                'stroke' => $stroke !== null ? [
                    'color' => (string) ($stroke['color'] ?? '#000000'),
                    'width' => (float) ($stroke['width'] ?? 0),
                ] : null,
                'shadow' => $shadow !== null ? [
                    'color' => (string) ($shadow['color'] ?? '#00000080'),
                    'dx' => (float) ($shadow['dx'] ?? 0),
                    'dy' => (float) ($shadow['dy'] ?? 0),
                    'blur' => (float) ($shadow['blur'] ?? 0),
                ] : null,
                'align' => (string) ($layer['align'] ?? 'center'),
                'uppercase' => (bool) ($layer['uppercase'] ?? false),
                'tracking' => (float) ($layer['tracking'] ?? 0),
                'line_height' => (float) ($layer['lineHeight'] ?? 1.1),
                'fit' => [
                    'mode' => (string) ($fit['mode'] ?? 'auto'),
                    'min_size' => (float) ($fit['minSize'] ?? 12),
                    'size' => (float) ($fit['size'] ?? 32),
                ],
                'texture' => [
                    'enabled' => (bool) ($texture['enabled'] ?? true),
                    'strength' => (float) ($texture['strength'] ?? 0.8),
                ],
            ];
        }, (array) ($document['textLayers'] ?? []));

        $docLabel = is_array($document['label'] ?? null) ? $document['label'] : [];
        $label = [
            'enabled' => (bool) ($docLabel['enabled'] ?? true),
            'x' => (float) ($docLabel['x'] ?? 0.98),
            'y' => (float) ($docLabel['y'] ?? 0.98),
            'anchor' => (string) ($docLabel['anchor'] ?? 'br'),
            'size' => (float) ($docLabel['size'] ?? 0.02),
            'opacity' => (float) ($docLabel['opacity'] ?? 0.7),
            'text_key' => (string) ($docLabel['textKey'] ?? 'editan_parodi'),
        ];

        $visionParams = [
            'format' => $format,
            'quality' => $quality,
            'scale' => $scale,
            'app_version' => (string) config('menimpa.version', '0.1.0'),
            'patches' => $patchMeta,
            'text_layers' => $textLayers,
            'label' => $label,
        ];

        $files = ['original' => $originalBytes];
        if ($patchFiles !== []) {
            $files['patches'] = $patchFiles;
        }

        $result = $context->stage('vision', fn () => $this->vision->call(
            '/v1/export',
            $visionParams,
            $files,
            timeout: VisionClient::exportTimeout(),
        ));
        $context->record((array) ($result->data['timings'] ?? []));
        $context->progress(85);

        $width = is_numeric($result->data['width'] ?? null) ? (int) $result->data['width'] : null;
        $height = is_numeric($result->data['height'] ?? null) ? (int) $result->data['height'] : null;
        $asset = $context->stage('save', fn () => $this->storage->store(
            $project,
            AssetKind::Export,
            (string) $result->body,
            $format,
            [
                'format' => $format,
                'quality' => $quality,
                'scale' => $scale,
                'label_visible' => $label['enabled'],
                'run_id' => $run->id,
            ],
            $width,
            $height,
        ));
        $context->progress(100);

        return [
            'asset_id' => $asset->id,
            'download_url' => route('api.exports.download', ['asset' => $asset->id], false),
            'filename' => self::downloadFilename($asset),
            'format' => $format,
            'width' => $asset->width,
            'height' => $asset->height,
            'bytes' => $asset->bytes,
            'label_visible' => $label['enabled'],
        ];
    }

    public static function downloadFilename(Asset $asset): string
    {
        $ext = $asset->mime === 'image/jpeg' ? 'jpg' : 'png';
        $date = ($asset->created_at ?? now())->format('Ymd');

        return "menimpa-{$date}-{$asset->id}.{$ext}";
    }
}
