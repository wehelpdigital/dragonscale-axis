<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Support\Businesses;
use App\Modules\SeoManager\Models\SeoSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/** What every SEO Manager page shares: the admin's sites, our businesses, JSON answers. */
abstract class SeoController extends Controller
{
    protected function installed(): bool
    {
        return Schema::hasTable('seo_sites') && Schema::hasTable('seo_issues');
    }

    protected function uid(): int
    {
        return (int) Auth::id();
    }

    /** One of the admin's sites, or null. */
    protected function site($id): ?SeoSite
    {
        $id = (int) $id;

        return $id > 0 ? SeoSite::active()->forUser($this->uid())->find($id) : null;
    }

    /** The admin's sites, grouped in the order of our businesses. */
    protected function sites()
    {
        $order = array_flip(Businesses::keys());

        return SeoSite::active()->forUser($this->uid())->get()
            ->sortBy(fn ($s) => [$order[$s->businessKey] ?? 99, mb_strtolower($s->name)])->values();
    }

    protected function businesses(): array
    {
        return array_values(array_map(fn ($b) => ['key' => $b['key'], 'name' => $b['name'], 'website' => $b['website'], 'color' => $b['color'], 'icon' => $b['icon']], Businesses::all()));
    }

    protected function ok(string $message = 'Done', $data = null): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    protected function fail(string $message, int $status = 422, $data = null): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => $data], $status);
    }

    /** After this answer is sent (seo:work does it too, within a minute). */
    protected function later(array $do, ...$args): void
    {
        if (!config('seo.run_after_response', true)) {
            return;
        }
        dispatch(function () use ($do, $args) {
            @set_time_limit(0);
            @ignore_user_abort(true);
            call_user_func_array($do, $args);
        })->afterResponse();
    }

    protected function notInstalled()
    {
        return response()->view('seo::not-installed', [], 503);
    }
}
