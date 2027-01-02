<?php

namespace App\Modules\VetDentistry;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Veterinary Dentistry (2027-01-02): one business's own module, with its sub-modules
 * (Email support, ClassMarker, Event creator, WordPress sites, and its Studio company for
 * the Facebook group poster). Pages are /vd-* (one part each), views 'vd::', migrations in
 * Database/Migrations, commands in Console/Commands.
 *
 * Every file in Routes/Web is loaded under the web middleware and every file in Routes/Api
 * under /api with the api middleware, so a sub-module adds its routes by adding a file.
 * Commands: every class in Console/Commands.
 *
 * Unlike most of DS AXIS, this module's data is shared by everyone who may open it (a team
 * answers the same tickets): rows keep who made or changed them (usersId / createdBy), and
 * who may see the module at all is App\Support\ModuleAccess (users.accountType / modules).
 *
 * Listed before App\Providers\RouteServiceProvider in config/app.php: routes/web.php ends
 * with a Route::get('{any}') catch-all, and whichever provider registers first wins the URL.
 */
class VetDentistryServiceProvider extends ServiceProvider
{
    public function register()
    {
        // config/vetdentistry.php is read with the app's other config files
    }

    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__ . '/Database/Migrations');
        $this->loadViewsFrom(__DIR__ . '/Resources/Views', 'vd');

        Route::middleware('web')->group(function () {
            foreach (self::files(__DIR__ . '/Routes/Web') as $file) {
                $this->loadRoutesFrom($file);
            }
        });
        Route::prefix('api')->middleware('api')->group(function () {
            foreach (self::files(__DIR__ . '/Routes/Api') as $file) {
                $this->loadRoutesFrom($file);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands(self::moduleCommands());
        }
    }

    /** The PHP files of a folder, in name order. */
    public static function files(string $dir): array
    {
        $files = glob($dir . '/*.php') ?: [];
        sort($files, SORT_NATURAL);

        return $files;
    }

    /** @return array<int, class-string> every command class of Console/Commands that loads */
    public static function moduleCommands(): array
    {
        $out = [];
        foreach (self::files(__DIR__ . '/Console/Commands') as $file) {
            $class = __NAMESPACE__ . '\\Console\\Commands\\' . basename($file, '.php');
            if (class_exists($class)) {
                $out[] = $class;
            }
        }

        return $out;
    }
}
