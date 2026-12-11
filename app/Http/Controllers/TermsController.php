<?php

namespace App\Http\Controllers;

use App\Services\Terms\TermsAcceptance;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TermsController extends Controller
{
    public function show(Request $request, TermsAcceptance $terms): Response
    {
        $acceptedVersion = $terms->acceptedVersion();

        return Inertia::render('Terms', [
            'terms' => __('terms', ['hours' => (string) config('menimpa.retention_hours')]),
            'currentVersion' => $terms->currentVersion(),
            'accepted' => $terms->isAccepted(),
            'acceptedAt' => $terms->isAccepted() ? $terms->acceptedAt()?->toIso8601String() : null,
            'needsReaccept' => $acceptedVersion !== null && ! $terms->isAccepted(),
            'redirectTo' => $this->safeIntended($request),
        ]);
    }

    /**
     * Hanya path relatif di aplikasi ini (bukan `//host` atau URL penuh) agar tidak jadi open redirect.
     */
    private function safeIntended(Request $request): string
    {
        $intended = $request->session()->get('url.intended');
        if (is_string($intended)) {
            $path = parse_url($intended, PHP_URL_PATH);
            $query = parse_url($intended, PHP_URL_QUERY);
            if (is_string($path) && str_starts_with($path, '/') && ! str_starts_with($path, '//')
                && ! str_contains($path, '\\') && $path !== '/ketentuan') {
                return $path.(is_string($query) ? '?'.$query : '');
            }
        }

        return '/';
    }
}
