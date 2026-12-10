<?php

it('melewati pembuatan database untuk driver selain MySQL/MariaDB', function () {
    config(['database.default' => 'sqlite']);

    $this->artisan('menimpa:ensure-database')
        ->expectsOutputToContain('tidak perlu membuat database')
        ->assertSuccessful();
});

it('menolak nama database yang tidak aman sebelum menghubungi server', function (string $name) {
    config([
        'database.default' => 'mysql',
        'database.connections.mysql.database' => $name,
        // Port tertutup: bila validasi gagal mencegah koneksi, test akan error koneksi, bukan pesan validasi.
        'database.connections.mysql.port' => 1,
    ]);

    $this->artisan('menimpa:ensure-database')
        ->expectsOutputToContain('DB_DATABASE harus berisi huruf')
        ->assertFailed();
})->with([
    'backtick' => ['menimpa`; DROP DATABASE x; --'],
    'spasi' => ['menimpa db'],
    'kosong' => [''],
    'tanda hubung' => ['menimpa-db'],
]);

it('melaporkan kegagalan koneksi tanpa melempar exception', function () {
    config([
        'database.default' => 'mysql',
        'database.connections.mysql.database' => 'menimpa_uji',
        'database.connections.mysql.host' => '127.0.0.1',
        'database.connections.mysql.port' => 1,
    ]);

    $this->artisan('menimpa:ensure-database')
        ->expectsOutputToContain('Tidak bisa membuat database [menimpa_uji]')
        ->assertFailed();
});
