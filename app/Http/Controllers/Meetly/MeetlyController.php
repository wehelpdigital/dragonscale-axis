<?php

namespace App\Http\Controllers\Meetly;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Schema;

/**
 * What the Meetly pages share (Meetly > Dashboard, Clients, Payments,
 * Settings, Support): the "not installed yet" guard and JSON answers in the
 * admin's {success, message, data} shape. Every page is behind 'auth'.
 *
 * The URLs start with /saas-meetly, not /meetly: the Meet module's sidebar
 * entry lights up on every path matching "meet*".
 */
abstract class MeetlyController extends Controller
{
    /** Whether this host has run the Meetly migration (its first and its last table exist). */
    protected function installed(): bool
    {
        try {
            return Schema::hasTable('meetly_clients') && Schema::hasTable('meetly_api_requests');
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function notInstalled(string $page)
    {
        return response()->view('meetly.not-installed', ['page' => $page]);
    }

    protected function json($data = null, string $message = '', int $status = 200)
    {
        return response()->json(['success' => $status < 400, 'message' => $message, 'data' => $data], $status);
    }

    protected function fail(string $message, int $status = 422, $data = null)
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => $data], $status);
    }

    /** An id from ?id= (or the form), as a positive integer, or 0. */
    protected function id($value): int
    {
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
    }

    protected static function peso($amount): string
    {
        return '₱'.number_format((float) $amount, 2);
    }

    protected static function bytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = min(count($units) - 1, (int) floor(log($bytes, 1024)));

        return round($bytes / (1024 ** $i), $i > 1 ? 1 : 0).' '.$units[$i];
    }
}
