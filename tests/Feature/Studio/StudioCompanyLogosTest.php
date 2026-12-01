<?php

namespace Tests\Feature\Studio;

use App\Models\StudioBrand;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The companies' logos on Studio > Settings and the Studio's first page: the
 * uploaded logo, else the theme's mark, else readable initials; and the
 * company form's logo upload, replacement and removal.
 */
class StudioCompanyLogosTest extends StudioTestCase
{
    public function test_a_company_without_an_uploaded_logo_shows_its_themes_mark_whole(): void
    {
        $page = $this->actingAs($this->admin())->get(route('studio-settings.index'))->assertOk();
        foreach (['anee.io' => 'anee-mark.png', 'John Tugare' => 'jt-plane.png', 'Dragon Scale Games' => 'dsg-mark.png'] as $name => $mark) {
            $page->assertSee('<img src="' . asset('studio-app/brands/' . $mark) . '" alt="' . $name . ' logo"', false);
        }
        // not cropped to a square: the tile keeps the whole picture
        $this->assertStringContainsString('object-fit: contain', file_get_contents(public_path('studio-app/css/studio.css')));

        $this->actingAs($this->admin())->get(route('studio.index'))->assertOk()->assertSee('alt="Dragon Scale Games logo"', false);
    }

    public function test_initials_stand_in_only_without_any_logo_and_can_be_read(): void
    {
        $this->assertSame('A', $this->brand('aneeio')->initials(), 'anee.io is one word, not "AI"');
        $this->assertSame('JT', $this->brand('johntugare')->initials());

        // John Tugare's theme is sun yellow: dark letters on it, white on a dark colour
        $this->assertSame('#141629', $this->brand('johntugare')->tileColors()['ink']);
        $this->assertSame('#ffffff', $this->brand('dragonscalegames')->tileColors()['ink']);

        $plain = StudioBrand::create(['brandKey' => 'acme', 'name' => 'Acme Farms', 'sortOrder' => 9, 'delete_status' => 'active']);
        $this->assertNull($plain->iconUrl());
        $this->actingAs($this->admin())->get(route('studio-settings.index'))->assertOk()
            ->assertSee('style="background: #556ee6; color: #ffffff">AF</div>', false);
    }

    public function test_an_uploaded_logo_replaces_the_mark_and_can_be_removed(): void
    {
        $brand = $this->brand('dragonscalegames');
        $save = fn (array $extra) => $this->actingAs($this->admin())->post(route('studio-settings.brand'), [
            'id' => $brand->id, 'action' => 'save', 'name' => 'Dragon Scale Games', 'themeId' => $brand->themeId,
        ] + $extra, ['Accept' => 'application/json']);

        $save(['logo' => UploadedFile::fake()->image('dsg.png', 512, 512)])->assertOk();
        $first = $brand->fresh()->logoPath;
        $this->assertStringStartsWith('studio/', $first);
        Storage::disk('public')->assertExists($first);
        $this->assertSame(route('studio-asset', ['p' => $first]), $brand->fresh()->iconUrl());
        $this->actingAs($this->admin())->get(route('studio-asset', ['p' => $first]))->assertOk()->assertHeader('Content-Type', 'image/png');

        // a new logo replaces the old file
        $save(['logo' => UploadedFile::fake()->image('dsg2.png', 256, 256)])->assertOk();
        $second = $brand->fresh()->logoPath;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);

        // saving without a file keeps it
        $save([])->assertOk();
        $this->assertSame($second, $brand->fresh()->logoPath);

        // removed: the theme's mark stands in again
        $save(['removeLogo' => 1])->assertOk();
        $this->assertNull($brand->fresh()->logoPath);
        Storage::disk('public')->assertMissing($second);
        $this->assertSame(asset('studio-app/brands/dsg-mark.png'), $brand->fresh()->iconUrl());
    }

    public function test_a_logo_the_server_cannot_take_says_what_it_needs(): void
    {
        $this->actingAs($this->admin())->post(route('studio-settings.brand'), [
            'id' => $this->brand()->id, 'action' => 'save', 'name' => 'anee.io',
            'logo' => UploadedFile::fake()->create('logo.svg', 4, 'image/svg+xml'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('message', 'The logo must be a PNG, JPG or WebP picture.');

        // the page turns SVGs and big pictures into a PNG before sending them
        $this->actingAs($this->admin())->get(route('studio-settings.index'))->assertOk()
            ->assertSee('async function logoForUpload(file)', false)->assertSee('name="removeLogo"', false);
    }
}
