<?php

namespace App\Modules\SeoManager;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the SEO Manager module into the mother app: its pages (/seo-*), the SEO Helper
 * extension's API (/api/seo-ext/v1/*), views ('seo::'), migrations and commands.
 *
 * Listed before App\Providers\RouteServiceProvider in config/app.php: routes/web.php ends
 * with a Route::get('{any}') catch-all, and whichever provider registers first wins the URL.
 */
class SeoManagerServiceProvider extends ServiceProvider
{
    /** @var array<int, class-string> */
    protected $moduleCommands = [
        \App\Modules\SeoManager\Console\Commands\SeoWorkCommand::class,
        \App\Modules\SeoManager\Console\Commands\SeoDailyCommand::class,
        \App\Modules\SeoManager\Console\Commands\SeoAnalyzeCommand::class,
        \App\Modules\SeoManager\Console\Commands\SeoBehaviorPruneCommand::class,
        \App\Modules\SeoManager\Console\Commands\SeoGrowCommand::class,
    ];

    public function register()
    {
        // config/seo.php is read with the app's other config files
    }

    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__ . '/Database/Migrations');
        $this->loadViewsFrom(__DIR__ . '/Resources/Views', 'seo');

        Route::middleware('web')->group(function () {
            $this->loadRoutesFrom(__DIR__ . '/Routes/web.php');
            $this->loadRoutesFrom(__DIR__ . '/Routes/behavior.php');
            $this->loadRoutesFrom(__DIR__ . '/Routes/growth.php');
        });
        Route::prefix('api')->middleware('api')->group(function () {
            $this->loadRoutesFrom(__DIR__ . '/Routes/api.php');
        });
        // the visitor behaviour collector's CORS: first in the global middleware, so it runs after the app's
        // own HandleCors (which allows every origin on api/*) and answers only the website of the key
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->prependMiddleware(\App\Modules\SeoManager\Http\Middleware\BehaviorCors::class);

        if ($this->app->runningInConsole()) {
            // only commands whose class is present: a missing one must not break every artisan call
            $this->commands(array_filter($this->moduleCommands, 'class_exists'));
        }
    }
}
