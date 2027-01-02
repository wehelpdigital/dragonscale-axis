<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioAiJob;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProject;
use App\Models\StudioSetting;
use App\Models\User;
use App\Services\Studio\StudioAi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * The Studio's pages and controllers: uploads in chunks, projects and
 * autosave, file access, the scheduler's checks, signing in with the
 * platforms, the free music library and the AI jobs.
 */
class StudioModuleTest extends StudioTestCase
{
    private function as(): self
    {
        return $this->actingAs($this->admin());
    }

    // ------------------------------------------------------------------
    // Pages
    // ------------------------------------------------------------------

    public function test_every_studio_page_opens(): void
    {
        $media = $this->media('video');
        $project = StudioProject::create(['usersId' => $this->admin()->id, 'name' => 'Rice trivia', 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'delete_status' => 'active']);

        $this->as()->get(route('studio.index'))->assertOk()->assertSee('Record')->assertSee('Rice trivia')->assertSee('anee.io');
        $this->as()->get(route('studio-record.index'))->assertOk()->assertSee('STUDIO_RECORD', false);
        $this->as()->get(route('studio-editor.index', ['id' => $project->id]))->assertOk()->assertSee('STUDIO_EDITOR', false)->assertSee('studio-app/js/studio-editor-ui.js', false);
        $this->as()->get(route('studio-scheduler.index', ['media' => $media->id]))->assertOk()->assertSee('STUDIO_SCHED', false);
        $this->as()->get(route('studio-settings.index'))->assertOk()->assertSee('Platform apps')->assertSee(route('studio-oauth.callback'))->assertSee('Dragon Scale Games');
    }

    /**
     * Production dates every deployed file 1 Jan 1980 and lets browsers keep
     * scripts for 4 hours, so a date in the link never changed and an old
     * editor kept running after a fix. The link carries the content's
     * fingerprint: a changed file is a new address.
     */
    public function test_studio_scripts_are_linked_by_a_fingerprint_of_their_content(): void
    {
        $project = StudioProject::create(['usersId' => $this->admin()->id, 'name' => 'Rice trivia', 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'delete_status' => 'active']);
        $page = $this->as()->get(route('studio-editor.index', ['id' => $project->id]))->assertOk();
        foreach (['js/studio-core.js', 'js/studio-editor.js', 'js/studio-render.js', 'css/studio.css'] as $file) {
            $hash = substr(hash_file('xxh3', public_path('studio-app/' . $file)), 0, 12);
            $page->assertSee('studio-app/' . $file . '?v=' . $hash, false);
        }
        $this->assertNotSame(
            \App\Services\Studio\StudioStorage::versioned('studio-app/js/studio-core.js'),
            \App\Services\Studio\StudioStorage::versioned('studio-app/js/studio-editor.js')
        );
        $this->assertStringEndsWith('/studio-app/js/missing.js', \App\Services\Studio\StudioStorage::versioned('studio-app/js/missing.js'));
    }

    /**
     * A folder in public/ named like a route's first segment is answered by
     * the web server itself (/studio became a 301 to /studio/ and a 403 in
     * production on 2026-11-29), so Laravel never sees the request.
     */
    public function test_no_studio_route_is_shadowed_by_a_public_folder(): void
    {
        $segments = collect(app('router')->getRoutes()->getRoutes())
            ->map(fn ($r) => explode('/', ltrim($r->uri(), '/'))[0])
            ->filter(fn ($s) => str_starts_with($s, 'studio'))->unique();
        $this->assertContains('studio', $segments->all());
        foreach ($segments as $segment) {
            $this->assertDirectoryDoesNotExist(public_path($segment), 'public/' . $segment . ' would hide the /' . $segment . ' route.');
        }
        $this->assertFileExists(public_path('studio-app/js/studio-editor.js'));
        $this->assertFileExists(public_path('studio-app/vendor/mediabunny.min.js'));
    }

    /**
     * The hub is /studio-create. /studio and /studio/ hand off with a 302 (never
     * a 301 browsers remember), because browsers that saw the first deploy
     * remember /studio -> /studio/; /studio/ must not send them back to /studio.
     */
    public function test_studio_and_studio_slash_hand_off_to_the_hub_without_a_lasting_redirect(): void
    {
        $this->assertSame(url('/studio-create'), route('studio.index'));
        foreach (['/studio', '/studio/'] as $uri) {
            $res = $this->as()->get($uri);
            $res->assertStatus(302);
            $this->assertSame('/studio-create', parse_url((string) $res->headers->get('Location'), PHP_URL_PATH));
        }
        $this->as()->get('/studio-create')->assertOk()->assertSee('Projects');
    }

    public function test_the_migrations_seed_the_companies_and_their_themes(): void
    {
        // three companies at first; Friday Tech Tambayan came 2026-12-09, TouristGuide.ph and Veterinary Dentistry 2027-01-02
        $this->assertSame(['aneeio', 'johntugare', 'dragonscalegames', 'fridaytechtambayan', 'touristguideph', 'vetdentistry'], \App\Models\StudioBrand::ordered()->pluck('brandKey')->all());
        $this->assertSame(['anee', 'dragonscale', 'salpakan', 'johntugare', 'fridaytech', 'touristguide', 'vetdentistry'], \App\Models\StudioTheme::ordered()->pluck('themeKey')->all());
        $tg = $this->brand('touristguideph');
        $this->assertSame(['TouristGuide.ph', 'https://touristguide.ph', 'touristguide', ['facebook', 'instagram', 'youtube', 'tiktok', 'pinterest', 'linkedin']],
            [$tg->name, $tg->website, $tg->theme->themeKey, $tg->platforms]);
        $this->assertSame(['fbgroup', 'facebook'], $this->brand('vetdentistry')->platforms);
        foreach (['tg-mark.png', 'tg-logo.png', 'tg-logo-white.png'] as $f) {
            $this->assertFileExists(public_path('studio-app/brands/' . $f));
        }
        // run again: nothing added twice
        (require base_path('database/migrations/2027_01_02_500000_studio_touristguide_and_vetdentistry.php'))->up();
        $this->assertSame(6, \App\Models\StudioBrand::count());
        $this->assertSame(1, \App\Models\StudioPostPillar::where('pillarKey', 'trivia')->count());
        $this->assertNotNull($this->brand('dragonscalegames')->theme);
    }

