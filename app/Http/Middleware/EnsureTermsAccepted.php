<?php

namespace App\Http\Middleware;

use App\Services\Terms\TermsAcceptance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Halaman & API hanya bisa dipakai setelah ketentuan versi terbaru disetujui (PRD US-01).
 *
 * Halaman → dialihkan ke /ketentuan (URL tujuan diingat). API → 403 `terms_not_accepted`.
 * Pengecualian: route bernama di EXCEPT (halaman ketentuan & endpoint persetujuan); `/up` berada di luar grup web.
 */
class EnsureTermsAccepted
{
    /** @var list<string> */
    public const EXCEPT = ['terms.show', 'api.terms.accept', 'api.fonts.file'];

    public function __construct(private readonly TermsAcceptance $terms) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs(...self::EXCEPT) || $this->terms->isAccepted()) {
            return $next($request);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json([
                'error' => [
                    'code' => 'terms_not_accepted',
                    'message' => 'Setujui ketentuan penggunaan terlebih dahulu.',
                ],
            ], 403);
        }

        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->getRequestUri());
        }

        return redirect()->route('terms.show');
    }
}
