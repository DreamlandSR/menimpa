<?php

use App\Domain\Document\DocumentSchema;
use App\Enums\AssetKind;

it('nilai tetap dokumen PHP sama dengan contract.json (cermin resources/js/types/document.ts)', function () {
    $contract = jsonFixture('document/contract.json');

    expect(DocumentSchema::VERSION)->toBe($contract['schemaVersion'])
        ->and(DocumentSchema::PATCH_SOURCES)->toBe($contract['patchSources'])
        ->and(DocumentSchema::RANK_SOURCES)->toBe($contract['rankSources'])
        ->and(DocumentSchema::ALIGNS)->toBe($contract['aligns'])
        ->and(DocumentSchema::FIT_MODES)->toBe($contract['fitModes'])
        ->and(DocumentSchema::LABEL_ANCHORS)->toBe($contract['labelAnchors'])
        ->and(DocumentSchema::LABEL_TEXT_KEYS)->toBe($contract['labelTextKeys'])
        ->and(DocumentSchema::KEYS)->toBe($contract['keys']);
});

it('batas dokumen di config sama dengan contract.json', function () {
    $limits = DocumentSchema::limits();
    $expected = jsonFixture('document/contract.json')['limits'];

    $camel = function (array $values) use (&$camel): array {
        $out = [];
        foreach ($values as $key => $value) {
            $out[lcfirst(str_replace('_', '', ucwords((string) $key, '_')))] = is_array($value) ? $camel($value) : $value;
        }

        return $out;
    };

    expect($camel($limits))->toEqual($expected);
});

it('jenis asset tetap sesuai ARSITEKTUR §5', function () {
    expect(AssetKind::values())->toBe([
        'original', 'mask', 'patch', 'overlay_source', 'overlay_mask', 'render', 'sam_embedding', 'export', 'thumbnail',
    ]);
});
