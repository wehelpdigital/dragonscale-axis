<?php

namespace Tests\Feature\Dashboard;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * TouristGuide's admin pages are one-part addresses with what changes in the query
 * (/resort-guru-fiestas-edit?id=5, never /resort-guru-fiestas/5/edit), and never end in a slash:
 * nested addresses broke the pages' layout (2026-12-22).
 */
class TouristGuideAddressesTest extends DashboardTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('rg_fiestas', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 200)->unique();
            $t->string('name');
            $t->string('region_cluster', 50);
            $t->string('province', 100)->nullable();
            $t->string('city_or_town', 100)->nullable();
            $t->unsignedTinyInteger('month')->nullable();
            $t->string('date_label', 120)->nullable();
            $t->string('summary', 500)->nullable();
            $t->string('cover_image_path', 500)->nullable();
            $t->string('og_image_path', 500)->nullable();
            $t->string('meta_title', 200)->nullable();
            $t->text('meta_description')->nullable();
            $t->string('h1', 200)->nullable();
            $t->boolean('is_published')->default(true);
            $t->timestamp('published_at')->nullable();
            $t->unsignedBigInteger('author_id')->nullable();
            $t->unsignedBigInteger('pageviews_30d')->default(0);
            $t->timestamps();
        });
        Schema::create('rg_content_blocks', function (Blueprint $t) {
            $t->id();
            $t->string('owner_type', 50);
            $t->unsignedBigInteger('owner_id');
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->string('block_type', 50);
            $t->longText('payload_json')->nullable();
            $t->timestamps();
        });
    }

    private function fiesta(string $slug = 'sinulog'): int
    {
        return (int) DB::table('rg_fiestas')->insertGetId(['slug' => $slug, 'name' => 'Sinulog Festival',
            'region_cluster' => 'visayas', 'is_published' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_every_tourist_guide_page_is_a_one_part_address(): void
    {
        $seen = 0;
        foreach (Route::getRoutes() as $route) {
            $action = (string) ($route->getAction('controller') ?? '');
            $uri = $route->uri();
            if (! str_contains($action, 'resortGuruAdmin') && ! str_starts_with($uri, 'resort-guru')) {
                continue;
            }
            if ($uri === 'api/resort-guru/inquiries') {
                continue; // the public site's inquiry intake: an API other servers call, not a page
            }
            $seen++;
            $this->assertStringNotContainsString('/', $uri, $uri . ' is nested; put what changes in the query');
            $this->assertStringNotContainsString('{', $uri, $uri . ' carries a value in the path; put it in the query');
        }
        $this->assertGreaterThan(50, $seen);

        $this->assertSame(url('/resort-guru-behavior-pages'), route('resort-guru-behavior.pages'));
        $this->assertSame(url('/resort-guru-behavior-heatmap') . '?path=%2Fbeaches', route('resort-guru-behavior.heatmap', ['path' => '/beaches']));
        $this->assertSame(url('/resort-guru-fiestas-edit') . '?id=5', route('resort-guru-fiestas.edit', ['id' => 5]));
        $this->assertSame(url('/resort-guru-fiestas-blocks') . '?id=5', route('resort-guru-fiestas.blocks', ['id' => 5]));
    }

    /** Laravel's test helpers take the slash off the end of an address, so these go to the app as they are. */
    private function raw(string $method, string $path, array $data = []): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('http://localhost' . $path, $method, $data);

        return $this->app->make(HttpKernel::class)->handle($request);
    }

    public function test_a_slash_at_the_end_goes_to_the_address_without_it_and_old_nested_addresses_are_gone(): void
    {
        $r = $this->raw('GET', '/resort-guru-behavior/');
        $this->assertSame(302, $r->getStatusCode(), 'a 302, never a 301 browsers keep');
        $this->assertSame('http://localhost/resort-guru-behavior', $r->headers->get('Location'));
        $this->assertSame('http://localhost/resort-guru-behavior-page?path=%2Fbeaches',
            $this->raw('GET', '/resort-guru-behavior-page/?path=%2Fbeaches')->headers->get('Location'));
        $this->assertSame('http://localhost/resort-guru-fiestas-edit?id=4', $this->raw('GET', '/resort-guru-fiestas-edit//?id=4')->headers->get('Location'));
        $this->assertNull($this->raw('GET', '/login/')->headers->get('Location'), 'addresses outside TouristGuide are left alone');

        // A form's POST is never turned into a GET, and other modules keep their own answer (/studio/ hands off to /studio-create).
        $this->assertNotSame('http://localhost/resort-guru-fiestas-store', $this->raw('POST', '/resort-guru-fiestas-store/')->headers->get('Location'));
        $studio = $this->raw('GET', '/studio/');
        $this->assertSame(302, $studio->getStatusCode());
        $this->assertStringEndsWith('/studio-create', (string) $studio->headers->get('Location'));

        $admin = $this->admin();
        $this->actingAs($admin)->get('/resort-guru-behavior/pages')->assertNotFound();
        $this->actingAs($admin)->get('/resort-guru-fiestas/1/edit')->assertNotFound();
        $this->assertSame(0, DB::table('rg_fiestas')->count());
    }

    public function test_a_fiesta_is_changed_deleted_and_given_content_blocks_by_its_id_in_the_query(): void
    {
        $admin = $this->admin();
        $id = $this->fiesta();

        $this->actingAs($admin)->put('/resort-guru-fiestas-update?id=' . $id, ['name' => 'Sinulog 2027', 'region_cluster' => 'visayas', 'slug' => 'sinulog'])
            ->assertRedirect(url('/resort-guru-fiestas-edit') . '?id=' . $id);
        $this->assertSame('Sinulog 2027', DB::table('rg_fiestas')->where('id', $id)->value('name'));

        // Fiesta blocks are what the public site's /fiestas/{slug} shows; the builder could not load or save them before.
        $this->actingAs($admin)->postJson('/resort-guru-blocks-save', ['owner_type' => 'fiesta', 'owner_id' => $id, 'block_type' => 'heading', 'payload' => ['text' => 'Hi', 'level' => 2]])
            ->assertOk()->assertJsonPath('ok', true);
        $this->actingAs($admin)->getJson('/resort-guru-blocks-list?owner_type=fiesta&owner_id=' . $id)
            ->assertOk()->assertJsonCount(1, 'blocks');

        $this->actingAs($admin)->delete('/resort-guru-fiestas-delete?id=' . $id)->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(0, DB::table('rg_fiestas')->count());
        $this->assertSame(0, DB::table('rg_content_blocks')->count());
        $this->actingAs($admin)->get('/resort-guru-fiestas-edit?id=' . $id)->assertNotFound();
    }
}
