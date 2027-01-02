<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The courses of the old Course Report Generator (C:\xampp\htdocs\classmarker\scrapers-config.json,
 * 15 courses), copied here so nothing reads that folder. IDs and sheet IDs are not secrets; the
 * ClassMarker key and the Google service account are typed in Settings, never copied.
 *
 * sortOrder follows the old page's list, which was in name order. A course already here with the
 * same test and link is left as it is.
 */
return new class extends Migration
{
    private const COURSES = [
        // name => [testId, linkId, spreadsheetId, columnA (provider number), columnB (program number)]
        'Canine' => [522025, 189947, '1ABnVpX-3EB74kxlD9l1FyaE_y5VRJAoKgOQevg0QATQ', '27209', '743363'],
        'Feline' => [478816, 162422, '1yKvE9mJ0-W5Txir5nuEgqO0iqnTIvuJr6NTLCviegWU', '27209', '1011440'],
        'Rad' => [2081407, 1338540, '1bqeUOsPk4BW6XdvpOgnUm6TBUa7ncb_7PckIGMPIq4E', '27209', '995084'],
        'Anesthesia' => [1023911, 611768, '1-BWz720gtMoaqMjt1NSPla0qy_zOIQQIl6zHqC1406M', '27209', '742547'],
        'Tech' => [522392, 189946, '1QjcYWTvJdbeG__uh2dd5m9NsDc2-EZ-sNVyd8spqxZk', '27209', '1010538'],
        'Gingivostomatitis' => [2186458, 1430067, '1sIH9ClkloHXlABuP5tM5JRzPJAOf8On2ZVL5t0wb13s', '27209', '1164942'],
        'Gastrointestinal' => [1215055, 761240, '1wSst3vzala9y8scIrvZV5PQQXHsgueqYB58mgl4ctxQ', '27209', '750155'],
        'Secrets' => [682098, 319161, '1nZbJhBvxEzS6anITk8k8q4SyM73eDPXq8AZNgHVCAV0', '27209', '961132'],
        'Extractions' => [384177, 108146, '1SWflGs3HeHykB4Xy25M4hP2RnHk8Jwbt3Oz-Id4ELGg', '27209', '742463'],
        'Earway' => [1220778, 761235, '1cFt2R7qsub7nH-JC4rSc9vKXHJwkXx8ALnBePcfNkxE', '27209', '915236'],
        'Urogenital' => [1220721, 761231, '1IL71oJcQsrkKqOHQ66eBQV4hN07Jo0lvr8bRg0Rbu78', '27209', '750163'],
        'Restoration' => [2025179, 1290033, '1bCb0rd_6AMGswPsin4hs7ukUWZZR2XTWyOC66pouYL8', '27209', '987730'],
        'Concepts' => [1851834, 1143548, '1H0kVqkdIPDF9D6oJEdvJaqpn1n8CT7AeeMLAmlEyERU', '27209', '858963'],
        'Jump Start' => [1939498, 1218372, '1Z5XVmtqjsWQSZ4Ppsr9aDAOIjT6PhabfNyTzFwhTOrs', '27209', '916431'],
        'Pain' => [1866116, 1155536, '189EzMTgi_89W-R85RSluTGSvx6S1ZR44tG0VQEXoLqo', '27209', '895213'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('vd_cm_courses')) {
            return;
        }
        $names = array_keys(self::COURSES);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        $now = now();
        foreach ($names as $i => $name) {
            [$testId, $linkId, $sheet, $provider, $program] = self::COURSES[$name];
            $there = DB::table('vd_cm_courses')->where('testId', $testId)->where('linkId', $linkId)->exists();
            if ($there) {
                continue;
            }
            DB::table('vd_cm_courses')->insert([
                'name' => $name,
                'testId' => $testId,
                'linkId' => $linkId,
                'providerNumber' => $provider,
                'programNumber' => $program,
                'spreadsheetId' => $sheet,
                'sortOrder' => ($i + 1) * 10,
                'isOn' => true,
                'delete_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // the courses may have been changed since; nothing is taken away
    }
};
