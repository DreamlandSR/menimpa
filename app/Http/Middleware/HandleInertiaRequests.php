<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Props yang dibagikan ke semua halaman.
     *
     * Jangan pernah menaruh rahasia (mis. OPENROUTER_API_KEY, VISION_TOKEN) di sini.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'app' => [
                'name' => config('app.name'),
                'version' => config('menimpa.version'),
            ],
        ];
    }
}
