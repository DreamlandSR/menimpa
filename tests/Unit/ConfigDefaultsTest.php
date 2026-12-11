<?php

it('menonaktifkan 9router secara default dan mengarah ke localhost', function () {
    expect(config('services.ninerouter.enabled'))->toBeFalse()
        ->and(config('services.ninerouter.base_url'))->toBe('http://127.0.0.1:20128/v1')
        ->and(config('services.ninerouter.daily_call_limit'))->toBe(50);
});

it('tidak lagi memiliki konfigurasi OpenRouter', function () {
    expect(config('services.openrouter'))->toBeNull();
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
