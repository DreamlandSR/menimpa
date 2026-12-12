<?php

namespace Tests\Support;

use App\Models\ProcessingRun;
use App\Runs\RunContext;
use App\Runs\RunHandler;
use Closure;

/**
 * Handler run untuk test: perilakunya diatur lewat ScriptedRunHandler::$script.
 * Default: dua tahap (prepare, work) dengan progres, mengembalikan params sebagai hasil.
 */
final class ScriptedRunHandler implements RunHandler
{
    /** @var (Closure(ProcessingRun, RunContext): array<string, mixed>)|null */
    public static ?Closure $script = null;

    public static int $calls = 0;

    public static function rules(): array
    {
        return ['size' => ['sometimes', 'integer', 'min:1', 'max:100']];
    }

    public function handle(ProcessingRun $run, RunContext $context): array
    {
        self::$calls++;
        if (self::$script !== null) {
            return (self::$script)($run, $context);
        }

        $context->stage('prepare', fn () => $context->progress(30));
        $context->stage('work', fn () => $context->progress(80));

        return ['echo' => $run->params];
    }

    public static function reset(): void
    {
        self::$script = null;
        self::$calls = 0;
    }
}