    public function test_someone_elses_project_does_not_open(): void
    {
        $other = $this->admin('other@example.test');
        $project = StudioProject::create(['usersId' => $other->id, 'name' => 'Theirs', 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'delete_status' => 'active']);

        $this->as()->get(route('studio-editor.index', ['id' => $project->id]))->assertRedirect(route('studio.index'));
        $this->as()->postJson(route('studio-editor.save'), ['id' => $project->id])->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // Uploads
    // ------------------------------------------------------------------

    private function chunk(string $key, int $index, string $bytes)
    {
        return $this->as()->call('POST', route('studio-upload.chunk') . '?key=' . $key . '&index=' . $index, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $bytes);
    }

    public function test_a_file_arrives_in_chunks_and_a_repeated_chunk_is_not_stored_twice(): void
    {
        config(['studio.upload.chunk_bytes' => 10]);
        $bytes = str_repeat('a', 10) . str_repeat('b', 10) . 'ccccc';

        $start = $this->as()->postJson(route('studio-upload.start'), ['kind' => 'video', 'name' => 'clip.mp4', 'mime' => 'video/mp4', 'size' => strlen($bytes), 'source' => 'upload'])
            ->assertOk()->json('data');
        $key = $start['uploadKey'];
        $this->assertSame(10, $start['chunkSize']);

        $this->chunk($key, 1, str_repeat('b', 10))->assertStatus(422); // out of order
        $this->chunk($key, 0, str_repeat('a', 10))->assertOk();
        $this->chunk($key, 0, str_repeat('a', 10))->assertOk()->assertJsonPath('data.received', 10); // a retry
        $this->chunk($key, 1, str_repeat('b', 10))->assertOk();
        $this->chunk($key, 2, 'cccc')->assertStatus(422); // wrong size for the last one
        $this->chunk($key, 2, 'ccccc')->assertOk()->assertJsonPath('data.received', 25);

        $media = $this->as()->postJson(route('studio-upload.finish'), ['key' => $key, 'width' => 1080, 'height' => 1920, 'duration' => 12.5])->assertOk()->json('data');
        $this->assertSame('ready', $media['status']);
        $this->assertSame(12.5, $media['duration']);
        $row = StudioMedia::find($media['id']);
        $this->assertSame($bytes, Storage::disk('public')->get($row->path));
        $this->assertStringStartsWith('studio/' . $this->admin()->id . '/', $row->path);

        $this->as()->get(route('studio-media.file', ['id' => $row->id]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    /** 2026-11-30: Cloudflare R2's multipart ids are ~400 characters; 255 broke the first upload in production. */
    public function test_the_bucket_upload_id_column_takes_long_ids(): void
    {
        $this->assertSame('text', \Illuminate\Support\Facades\Schema::getColumnType('studio_uploads', 's3UploadId'));
        $media = $this->media('video');
        $u = \App\Models\StudioUpload::create(['usersId' => $this->admin()->id, 'mediaId' => $media->id, 'uploadKey' => 'k-long', 'driver' => 's3', 'path' => 'studio/x.mp4',
            's3UploadId' => str_repeat('A', 600), 'parts' => [], 'chunkSize' => 5242880, 'totalBytes' => 10, 'status' => 'open', 'delete_status' => 'active']);
        $this->assertSame(600, strlen($u->fresh()->s3UploadId));
    }

    public function test_an_open_ended_range_from_the_bucket_comes_one_piece_at_a_time(): void
    {
        $range = [\App\Services\Studio\StudioStorage::class, 'range'];
        $mb = 1024 * 1024;
        $size = 50 * $mb;
        // what video players send: capped to one piece
        $this->assertSame([0, 8 * $mb - 1, true], $range('bytes=0-', $size, 8 * $mb));
        $this->assertSame([48 * $mb, $size - 1, true], $range('bytes=' . (48 * $mb) . '-', $size, 8 * $mb));
        // a closed range is answered as asked; the last bytes too
        $this->assertSame([100, 199, true], $range('bytes=100-199', $size, 8 * $mb));
        $this->assertSame([$size - 500, $size - 1, true], $range('bytes=-500', $size, 8 * $mb));
        // no cap (local disk): to the end, as before
        $this->assertSame([0, $size - 1, true], $range('bytes=0-', $size));
        $this->assertSame([0, $size - 1, false], $range('', $size, 8 * $mb));
        $this->assertSame([null, null, false], $range('bytes=' . $size . '-', $size, 8 * $mb));
    }

    public function test_the_anee_theme_has_the_sites_look_and_a_changed_theme_is_left_alone(): void
    {
        $anee = \App\Models\StudioTheme::where('themeKey', 'anee')->first();
        $this->assertSame('glass', $anee->style['card']);
        $this->assertSame(['Instrument Sans', 'Nunito Sans'], [$anee->headingFont, $anee->bodyFont]);
        $this->assertSame('#f5c518', $anee->colors['accent']);
        $this->assertContains('Instrument Sans', config('studio.fonts'));

        // an install from before: the seeded look moves over, once
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $anee->id)->update([
            'colors' => json_encode(['primary' => '#15803d', 'accent' => '#facc15', 'text' => '#ffffff', 'card' => '#ffffff', 'cardText' => '#14281d', 'label' => '#15803d', 'labelText' => '#ffffff', 'stroke' => '#0b3d1f']),
            'headingFont' => 'Poppins', 'bodyFont' => 'Poppins', 'style' => json_encode(['emoji' => '🌱', 'shadow' => true, 'cardOpacity' => 0.96]),
        ]);
        (require base_path('database/migrations/2026_11_30_200000_anee_glass_theme.php'))->up();
        $anee = $anee->fresh();
        $this->assertSame(['glass', '🌱'], [$anee->style['card'], $anee->style['emoji']]);
        $this->assertSame('#1a2812', $anee->colors['stroke']);
        $this->assertSame('Instrument Sans', $anee->headingFont);

        // colours and fonts someone chose stay theirs
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $anee->id)->update([
            'colors' => json_encode(array_merge($anee->colors, ['accent' => '#ff0000'])), 'headingFont' => 'Poppins', 'bodyFont' => 'Inter', 'style' => json_encode(['emoji' => '🌾']),
        ]);
        (require base_path('database/migrations/2026_11_30_200000_anee_glass_theme.php'))->up();
        $anee = $anee->fresh();
        $this->assertSame(['#ff0000', 'Poppins', 'Inter'], [$anee->colors['accent'], $anee->headingFont, $anee->bodyFont]);
    }

    public function test_anee_trivia_cards_show_anees_own_logo_shipped_with_the_app(): void
    {
        $anee = \App\Models\StudioTheme::where('themeKey', 'anee')->first();
        $this->assertSame('studio-app/brands/anee-mark.png', $anee->logoPath);
        $this->assertTrue($anee->style['showLogo']);
        $this->assertFileExists(public_path($anee->logoPath));
        // a plain file of the app, not a storage read
        $this->assertSame(asset('studio-app/brands/anee-mark.png'), $anee->toEditor()['logoUrl']);
        $this->assertStringContainsString('studio-asset', (string) \App\Services\Studio\StudioStorage::assetUrl('studio/1/themes/x.png'));
        $this->assertStringContainsString('studio-asset', (string) \App\Services\Studio\StudioStorage::assetUrl('studio-app/../.env'));

        // production already had the white wordmark: it moves to the mark, once
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $anee->id)->update(['logoPath' => 'studio-app/brands/anee-logo-white.webp']);
        (require base_path('database/migrations/2026_11_30_400000_anee_theme_mark.php'))->up();
        $this->assertSame('studio-app/brands/anee-mark.png', $anee->fresh()->logoPath);

        // a logo uploaded in settings is not replaced
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $anee->id)->update(['logoPath' => 'studio/1/themes/mine.png']);
        (require base_path('database/migrations/2026_11_30_300000_anee_theme_logo.php'))->up();
        (require base_path('database/migrations/2026_11_30_400000_anee_theme_mark.php'))->up();
        $this->assertSame('studio/1/themes/mine.png', $anee->fresh()->logoPath);
    }

