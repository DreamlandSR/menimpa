<?php

namespace App\Http\Controllers\Api;

use App\Enums\RunType;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProjectRequest;
use App\Models\Project;
use App\Rules\ImageMagicBytes;
use App\Runs\RunLauncher;
use App\Services\Projects\CreateProject;
use App\Services\Settings\Preferences;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class ProjectController extends Controller
{
    /**
     * Unggah gambar → normalisasi di vision → proyek baru. Sinkron (target < 2 dtk untuk 1080p).
     */
    public function store(StoreProjectRequest $request, VisionClient $vision, CreateProject $create, Preferences $preferences, RunLauncher $runs): JsonResponse
    {
        $start = hrtime(true);
        $upload = (array) config('menimpa.upload');
        $file = $request->uploadedImage();
        $contents = (string) file_get_contents($file->getRealPath());
        $timings = ['validate_ms' => self::ms($start)];

        try {
            $t = hrtime(true);
            $image = $vision->normalize(
                $contents,
                (int) $upload['max_side_px'],
                (int) $upload['max_megapixels'] * 1_000_000,
            );
            $timings['normalize_ms'] = self::ms($t);
        } catch (VisionException $e) {
            if (! $e->isRejection()) {
                // Hanya alasan teknis singkat; tidak ada isi gambar atau token di log.
                Log::warning('Vision tidak tersedia saat unggah', ['reason' => $e->getMessage()]);
            }

            // Unggah hanya membedakan "gambar ditolak" dan "vision tidak bisa dipakai" (pesan di upload.php).
            return $e->isRejection()
                ? self::error($e->errorCode, 422, $upload)
                : self::error(VisionException::UNAVAILABLE, 503, $upload);
        }

        $t = hrtime(true);
        $project = $create($image, [
            'source_bytes' => strlen($contents),
            'source_type' => ImageMagicBytes::detect(substr($contents, 0, 16)),
        ]);
        $timings['store_ms'] = self::ms($t);

        // Deteksi teks otomatis (US-03; bisa dimatikan di Pengaturan): editor tinggal mem-polling run ini.
        $detectRun = $preferences->autoDetect() ? $runs->launch($project, RunType::Detect) : null;
        $timings['total_ms'] = self::ms($start);

        return response()
            ->json([
                'project' => [
                    'id' => $project->id,
                    'width' => $project->width,
                    'height' => $project->height,
                    'expires_at' => $project->expires_at?->toIso8601String(),
                    'editor_url' => route('projects.editor', $project, false),
                ],
                'detect_run_id' => $detectRun?->id,
                'timings' => $timings,
            ], 201)
            ->header('Server-Timing', collect($timings)->map(fn ($v, $k) => str_replace('_ms', '', $k).";dur={$v}")->implode(', '));
    }

    /** Hapus proyek beserta semua berkas & barisnya (region, revisi, run ikut terhapus lewat cascade). */
    public function destroy(Project $project, ProjectStorage $storage): Response
    {
        $storage->deleteProjectFiles($project);
        $project->delete();

        return response()->noContent();
    }

    /**
     * @param  array<string, mixed>  $upload
     */
    private static function error(string $code, int $status, array $upload): JsonResponse
    {
        $message = __("upload.errors.{$code}", [
            'mb' => $upload['max_mb'],
            'side' => $upload['max_side_px'],
            'mp' => $upload['max_megapixels'],
        ]);

        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    private static function ms(int|float $since): int
    {
        return (int) round((hrtime(true) - $since) / 1e6);
    }
}
