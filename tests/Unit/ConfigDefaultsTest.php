<?php

it('menonaktifkan OpenRouter secara default', function () {
    expect(config('services.openrouter.enabled'))->toBeFalse();
});

it('memakai retensi 24 jam dan batas unggah 10 MB secara default', function () {
    expect(config('menimpa.retention_hours'))->toBe(24)
        ->and(config('menimpa.upload.max_mb'))->toBe(10)
        ->and(config('menimpa.upload.mimes'))->toBe(['image/jpeg', 'image/png', 'image/webp']);
});

it('hanya mengizinkan akses LAN bila diaktifkan eksplisit', function () {
    expect(config('menimpa.allow_lan'))->toBeFalse();
});

it('mengarahkan layanan vision ke localhost', function () {
    expect(config('services.vision.url'))->toStartWith('http://127.0.0.1:');
});
