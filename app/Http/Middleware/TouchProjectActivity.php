<?php

namespace App\Http\Middleware;

use App\Models\Project;
use App\Services\Projects\Retention;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Untuk route ber-{project}: proyek kedaluwarsa diperlakukan sudah tidak ada (404, walau belum dibersihkan),
 * dan setiap permintaan memperpanjang masa simpan (last_activity_at/expires_at) SEBELUM controller berjalan,
 * sehingga halaman/respons sudah memuat waktu kedaluwarsa yang baru.
 */
class TouchProjectActivity
{
    public function __construct(private readonly Retention $retention) {}

    public function handle(Request $request, Closure $next): Response
    {
        $project = $request->route('project');
        if (! $project instanceof Project) {
            return $next($request);
        }

        abort_if($this->retention->isExpired($project), 404);

        $this->retention->touch($project);

        return $next($request);
    }
}