    public function test_anee_posts_use_anees_long_logo_and_a_theme_save_keeps_it(): void
    {
        $anee = \App\Models\StudioTheme::where('themeKey', 'anee')->first();
        // white on its dark pages and photos, colour on a light page: plain files of the app
        $this->assertSame(['studio-app/brands/anee-logo-white.png', 'studio-app/brands/anee-logo.png'], [$anee->style['longLogo'], $anee->style['longLogoOnLight']]);
        $this->assertFileExists(public_path($anee->style['longLogo']));
        $this->assertFileExists(public_path($anee->style['longLogoOnLight']));
        $this->assertSame(asset('studio-app/brands/anee-logo-white.png'), $anee->toEditor()['longLogoUrl']);
        $this->assertSame(asset('studio-app/brands/anee-logo.png'), $anee->toEditor()['longLogoOnLightUrl']);
        $this->assertNull(\App\Models\StudioTheme::where('themeKey', 'johntugare')->first()->toEditor()['longLogoUrl']);

        // saving the theme in settings (the form has no long logo) keeps them
        $this->as()->postJson(route('studio-settings.theme'), ['id' => $anee->id, 'action' => 'save', 'name' => 'anee.io', 'colors' => $anee->colors, 'headingFont' => 'Instrument Sans', 'bodyFont' => 'Nunito Sans', 'card' => 'glass'])->assertOk();
        $this->assertSame('studio-app/brands/anee-logo-white.png', $anee->fresh()->style['longLogo']);
        $this->assertSame('glass', $anee->fresh()->style['card']);

        // production: the migration adds them once, and leaves other long logos alone
        $style = $anee->fresh()->style;
        unset($style['longLogo'], $style['longLogoOnLight']);
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $anee->id)->update(['style' => json_encode($style)]);
        (require base_path('database/migrations/2026_12_01_200000_anee_theme_long_logo.php'))->up();
        $this->assertSame('studio-app/brands/anee-logo-white.png', $anee->fresh()->style['longLogo']);
        $this->assertSame('glass', $anee->fresh()->style['card']);
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $anee->id)->update(['style' => json_encode(['card' => 'glass', 'longLogo' => 'studio/1/themes/mine.png'])]);
        (require base_path('database/migrations/2026_12_01_200000_anee_theme_long_logo.php'))->up();
        $this->assertSame('studio/1/themes/mine.png', $anee->fresh()->style['longLogo']);
    }

    public function test_dragon_scale_games_has_its_sites_playful_look_and_a_changed_theme_is_left_alone(): void
    {
        $ds = \App\Models\StudioTheme::where('themeKey', 'dragonscale')->first();
        $this->assertSame(['pop', false, true], [$ds->style['card'], $ds->style['glow'], $ds->style['showLogo']]);
        $this->assertSame(['Lilita One', 'Fredoka'], [$ds->headingFont, $ds->bodyFont]);
        $this->assertSame(['#ff4f86', '#6f4dff', '#1d1640'], [$ds->colors['accent'], $ds->colors['primary'], $ds->colors['cardText']]);
        $this->assertSame('studio-app/brands/dsg-mark.png', $ds->logoPath);
        $this->assertFileExists(public_path($ds->logoPath));
        $this->assertContains('Lilita One', config('studio.fonts'));
        $this->assertContains('Fredoka', config('studio.fonts'));

        // an install from before: the dark neon seed moves to the site's look, once
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $ds->id)->update([
            'colors' => json_encode(['primary' => '#7c3aed', 'accent' => '#f97316', 'text' => '#ffffff', 'card' => '#0f0a1e', 'cardText' => '#f5f3ff', 'label' => '#f97316', 'labelText' => '#140a00', 'stroke' => '#000000']),
            'headingFont' => 'Russo One', 'bodyFont' => 'Poppins', 'radius' => 18, 'logoPath' => null,
            'style' => json_encode(['emoji' => '🎮', 'shadow' => true, 'glow' => true, 'cardOpacity' => 0.94]),
        ]);
        (require base_path('database/migrations/2026_11_30_500000_dragonscale_playful_theme.php'))->up();
        $ds = $ds->fresh();
        $this->assertSame(['pop', false, 1, '🎮'], [$ds->style['card'], $ds->style['glow'], $ds->style['cardOpacity'], $ds->style['emoji']]);
        $this->assertSame(['#ffffff', 'Lilita One', 22, 'studio-app/brands/dsg-mark.png'], [$ds->colors['card'], $ds->headingFont, $ds->radius, $ds->logoPath]);

        // colours, fonts and a logo someone chose stay theirs
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $ds->id)->update([
            'colors' => json_encode(array_merge($ds->colors, ['accent' => '#00ff00'])), 'headingFont' => 'Bangers', 'bodyFont' => 'Inter',
            'logoPath' => 'studio/1/themes/mine.png', 'style' => json_encode(['card' => 'glass']),
        ]);
        (require base_path('database/migrations/2026_11_30_500000_dragonscale_playful_theme.php'))->up();
        $ds = $ds->fresh();
        $this->assertSame(['#00ff00', 'Bangers', 'studio/1/themes/mine.png', 'glass'], [$ds->colors['accent'], $ds->headingFont, $ds->logoPath, $ds->style['card']]);
    }

    public function test_john_tugare_has_the_facets_look_with_formal_fonts(): void
    {
        // 2026-12-24: the facets dark backgrounds' look, Playfair Display headings and Inter
        $jt = \App\Models\StudioTheme::where('themeKey', 'johntugare')->first();
        $this->assertSame(['facets', true, 1], [$jt->style['card'], $jt->style['showLogo'], $jt->style['cardOpacity']]);
        $this->assertSame(['Playfair Display', 'Inter', 'AI INSIGHT', 18], [$jt->headingFont, $jt->bodyFont, $jt->triviaLabel, $jt->radius]);
        $this->assertSame(['#ffd84d', '#ff7aa5', '#171a37', '#ffffff', '#0e1023'], [$jt->colors['primary'], $jt->colors['accent'], $jt->colors['card'], $jt->colors['cardText'], $jt->colors['stroke']]);
        $this->assertSame('studio-app/brands/jt-plane.png', $jt->logoPath);
        $this->assertFileExists(public_path($jt->logoPath));
        $this->assertContains('Playfair Display', config('studio.fonts'));
        $this->assertContains('Inter', config('studio.fonts'));
        $brand = $this->brand('johntugare');
        $this->assertStringContainsString('AI solutions architect', (string) $brand->description);

        // asked for by the admin: the look changes whatever it was, a logo of their own stays, a description of their own stays
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $jt->id)->update([
            'colors' => json_encode(array_merge($jt->colors, ['primary' => '#123456'])), 'headingFont' => 'Montserrat', 'bodyFont' => 'Lato',
            'logoPath' => 'studio/1/themes/mine.png', 'style' => json_encode(['card' => 'pro', 'emoji' => '💡', 'glow' => true]),
        ]);
        $brand->update(['description' => 'My own words about me.']);
        (require base_path('database/migrations/2026_12_24_700000_johntugare_facets_theme.php'))->up();
        $jt = $jt->fresh();
        $this->assertSame(['#ffd84d', 'Playfair Display', 'Inter', 'facets', '◆', true], [$jt->colors['primary'], $jt->headingFont, $jt->bodyFont, $jt->style['card'], $jt->style['emoji'], $jt->style['glow']]);
        $this->assertSame('studio/1/themes/mine.png', $jt->logoPath);
        $this->assertSame('My own words about me.', $brand->fresh()->description);
    }

    public function test_john_tugares_earlier_clean_look_migration_still_leaves_a_changed_theme_alone(): void
    {
        $jt = \App\Models\StudioTheme::where('themeKey', 'johntugare')->first();

        // an install from before: the navy seed moves to the site's look, once
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $jt->id)->update([
            'colors' => json_encode(['primary' => '#0f2a4a', 'accent' => '#c9a227', 'text' => '#ffffff', 'card' => '#ffffff', 'cardText' => '#0f2a4a', 'label' => '#0f2a4a', 'labelText' => '#ffffff', 'stroke' => '#081a30']),
            'headingFont' => 'Montserrat', 'bodyFont' => 'Inter', 'radius' => 14, 'logoPath' => null,
            'style' => json_encode(['emoji' => '💡', 'shadow' => true, 'cardOpacity' => 0.97]),
        ]);
        (require base_path('database/migrations/2026_11_30_600000_johntugare_clean_theme.php'))->up();
        $jt = $jt->fresh();
        $this->assertSame(['pro', 1, '💡'], [$jt->style['card'], $jt->style['cardOpacity'], $jt->style['emoji']]);
        $this->assertSame(['#f1c40f', 'Raleway', 16, 'studio-app/brands/jt-plane.png'], [$jt->colors['primary'], $jt->headingFont, $jt->radius, $jt->logoPath]);

        // colours, fonts and a logo someone chose stay theirs
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $jt->id)->update([
            'colors' => json_encode(array_merge($jt->colors, ['primary' => '#123456'])), 'headingFont' => 'Montserrat', 'bodyFont' => 'Lato',
            'logoPath' => 'studio/1/themes/mine.png', 'style' => json_encode(['card' => 'classic']),
        ]);
        (require base_path('database/migrations/2026_11_30_600000_johntugare_clean_theme.php'))->up();
        $jt = $jt->fresh();
        $this->assertSame(['#123456', 'Montserrat', 'studio/1/themes/mine.png', 'classic'], [$jt->colors['primary'], $jt->headingFont, $jt->logoPath, $jt->style['card']]);
    }

    public function test_salpakan_tactics_has_the_games_look_and_a_changed_theme_is_left_alone(): void
    {
        $sal = \App\Models\StudioTheme::where('themeKey', 'salpakan')->first();
        $this->assertSame(['arcade', true], [$sal->style['card'], $sal->style['showLogo']]);
        $this->assertSame(['Lilita One', 'Fredoka'], [$sal->headingFont, $sal->bodyFont]);
        $this->assertSame(['#1c1832', '#ffbe1a', '#fe5a94', '#3c77e5'], [$sal->colors['stroke'], $sal->colors['accent'], $sal->colors['label'], $sal->colors['primary']]);
        $this->assertSame('studio-app/brands/sal-emblem.png', $sal->logoPath);
        $this->assertFileExists(public_path($sal->logoPath));

        // an install from before: the olive seed moves to the game's look, once
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $sal->id)->update([
            'colors' => json_encode(['primary' => '#4d5d2a', 'accent' => '#d4a017', 'text' => '#fff8e1', 'card' => '#f4ecd2', 'cardText' => '#232b10', 'label' => '#4d5d2a', 'labelText' => '#f7d774', 'stroke' => '#1c230b']),
            'headingFont' => 'Black Ops One', 'bodyFont' => 'Oswald', 'radius' => 10, 'logoPath' => null,
            'style' => json_encode(['emoji' => '🎖️', 'shadow' => true, 'cardOpacity' => 0.97]),
        ]);
        (require base_path('database/migrations/2026_12_01_100000_salpakan_game_theme.php'))->up();
        $sal = $sal->fresh();
        $this->assertSame(['arcade', 1, '🎖️'], [$sal->style['card'], $sal->style['cardOpacity'], $sal->style['emoji']]);
        $this->assertSame(['#fe5a94', 'Lilita One', 18, 'studio-app/brands/sal-emblem.png'], [$sal->colors['label'], $sal->headingFont, $sal->radius, $sal->logoPath]);

        // colours, fonts and a logo someone chose stay theirs
        \Illuminate\Support\Facades\DB::table('studio_themes')->where('id', $sal->id)->update([
            'colors' => json_encode(array_merge($sal->colors, ['label' => '#00aa00'])), 'headingFont' => 'Bangers', 'bodyFont' => 'Lato',
            'logoPath' => 'studio/1/themes/mine.png', 'style' => json_encode(['card' => 'pop']),
        ]);
        (require base_path('database/migrations/2026_12_01_100000_salpakan_game_theme.php'))->up();
        $sal = $sal->fresh();
        $this->assertSame(['#00aa00', 'Bangers', 'studio/1/themes/mine.png', 'pop'], [$sal->colors['label'], $sal->headingFont, $sal->logoPath, $sal->style['card']]);
    }

    public function test_a_theme_keeps_its_trivia_card_look(): void
    {
        $theme = \App\Models\StudioTheme::where('themeKey', 'johntugare')->first();
        $colors = $theme->colors;
        $save = fn (array $extra) => $this->as()->postJson(route('studio-settings.theme'), ['id' => $theme->id, 'action' => 'save', 'name' => 'John Tugare', 'colors' => $colors, 'headingFont' => 'Montserrat', 'bodyFont' => 'Inter'] + $extra);
        $save(['card' => 'glass'])->assertOk();
        $this->assertSame('glass', $theme->fresh()->style['card']);
        $save(['card' => 'pop'])->assertOk();
        $this->assertSame('pop', $theme->fresh()->style['card']);
        $save(['card' => 'pro'])->assertOk();
        $this->assertSame('pro', $theme->fresh()->style['card']);
        $save(['card' => 'arcade'])->assertOk();
        $this->assertSame('arcade', $theme->fresh()->style['card']);
        $save(['card' => 'facets'])->assertOk();
        $this->assertSame('facets', $theme->fresh()->style['card']);
        $this->as()->get(route('studio-settings.index'))->assertOk()->assertSee('<option value="facets">Facets: deep navy, faceted triangles</option>', false);
        $save([])->assertOk();
        $this->assertSame('classic', $theme->fresh()->style['card']);
        $save(['card' => 'neon'])->assertStatus(422);
    }

    public function test_a_storage_or_database_failure_is_logged_not_shown(): void
    {
        \Illuminate\Support\Facades\Schema::drop('studio_uploads');
        $res = $this->as()->postJson(route('studio-upload.start'), ['kind' => 'video', 'name' => 'clip.mp4', 'mime' => 'video/mp4', 'size' => 1000, 'source' => 'upload']);
        $res->assertStatus(500)->assertJsonPath('success', false);
        $this->assertStringNotContainsString('SQL', (string) $res->json('message'));
        $this->assertStringNotContainsString('studio_uploads', (string) $res->json('message'));
        $this->assertSame('deleted', StudioMedia::latest('id')->first()->delete_status);
    }

    public function test_an_upload_refuses_the_wrong_kind_of_file_and_files_too_big(): void
    {
        $this->as()->postJson(route('studio-upload.start'), ['kind' => 'image', 'name' => 'x.svg', 'mime' => 'image/svg+xml', 'size' => 100, 'source' => 'upload'])->assertStatus(422);
        $this->as()->postJson(route('studio-upload.start'), ['kind' => 'image', 'name' => 'x.html', 'mime' => 'text/html', 'size' => 100, 'source' => 'upload'])->assertStatus(422);
        $this->as()->postJson(route('studio-upload.start'), ['kind' => 'image', 'name' => 'big.jpg', 'mime' => 'image/jpeg', 'size' => 500 * 1024 * 1024, 'source' => 'upload'])
            ->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_files_are_private_to_their_admin_and_the_public_link_needs_its_signature(): void
    {
        $media = $this->media('video');
        $other = $this->admin('other@example.test');

        $this->actingAs($other)->get(route('studio-media.file', ['id' => $media->id]))->assertNotFound();
        $this->get(route('studio-public-media', ['id' => $media->id, 'name' => 'clip.mp4']))->assertStatus(403);
        $this->get($media->publicUrl())->assertOk();
        $this->as()->get(route('studio-asset', ['p' => '../.env']))->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Projects
    // ------------------------------------------------------------------

    public function test_a_project_made_from_a_video_starts_with_it_and_autosave_keeps_the_timeline(): void
    {
        $media = $this->media('video');
        $res = $this->as()->postJson(route('studio-project.create'), ['mediaId' => $media->id, 'presetKey' => 'reels', 'brandId' => $this->brand('johntugare')->id])->assertOk();
        $project = StudioProject::findOrFail($res->json('data.id'));
        $this->assertSame([1080, 1920, 180], [$project->width, $project->height, $project->maxSeconds]);
        $this->assertSame($this->brand('johntugare')->themeId, $project->themeId);
        $main = collect($project->timelineArray()['tracks'])->firstWhere('type', 'main');
        $this->assertSame($media->id, $main['items'][0]['mediaId']);
        $this->assertEquals(12, $main['items'][0]['out']);

        $timeline = $project->timelineArray();
        $timeline['tracks'][0]['items'][] = ['id' => 't1', 'type' => 'text', 'start' => 1, 'in' => 0, 'out' => 4, 'speed' => 1, 'text' => ['variant' => 'trivia', 'body' => 'Rice is a *grass*']];
        $this->as()->postJson(route('studio-editor.save'), [
            'id' => $project->id, 'name' => 'Renamed', 'presetKey' => 'youtube', 'width' => 1920, 'height' => 1080, 'fps' => 30,
            'maxSeconds' => 3600, 'durationMs' => 12000, 'timeline' => json_encode($timeline),
            'thumb' => 'data:image/jpeg;base64,' . base64_encode($this->tinyJpeg()),
        ])->assertOk();
        $project->refresh();
        $this->assertSame(['Renamed', 'youtube', 1920], [$project->name, $project->presetKey, $project->width]);
        $this->assertSame('Rice is a *grass*', $project->timelineArray()['tracks'][0]['items'][0]['text']['body']);
        $this->assertTrue(Storage::disk('public')->exists($project->thumbPath));

        $this->as()->postJson(route('studio-editor.save'), ['id' => $project->id, 'name' => 'x', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'durationMs' => 0, 'timeline' => '{"no":"tracks"}'])
            ->assertStatus(422);
    }

    public function test_the_editor_loads_its_effects_between_the_compositor_and_the_export(): void
    {
        // studio-fx.js adds filters, effects, effect layers and transitions to the compositor
        // (Studio.R.fx); stickers, frames and falling things build on its shapes and effects;
        // the occasions need the calendar; the export and the editor draw with all of them
        $project = StudioProject::create(['usersId' => $this->admin()->id, 'name' => 'Rice trivia', 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'delete_status' => 'active']);
        $this->as()->get(route('studio-editor.index', ['id' => $project->id]))->assertOk()->assertSeeInOrder([
            'studio-render.js?v=', 'studio-fx.js?v=', 'studio-stickers.js?v=', 'studio-decor.js?v=', 'studio-calendar.js?v=', 'studio-occasions.js?v=',
            'studio-export.js?v=', 'studio-editor.js?v=', 'studio-editor-ui.js?v=',
        ], false)->assertSee('family=Noto+Sans+Tagalog', false);
    }

    public function test_stickers_frames_and_letter_animations_are_saved_with_the_timeline(): void
    {
        $media = $this->media('video');
        $project = StudioProject::create(['usersId' => $this->admin()->id, 'name' => 'Pasko', 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'delete_status' => 'active']);
        $timeline = ['version' => 5, 'width' => 1080, 'height' => 1920, 'fps' => 30, 'tracks' => [
            ['id' => 't_text', 'type' => 'overlay', 'name' => 'Text', 'items' => [
                ['id' => 'g1', 'type' => 'text', 'start' => 0, 'in' => 0, 'out' => 5, 'speed' => 1, 'text' => ['variant' => 'title', 'label' => 'DECEMBER 25', 'body' => 'Maligayang *Pasko*!'],
                    'tanim' => ['in' => 'letters-drop', 'inDur' => 1.1, 'loop' => 'shimmer', 'speed' => 1, 'amount' => 1, 'out' => 'letters-rise', 'outDur' => 0.6]],
            ]],
            ['id' => 't_st', 'type' => 'overlay', 'name' => 'Stickers', 'items' => [
                ['id' => 's1', 'type' => 'sticker', 'start' => 0, 'in' => 0, 'out' => 5, 'speed' => 1, 'sticker' => ['key' => 'parol', 'colors' => ['0' => '#0038a8'], 'speed' => 1.5], 'box' => ['x' => 0.5, 'y' => 0.25, 'w' => 0.24, 'rot' => 0], 'outline' => true],
                ['id' => 's2', 'type' => 'sticker', 'start' => 5, 'in' => 0, 'out' => 4, 'speed' => 1, 'sticker' => ['key' => 'baybayin', 'text' => 'Wika', 't0' => 1.2], 'box' => ['x' => 0.5, 'y' => 0.7, 'w' => 0.34, 'rot' => 0]],
                ['id' => 's3', 'type' => 'sticker', 'start' => 9, 'in' => 0, 'out' => 2, 'speed' => 1, 'sticker' => ['key' => 'emoji', 'text' => "\u{1F384}"], 'box' => ['x' => 0.3, 'y' => 0.3, 'w' => 0.22, 'rot' => 0]],
            ]],
            ['id' => 't_fx', 'type' => 'overlay', 'name' => 'Effects', 'items' => [
                ['id' => 'f1', 'type' => 'fx', 'start' => 0, 'in' => 0, 'out' => 9, 'speed' => 1, 'fx' => ['snow' => 0.35, 'baybayin' => 0.4], 'fadeIn' => 0.6, 'fadeOut' => 0.6],
            ]],
            ['id' => 't_fr', 'type' => 'overlay', 'name' => 'Frames', 'items' => [
                ['id' => 'r1', 'type' => 'frame', 'start' => 0, 'in' => 0, 'out' => 9, 'speed' => 1, 'frame' => ['key' => 'xmas-lights', 'colors' => ['#e63946', '#f4b41a'], 'speed' => 0.8], 'opacity' => 0.9, 'fadeIn' => 0.4, 'fadeOut' => 0.4],
            ]],
            ['id' => 't_main', 'type' => 'main', 'name' => 'Main video', 'items' => [
                ['id' => 'c1', 'type' => 'video', 'mediaId' => $media->id, 'start' => 0, 'in' => 0, 'out' => 9, 'speed' => 1, 'fit' => 'cover'],
            ]],
        ]];
        $this->as()->postJson(route('studio-editor.save'), [
            'id' => $project->id, 'name' => 'Pasko', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'durationMs' => 11000, 'timeline' => json_encode($timeline),
        ])->assertOk();

        $saved = collect($project->fresh()->timelineArray()['tracks'])->keyBy('id');
        $this->assertSame(['letters-drop', 'shimmer', 'letters-rise'], [$saved['t_text']['items'][0]['tanim']['in'], $saved['t_text']['items'][0]['tanim']['loop'], $saved['t_text']['items'][0]['tanim']['out']]);
        $this->assertSame(['sticker', 'parol', '#0038a8', true], [$saved['t_st']['items'][0]['type'], $saved['t_st']['items'][0]['sticker']['key'], $saved['t_st']['items'][0]['sticker']['colors'][0], $saved['t_st']['items'][0]['outline']]);
        $this->assertSame(['baybayin', 'Wika', 1.2], [$saved['t_st']['items'][1]['sticker']['key'], $saved['t_st']['items'][1]['sticker']['text'], $saved['t_st']['items'][1]['sticker']['t0']]);
        $this->assertSame("\u{1F384}", $saved['t_st']['items'][2]['sticker']['text']);
        $this->assertSame(['snow' => 0.35, 'baybayin' => 0.4], $saved['t_fx']['items'][0]['fx']);
        $this->assertSame(['frame', 'xmas-lights', 0.9], [$saved['t_fr']['items'][0]['type'], $saved['t_fr']['items'][0]['frame']['key'], $saved['t_fr']['items'][0]['opacity']]);
    }

    public function test_the_post_designer_loads_the_shared_calendar_before_its_philippine_templates(): void
    {
        // studio-design-ph.js reads its dates from Studio.Cal (studio-calendar.js)
        $this->as()->get(route('studio-design.index'))->assertOk()->assertSeeInOrder([
            'studio-render.js?v=', 'studio-calendar.js?v=', 'studio-design.js?v=', 'studio-design-ph.js?v=', 'studio-design-ui.js?v=',
        ], false);
    }

    public function test_filters_effects_animations_transitions_and_effect_layers_are_saved_with_the_timeline(): void
    {
        $media = $this->media('video');
        $project = StudioProject::create(['usersId' => $this->admin()->id, 'name' => 'Rice trivia', 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'delete_status' => 'active']);
        $clip = ['type' => 'video', 'mediaId' => $media->id, 'in' => 0, 'out' => 3, 'speed' => 1, 'fit' => 'cover'];
        $timeline = ['version' => 5, 'width' => 1080, 'height' => 1920, 'fps' => 30, 'tracks' => [
            ['id' => 't_text', 'type' => 'overlay', 'name' => 'Text', 'items' => [
                ['id' => 'x1', 'type' => 'text', 'start' => 0, 'in' => 0, 'out' => 3, 'speed' => 1, 'enter' => ['type' => 'tumble', 'dur' => 0.6], 'loop' => ['type' => 'sway', 'speed' => 1.5, 'amount' => 0.8], 'text' => ['variant' => 'title', 'body' => 'Hi']],
            ]],
            ['id' => 't_fx', 'type' => 'overlay', 'name' => 'Effects', 'items' => [
                ['id' => 'f1', 'type' => 'fx', 'start' => 1, 'in' => 0, 'out' => 4, 'speed' => 1, 'look' => 'cinematic', 'fx' => ['snow' => 0.5, 'grain' => 0.3], 'fadeIn' => 0.3, 'fadeOut' => 0.3],
            ]],
            ['id' => 't_main', 'type' => 'main', 'name' => 'Main video', 'items' => [
                $clip + ['id' => 'c1', 'start' => 0, 'look' => 'duo_brand', 'lookAmount' => 0.7, 'filters' => ['warmth' => 0.4, 'fade' => 0.2], 'fx' => ['vhs' => 0.6], 'motion' => ['type' => 'zoom-in', 'amount' => 0.5], 'flipX' => true],
                $clip + ['id' => 'c2', 'start' => 3, 'trans' => ['type' => 'whip', 'dur' => 0.4]],
            ]],
        ]];
        $this->as()->postJson(route('studio-editor.save'), [
            'id' => $project->id, 'name' => 'Rice trivia', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'durationMs' => 6000, 'timeline' => json_encode($timeline),
        ])->assertOk();

        $saved = collect($project->fresh()->timelineArray()['tracks'])->keyBy('id');
        $this->assertSame(['type' => 'whip', 'dur' => 0.4], $saved['t_main']['items'][1]['trans']);
        $this->assertSame(['vhs' => 0.6], $saved['t_main']['items'][0]['fx']);
        $this->assertSame(['duo_brand', 0.7, true, 'zoom-in'], [$saved['t_main']['items'][0]['look'], $saved['t_main']['items'][0]['lookAmount'], $saved['t_main']['items'][0]['flipX'], $saved['t_main']['items'][0]['motion']['type']]);
        $this->assertSame(['fx', ['snow' => 0.5, 'grain' => 0.3]], [$saved['t_fx']['items'][0]['type'], $saved['t_fx']['items'][0]['fx']]);
        $this->assertSame('sway', $saved['t_text']['items'][0]['loop']['type']);
    }

    public function test_a_recording_from_the_editor_lands_at_the_end_of_its_project(): void
    {
        $first = $this->media('video');
        $project = StudioProject::findOrFail($this->as()->postJson(route('studio-project.create'), ['mediaId' => $first->id])->json('data.id'));
        $second = $this->media('video', 900, ['durationMs' => 3000]);

        $this->as()->postJson(route('studio-project.create'), ['mediaId' => $second->id, 'projectId' => $project->id])->assertOk()->assertJsonPath('data.id', $project->id);
        $items = collect($project->fresh()->timelineArray()['tracks'])->firstWhere('type', 'main')['items'];
        $this->assertCount(2, $items);
        $this->assertEquals(12, $items[1]['start']);
    }

    // ------------------------------------------------------------------
    // Scheduler
    // ------------------------------------------------------------------

    public function test_scheduling_checks_each_platform_then_creates_a_target_per_account(): void
    {
        $this->xOn();
        $video = $this->media('video');
        $x = $this->account('x');
        $tiktok = $this->account('tiktok');
        $youtube = $this->account('youtube');
        $at = now('Asia/Manila')->addDay()->format('Y-m-d H:i');
        $long = str_repeat('word ', 80);

        $this->as()->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand()->id, 'mediaId' => $video->id, 'caption' => $long, 'when' => 'later', 'scheduledAt' => $at,
            'targets' => [['accountId' => $x->id], ['accountId' => $tiktok->id, 'options' => ['mode' => 'direct']]]])
            ->assertStatus(422)->assertJsonFragment(['success' => false])
            ->assertSee('the most it takes is 280')->assertSee('choose who can see the video')->assertSee('Music Usage Confirmation');

        $res = $this->as()->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand()->id, 'mediaId' => $video->id, 'caption' => 'Rice facts!', 'when' => 'later', 'scheduledAt' => $at,
            'targets' => [
                ['accountId' => $x->id],
                ['accountId' => $tiktok->id, 'options' => ['mode' => 'direct', 'privacy' => 'SELF_ONLY', 'consent' => true, 'disableComment' => true, 'bogus' => 'x']],
                ['accountId' => $youtube->id, 'caption' => "Rice facts\nmore", 'options' => ['privacy' => 'unlisted']],
            ]])->assertOk();
        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame('scheduled', $post->status);
        $targets = $post->targets()->orderBy('id')->get();
        $this->assertCount(3, $targets);
        $this->assertTrue($targets->every(fn ($t) => $t->scheduledAt && $t->scheduledAt->format('Y-m-d H:i') === $at));
        $this->assertSame(['mode' => 'direct', 'privacy' => 'SELF_ONLY', 'disableComment' => true, 'consent' => true], $targets[1]->options);
        $this->assertSame('Rice facts', $targets[2]->options['title']);
        $this->assertSame('unlisted', $targets[2]->options['privacy']);
    }

    public function test_photos_go_only_where_they_can_and_instagram_wants_a_jpeg(): void
    {
        $png = $this->media('image', 500, ['mime' => 'image/png', 'name' => 'frame.png']);
        $ig = $this->account('instagram');
        $yt = $this->account('youtube');

        $this->as()->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand()->id, 'mediaId' => $png->id, 'caption' => 'Hi', 'when' => 'now',
            'targets' => [['accountId' => $ig->id], ['accountId' => $yt->id]]])
            ->assertStatus(422)->assertSee('JPEG photos only')->assertSee('does not take photos');
    }

    public function test_a_post_can_be_canceled_copied_and_deleted(): void
    {
        $video = $this->media('video');
        $acc = $this->account('linkedin');
        $id = $this->as()->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand()->id, 'mediaId' => $video->id, 'caption' => 'Hello', 'when' => 'later',
            'scheduledAt' => now('Asia/Manila')->addHours(3)->format('Y-m-d H:i'), 'targets' => [['accountId' => $acc->id]]])->json('data.id');

        $copy = $this->as()->postJson(route('studio-scheduler.action'), ['id' => $id, 'action' => 'duplicate'])->assertOk()->json('data.id');
        $this->assertSame('draft', StudioPost::find($copy)->status);
        $this->as()->postJson(route('studio-scheduler.action'), ['id' => $id, 'action' => 'cancel'])->assertOk();
        $this->assertSame('canceled', StudioPost::find($id)->status);
        $this->assertSame('canceled', StudioPostTarget::where('postId', $id)->value('status'));
        $this->as()->postJson(route('studio-scheduler.action'), ['id' => $id, 'action' => 'delete'])->assertOk();
        $this->assertSame('deleted', StudioPost::find($id)->delete_status);

        $this->as()->getJson(route('studio-scheduler.data', ['start' => now()->subMonth()->toIso8601String(), 'end' => now()->addMonth()->toIso8601String()]))
            ->assertOk()->assertJsonCount(0, 'data.events');
    }

    // ------------------------------------------------------------------
    // Signing in with the platforms
    // ------------------------------------------------------------------

    public function test_connecting_youtube_signs_in_and_saves_the_channel_for_the_company(): void
    {
        $this->app('google', 'g-client', 'g-secret');
        $brand = $this->brand('johntugare');

        $start = $this->as()->get(route('studio-oauth.start', ['app' => 'google', 'brand' => $brand->id]));
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $start->headers->get('Location'));
        $state = session('studio_oauth.state');
        $this->assertNotEmpty($state);

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29', 'expires_in' => 3599, 'refresh_token' => '1//r']),
            'www.googleapis.com/youtube/v3/channels*' => Http::response(['items' => [['id' => 'UC1', 'snippet' => ['title' => 'John Tugare', 'customUrl' => '@johntugare']]]]),
        ]);
        $this->as()->get(route('studio-oauth.callback', ['state' => 'wrong', 'code' => 'c']))->assertRedirect(route('studio-settings.index'));
        $this->assertSame(0, StudioAccount::count());

        $this->as()->withSession(['studio_oauth' => ['state' => 's1', 'app' => 'google', 'brand' => $brand->id, 'verifier' => null, 'at' => time()]])
            ->get(route('studio-oauth.callback', ['state' => 's1', 'code' => 'the-code']))
            ->assertRedirect(route('studio-settings.index'))->assertSessionHas('success');
        $acc = StudioAccount::firstOrFail();
        $this->assertSame([$brand->id, 'youtube', 'UC1', 'ya29', '1//r'], [$acc->brandId, $acc->platform, $acc->externalId, $acc->accessToken, $acc->refreshToken]);
    }

    public function test_connecting_without_the_app_saved_explains_what_to_do(): void
    {
        $this->as()->get(route('studio-oauth.start', ['app' => 'tiktok', 'brand' => $this->brand()->id]))
            ->assertRedirect()->assertSessionHas('error');
    }

    public function test_after_facebook_the_admin_picks_which_pages_and_instagram_are_the_companys(): void
    {
        $this->app('meta', 'm-app', 'm-secret');
        $brand = $this->brand('dragonscalegames');
        Http::fake([
            'graph.facebook.com/v27.0/oauth/access_token*' => fn (Request $r) => Http::response(['access_token' => ($r['grant_type'] ?? null) === 'fb_exchange_token' ? 'long' : 'short', 'expires_in' => 5183944]),
            'graph.facebook.com/v27.0/me/accounts*' => Http::response(['data' => [
                ['id' => '111', 'name' => 'Dragon Scale Games', 'access_token' => 'pt-111', 'instagram_business_account' => ['id' => '1789', 'username' => 'dragonscalegames']],
                ['id' => '222', 'name' => 'Someone else', 'access_token' => 'pt-222'],
            ]]),
        ]);
        $this->as()->withSession(['studio_oauth' => ['state' => 's2', 'app' => 'meta', 'brand' => $brand->id, 'verifier' => null, 'at' => time()]])
            ->get(route('studio-oauth.callback', ['state' => 's2', 'code' => 'c']))->assertRedirect(route('studio-settings.index') . '#pick');
        $pick = Crypt::decrypt(session('studio_meta_pick'));
        $this->assertCount(3, $pick['candidates']);
        $this->as()->get(route('studio-settings.index'))->assertOk()->assertSee('Which of these belong to Dragon Scale Games?');

        $this->as()->withSession(['studio_meta_pick' => session('studio_meta_pick')])
            ->post(route('studio-oauth.pick'), ['picks' => [0, 1]])->assertRedirect(route('studio-settings.index'));
        $this->assertSame(['facebook', 'instagram'], StudioAccount::where('brandId', $brand->id)->orderBy('id')->pluck('platform')->all());
        $this->assertSame('pt-111', StudioAccount::where('platform', 'instagram')->first()->accessToken);
    }

    public function test_settings_keep_a_saved_secret_when_the_box_is_left_empty(): void
    {
        $this->as()->postJson(route('studio-settings.save'), ['section' => 'apps', 'app' => 'tiktok', 'clientId' => 'tid', 'clientSecret' => 'tsecret'])->assertOk();
        $this->as()->postJson(route('studio-settings.save'), ['section' => 'apps', 'app' => 'tiktok', 'clientId' => 'tid2', 'clientSecret' => ''])->assertOk();
        StudioSetting::forget();
        $this->assertSame(['tid2', 'tsecret'], [StudioSetting::get('app.tiktok.id'), StudioSetting::get('app.tiktok.secret')]);
        $this->assertNotSame('tsecret', StudioSetting::where('settingKey', 'app.tiktok.secret')->first()->getRawOriginal('settingValue'));
        // X is turned off (2026-12-09): its app is not taken any more
        $this->as()->postJson(route('studio-settings.save'), ['section' => 'apps', 'app' => 'x', 'clientId' => 'xid', 'clientSecret' => 'xsecret'])->assertStatus(422);

        $this->as()->postJson(route('studio-settings.save'), ['section' => 'ai', 'openaiKey' => 'sk-test-123456', 'textProvider' => 'openai'])->assertOk();
        StudioSetting::forget();
        $this->assertSame('sk-test-123456', StudioAi::key('openai'));
        $this->assertSame('sk-t••••••••3456', StudioSetting::masked('ai.openai.key'));
    }

    public function test_a_theme_saves_its_colours_and_rejects_bad_ones(): void
    {
        $theme = \App\Models\StudioTheme::where('themeKey', 'salpakan')->first();
        $colors = array_fill_keys(array_keys(\App\Models\StudioTheme::COLOR_KEYS), '#123456');
        $this->as()->postJson(route('studio-settings.theme'), ['id' => $theme->id, 'action' => 'save', 'name' => 'Salpakan', 'colors' => $colors, 'headingFont' => 'Black Ops One', 'bodyFont' => 'Oswald', 'radius' => 12, 'shadow' => 1])
            ->assertOk();
        $this->assertSame('#123456', $theme->fresh()->colors['accent']);
        $colors['accent'] = 'red;}';
        $this->as()->postJson(route('studio-settings.theme'), ['id' => $theme->id, 'action' => 'save', 'name' => 'Salpakan', 'colors' => $colors, 'headingFont' => 'Black Ops One', 'bodyFont' => 'Oswald'])
            ->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Music and AI
    // ------------------------------------------------------------------

    public function test_free_music_search_keeps_only_tracks_a_business_may_use_and_a_track_comes_in_with_its_credit(): void
    {
        $id = '0a1b2c3d-4e5f-6789-abcd-ef0123456789';
        $track = ['id' => $id, 'title' => 'Sunny Farm', 'creator' => 'Ana', 'url' => 'https://prod-1.storage.jamendo.com/x.mp3', 'license' => 'by', 'license_version' => '4.0',
            'attribution' => '"Sunny Farm" by Ana is licensed under CC BY 4.0.', 'duration' => 125000, 'source' => 'jamendo'];
        Http::fake([
            'api.openverse.org/v1/audio/' . $id . '/' => Http::response($track),
            'api.openverse.org/v1/audio/*' => Http::response(['results' => [$track, array_merge($track, ['id' => 'nc', 'license' => 'by-nc'])]]),
            'prod-1.storage.jamendo.com/*' => Http::response('ID3fakeaudio', 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        $results = $this->as()->getJson(route('studio-music.search', ['q' => 'farm']))->assertOk()->json('data.results');
        $this->assertCount(1, $results);
        $this->assertEquals([125, true], [$results[0]['duration'], $results[0]['needsCredit']]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'license_type=commercial%2Cmodification'));

        $media = $this->as()->postJson(route('studio-music.import'), ['openverseId' => $id])->assertOk()->json('data');
        $this->assertSame(['audio', 'library', '"Sunny Farm" by Ana is licensed under CC BY 4.0.'], [$media['kind'], $media['source'], $media['attribution']]);
        $this->assertSame('ID3fakeaudio', Storage::disk('public')->get(StudioMedia::find($media['id'])->path));
    }

    public function test_an_openai_picture_is_made_once_and_lands_in_the_library(): void
    {
        StudioSetting::put('ai.openai.key', 'sk-test', true);
        Http::fake(['api.openai.com/v1/images/generations' => Http::response(['data' => [['b64_json' => base64_encode($this->tinyJpeg())]]])]);

        $job = $this->as()->postJson(route('studio-ai.start'), ['kind' => 'image', 'provider' => 'openai', 'model' => 'gpt-image-2.6-flare', 'prompt' => 'A rice field at dawn', 'width' => 1080, 'height' => 1920])
            ->assertOk()->json('data');
        $this->as()->postJson(route('studio-ai.run'), ['id' => $job['id']])->assertOk()->assertJsonPath('data.status', 'done');
        $this->as()->postJson(route('studio-ai.run'), ['id' => $job['id']])->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['size'] === '1152x2048' && $r['output_format'] === 'jpeg');

        $status = $this->as()->getJson(route('studio-ai.status', ['id' => $job['id']]))->assertOk()->json('data');
        $this->assertSame('image', $status['media']['kind']);
        $this->assertSame('ready', StudioMedia::find($status['media']['id'])->status);
    }

    public function test_a_gemini_omni_video_is_downloaded_from_its_file(): void
    {
        StudioSetting::put('ai.gemini.key', 'g-key', true);
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response(['id' => 'int-1', 'status' => 'completed',
                'steps' => [['type' => 'model_output', 'content' => [['type' => 'video', 'uri' => 'https://generativelanguage.googleapis.com/v1beta/files/abc123', 'mime_type' => 'video/mp4']]]]]),
            'generativelanguage.googleapis.com/v1beta/files/abc123:download*' => Http::response('MP4BYTES', 200, ['Content-Type' => 'video/mp4']),
            'generativelanguage.googleapis.com/v1beta/files/abc123' => Http::response(['name' => 'files/abc123', 'state' => 'ACTIVE']),
        ]);

        $job = StudioAi::start($this->admin()->id, ['kind' => 'video', 'provider' => 'gemini', 'model' => 'gemini-omni-1.2-flash', 'prompt' => 'Farmer waving', 'width' => 1080, 'height' => 1920, 'seconds' => 6]);
        $this->assertTrue(StudioAi::run($job));
        $job->refresh();
        $this->assertSame('done', $job->status, (string) $job->error);
        $this->assertSame('MP4BYTES', Storage::disk('public')->get($job->media->path));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/interactions') && $r['response_format']['aspect_ratio'] === '9:16' && $r['response_format']['duration'] === '6s');
    }

    public function test_a_failed_ai_job_says_why(): void
    {
        StudioSetting::put('ai.openai.key', 'sk-test', true);
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Billing hard limit reached']], 429)]);
        $job = StudioAi::start($this->admin()->id, ['kind' => 'image', 'provider' => 'openai', 'model' => 'gpt-image-2', 'prompt' => 'Anything here']);
        StudioAi::run($job);
        $this->assertSame('failed', $job->fresh()->status);
        $this->assertStringContainsString('Billing hard limit reached', $job->fresh()->error);
        $this->assertSame('failed', $job->media->fresh()->status);
    }

    public function test_trivia_ideas_are_read_from_the_ai_answer(): void
    {
        StudioSetting::put('ai.claude.key', 'ak', true);
        StudioSetting::put('ai.text.provider', 'claude');
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['content' => [['type' => 'text', 'text' => "Here you go:\n```json\n[{\"body\": \"Rice is a *grass*.\", \"answer\": \"\"}, {\"body\": \"How many grains in a cup?\", \"answer\": \"About 7,000\"}]\n```"]]])]);

        $items = $this->as()->postJson(route('studio-ai.text'), ['kind' => 'trivia', 'topic' => 'rice'])->assertOk()->json('data.items');
        $this->assertSame('Rice is a *grass*.', $items[0]['body']);
        $this->assertSame('About 7,000', $items[1]['answer']);
    }

    public function test_the_openai_size_follows_the_frame_shape(): void
    {
        $this->assertSame('1152x2048', StudioAi::openaiSize('gpt-image-2', 1080, 1920));
        $this->assertSame('2048x1152', StudioAi::openaiSize('gpt-image-2.6-flare', 1920, 1080));
        $this->assertSame('1536x1536', StudioAi::openaiSize('gpt-image-2', 1080, 1080));
        $this->assertSame('1024x1536', StudioAi::openaiSize('gpt-image-1', 1080, 1920));
        $this->assertSame('9:16', StudioAi::geminiRatio(1080, 1920));
        $this->assertSame('4:5', StudioAi::geminiRatio(1080, 1350));
    }

    private function tinyJpeg(): string
    {
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        imagejpeg($img);

        return (string) ob_get_clean();
    }
}
