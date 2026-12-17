<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Services\KeywordImport;
use App\Support\RgDb;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class KeywordImportTest extends SeoTestCase
{
    public function test_an_ubersuggest_export_is_read_by_its_headers_and_a_second_import_updates(): void
    {
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        $csv = "\xEF\xBB\xBFKeywords,Volume,CPC,Paid Difficulty,SEO Difficulty,Search Volume Trends\n"
            . "resort in batangas,\"12,100\",0.45,30,41,\"[1,2]\"\n"
            . "  La Union  Surf ,880,0.1,10,23,\"[]\"\n"
            . ",5,0,0,0,\n";

        $res = $this->actingAs($admin)->post('/seo-keywords-import', [
            'siteId' => $site->id,
            'file' => UploadedFile::fake()->createWithContent('ubersuggest.csv', $csv),
        ], ['Accept' => 'application/json'])->assertOk()->json('data');

        $this->assertSame(['added' => 2, 'updated' => 0, 'skipped' => 1], $res);
        $k = SeoKeyword::where('keyword', 'resort in batangas')->first();
        $this->assertSame(12100, (int) $k->volume);
        $this->assertSame(41, (int) $k->difficulty);
        $this->assertSame('csv', $k->source);
        $this->assertTrue(SeoKeyword::where('keyword', 'la union surf')->exists());

        // a paste without a header: keyword, volume
        $res = $this->actingAs($admin)->postJson('/seo-keywords-import', ['siteId' => $site->id, 'text' => "resort in batangas,13000\nbeach in zambales"])
            ->assertOk()->json('data');
        $this->assertSame(['added' => 1, 'updated' => 1, 'skipped' => 0], $res);
        $this->assertSame(13000, (int) $k->fresh()->volume);
        $this->assertSame(3, SeoKeyword::active()->where('siteId', $site->id)->count());
    }

    public function test_keyword_planner_utf16_tab_exports_are_read(): void
    {
        $site = $this->site('anee', 'https://anee.io');
        $text = "Keyword\tCurrency\tAvg. monthly searches\tCompetition\nabono sa palay\tPHP\t1900\tLow\n";
        $utf16 = "\xFF\xFE" . mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');

        $r = KeywordImport::csv($site, $utf16);

        $this->assertSame(1, $r['added']);
        $this->assertSame(1900, (int) SeoKeyword::where('keyword', 'abono sa palay')->value('volume'));
    }

    public function test_touristguide_keywords_import_with_their_landing_page_and_anee_keywords_with_their_numbers(): void
    {
        $admin = $this->admin();
        $tg = $this->site('touristguideph', 'https://touristguide.ph');
        $anee = $this->site('anee', 'https://anee.io');

        $kw1 = RgDb::table('rg_keywords')->insertGetId(['phrase' => 'Resorts in Batangas', 'search_volume_monthly' => 9900, 'keyword_difficulty' => 38]);
        $kw2 = RgDb::table('rg_keywords')->insertGetId(['phrase' => 'hotels in baguio', 'search_volume_monthly' => 4400, 'keyword_difficulty' => 52]);
        RgDb::table('rg_seo_pages')->insert([
            ['slug' => 'batangas-resorts-old', 'keyword_id' => $kw1, 'is_primary' => 0],
            ['slug' => 'batangas-resorts', 'keyword_id' => $kw1, 'is_primary' => 1],
        ]);
        DB::table('as_seo_keywords')->insert([
            ['keyword' => 'abono sa palay', 'volume' => 1900, 'seoDifficulty' => 12, 'cpc' => 0.30, 'deleteStatus' => 1],
            ['keyword' => 'gone keyword', 'volume' => 10, 'seoDifficulty' => 1, 'cpc' => 0, 'deleteStatus' => 0],
        ]);

        // each site offers only its own business's list
        $this->assertSame(['touristguideph'], array_keys(KeywordImport::sources($tg)));
        $this->assertSame(['anee'], array_keys(KeywordImport::sources($anee)));
        $this->actingAs($admin)->postJson('/seo-keywords-import-source', ['siteId' => $tg->id, 'source' => 'anee'])->assertStatus(422);

        $this->actingAs($admin)->postJson('/seo-keywords-import-source', ['siteId' => $tg->id, 'source' => 'touristguideph'])
            ->assertOk()->assertJsonPath('data.added', 2);
        $b = SeoKeyword::where('siteId', $tg->id)->where('keyword', 'resorts in batangas')->first();
        $this->assertSame('https://touristguide.ph/batangas-resorts', $b->targetUrl);   // the primary page wins
        $this->assertSame(9900, (int) $b->volume);
        $this->assertNull(SeoKeyword::where('keyword', 'hotels in baguio')->value('targetUrl'));

        $this->actingAs($admin)->postJson('/seo-keywords-import-source', ['siteId' => $anee->id, 'source' => 'anee'])
            ->assertOk()->assertJsonPath('data.added', 1);
        $this->assertSame(12, (int) SeoKeyword::where('siteId', $anee->id)->value('difficulty'));
        $this->assertFalse(SeoKeyword::where('keyword', 'gone keyword')->exists());
    }
}
