<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(fn () => acceptTerms());

it('merender halaman beranda lewat Inertia', function () {
    $this->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Home')
            ->where('appVersion', config('menimpa.version'))
            ->where('app.name', config('app.name'))
        );
});

it('memakai bahasa Indonesia pada dokumen HTML', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('<html lang="id">', escape: false);
});

it('tidak membagikan rahasia ke props Inertia', function () {
    config([
        'services.ninerouter.api_key' => 'sk-9router-rahasia-uji',
        'services.vision.token' => 'token-vision-rahasia-uji',
    ]);

    $this->get('/')
        ->assertOk()
        ->assertDontSee('sk-9router-rahasia-uji', escape: false)
        ->assertDontSee('token-vision-rahasia-uji', escape: false);
});

it('menyediakan endpoint kesehatan /up', function () {
    $this->get('/up')->assertOk();
});
