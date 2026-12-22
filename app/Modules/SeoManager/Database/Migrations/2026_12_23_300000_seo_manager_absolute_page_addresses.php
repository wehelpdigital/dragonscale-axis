<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The addresses of the pages DS AXIS wrote on anee.io were kept without https:// (2026-12-22: the
 * server's ANISYSTEM_URL was "anee.io", config/anisystem.php now puts https:// in front), so
 * "The page the desktop app wrote anee.io/blog/rice-pest" opened inside DS AXIS, a 404, and the plan
 * could not look at the page. They get https:// in front; a thing marked done is looked at again now.
 * Only an address that begins with a host name: a path (/blog/x) or a full address is left as it is.
 */
return new class extends Migration
{
    private const COLUMNS = [['seo_page_changes', 'url'], ['seo_contents', 'target'], ['seo_plan_items', 'resultUrl']];

    public function up(): void
    {
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');
        foreach (self::COLUMNS as [$table, $col]) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, $col)) {
                continue;
            }
            DB::table($table)->whereNotNull($col)->where($col, '!=', '')->where($col, 'not like', 'http://%')->where($col, 'not like', 'https://%')
                ->where($col, 'not like', '/%')->orderBy('id')->select(['id', $col])->chunkById(500, function ($rows) use ($table, $col, $now) {
                    foreach ($rows as $row) {
                        $url = self::absolute((string) $row->{$col});
                        if ($url === null) {
                            continue;
                        }
                        $set = [$col => $url];
                        if ($table === 'seo_plan_items' && Schema::hasColumn($table, 'nextCheckAt')) {
                            DB::table($table)->where('id', $row->id)->where('status', 'done')->update(['nextCheckAt' => $now]);
                        }
                        DB::table($table)->where('id', $row->id)->update($set);
                    }
                });
        }
    }

    public function down(): void
    {
        // (the addresses without https:// opened nowhere: nothing to put back)
    }

    /** "anee.io/blog/x" → "https://anee.io/blog/x"; null when it does not begin with a host name. */
    private static function absolute(string $url): ?string
    {
        $url = trim($url);

        return preg_match('~^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\.[a-z]{2,}(?::\d+)?(?:[/?#]|$)~i', $url) ? mb_substr('https://' . $url, 0, 500) : null;
    }
};
