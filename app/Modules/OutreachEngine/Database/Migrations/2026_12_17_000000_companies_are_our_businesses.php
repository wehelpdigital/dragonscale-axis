<?php

use App\Modules\OutreachEngine\Support\Businesses;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder companies are our own businesses (config/outreach.php 'businesses':
 * John Tugare, anee.io, TouristGuide.ph, Meetly, ...), picked from that list instead of
 * typed in. outreach_companies.businessKey says which one; its name, website and colour
 * follow the list.
 *
 * Rows typed in by hand before this (2026-12-16) are matched to a business by their name
 * or website. A row that matches none, or a second row for the same business, keeps a
 * NULL key: Settings > Companies asks which business it is the next time it is edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('outreach_companies')) {
            return;
        }

        if (!Schema::hasColumn('outreach_companies', 'businessKey')) {
            Schema::table('outreach_companies', function (Blueprint $table) {
                $table->string('businessKey', 30)->nullable()->after('usersId');
                $table->index(['usersId', 'businessKey'], 'outreach_companies_user_business_idx');
            });
        }

        try {
            $taken = [];
            $rows = DB::table('outreach_companies')->whereNull('businessKey')->where('delete_status', 'active')
                ->orderBy('id')->get(['id', 'usersId', 'name', 'website']);

            foreach ($rows as $row) {
                $key = Businesses::guess($row->name, $row->website);
                $slot = $row->usersId . ':' . $key;

                if ($key === null || isset($taken[$slot])) {
                    continue;
                }

                $taken[$slot] = true;
                DB::table('outreach_companies')->where('id', $row->id)->update(['businessKey' => $key]);
            }

            Log::info('[OutreachEngine] Companies matched to our businesses: ' . count($taken) . ' of ' . count($rows));
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Matching companies to our businesses failed: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_companies') && Schema::hasColumn('outreach_companies', 'businessKey')) {
            Schema::table('outreach_companies', function (Blueprint $table) {
                $table->dropIndex('outreach_companies_user_business_idx');
                $table->dropColumn('businessKey');
            });
        }
    }
};
