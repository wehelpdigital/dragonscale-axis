<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2027-01-02, the user: "for the ds axis users, have a sub account option or type that allows the
 * superadmin to select only the modules that can be accessed because i want some people to only
 * have the access veterinary dentistry and everything else is hidden or not shown and vice versa."
 *
 *   accountType  admin (every module, and the Users page: every account until now) | sub (only
 *                the modules ticked for it; App\Support\ModuleAccess, config/modules.php)
 *   modules      a sub account's modules, a JSON list of config/modules.php keys
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'accountType')) {
                $table->string('accountType', 10)->default('admin');
            }
            if (! Schema::hasColumn('users', 'modules')) {
                $table->text('modules')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users')) {
            return;
        }
        Schema::table('users', function (Blueprint $table) {
            foreach (['accountType', 'modules'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
