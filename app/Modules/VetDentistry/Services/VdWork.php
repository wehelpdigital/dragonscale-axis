<?php

namespace App\Modules\VetDentistry\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * The module's minute (vd:run, every minute): each sub-module that has work to do by itself
 * has a worker class with a static minute(Carbon $now): string (what it did, one line).
 * A worker that is missing is skipped, and one that fails never stops the others.
 */
final class VdWork
{
    /** The sub-modules' workers, in the order they run. */
    public const WORKERS = [
        'support' => \App\Modules\VetDentistry\Services\Support\SupportWorker::class,
        'classmarker' => \App\Modules\VetDentistry\Services\Classmarker\ClassmarkerWorker::class,
        'events' => \App\Modules\VetDentistry\Services\Events\EventWorker::class,
        'wordpress' => \App\Modules\VetDentistry\Services\WordPress\WpWorker::class,
    ];

    /** @return array<string, string> what each worker said */
    public static function run(?Carbon $now = null, ?array $only = null): array
    {
        $now = $now ?: Carbon::now('Asia/Manila');
        $out = [];
        foreach (self::WORKERS as $key => $class) {
            if (($only !== null && ! in_array($key, $only, true)) || ! class_exists($class) || ! method_exists($class, 'minute')) {
                continue;
            }
            try {
                $out[$key] = (string) $class::minute($now->copy());
            } catch (\Throwable $e) {
                $out[$key] = 'failed: ' . $e->getMessage();
                Log::warning('Veterinary Dentistry: the ' . $key . ' worker failed', ['error' => $e->getMessage()]);
            }
        }

        return $out;
    }
}
