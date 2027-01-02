<?php

namespace App\Modules\Crm;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * CRM (2027-01-02): the people we can email again, tagged by our companies (config/outreach.php
 * businesses). Everyone a Lead Finder flow emailed whose address is live (they replied or
 * opened, or the email did not bounce) comes in by itself (Services/CrmCollector, crm:collect
 * every 5 minutes), tagged with the company the email was for and as a Lead; people can be
 * added by hand or from a CSV. Contacts have custom fields, tags, notes and a timeline; they
 * are emailed one by one through the Mailbox (MailboxInbox::compose, module "crm") or put into
 * the CRM's Email flows (one audience per company, crm_{businessKey}, Services/CrmFlows).
 *
 * Pages are /crm-* (one part each), views 'crm::', migrations in Database/Migrations, commands
 * in Console/Commands. The data is shared by everyone who may open the module (the team sells
 * to the same people): rows keep who made them (createdBy / usersId).
 *
 * Listed before App\Providers\RouteServiceProvider in config/app.php: routes/web.php ends
 * with a Route::get('{any}') catch-all, and whichever provider registers first wins the URL.
 */
class CrmServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->loadMigrationsFrom(__DIR__ . '/Database/Migrations');
        $this->loadViewsFrom(__DIR__ . '/Resources/Views', 'crm');

        Route::middleware('web')->group(function () {
            foreach (self::files(__DIR__ . '/Routes/Web') as $file) {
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
