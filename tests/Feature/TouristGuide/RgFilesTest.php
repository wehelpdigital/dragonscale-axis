<?php

namespace Tests\Feature\TouristGuide;

use App\Support\RgDb;
use App\Support\RgFiles;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** Resort Guru uploads (App\Support\RgFiles): one copy, in the site's bucket when it is set, else the site's folder. */
class RgFilesTest extends TouristGuideTestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('rg_media', function (Blueprint $t) {
            $t->id();
            $t->string('filename')->nullable();
            $t->string('path', 500)->unique();
            $t->string('mime')->nullable();
            $t->unsignedBigInteger('size_bytes')->default(0);
            $t->string('kind')->nullable();
            $t->integer('width')->nullable();
            $t->integer('height')->nullable();
            $t->text('alt')->nullable();
            $t->text('caption')->nullable();
            $t->string('source')->nullable();
            $t->string('credit')->nullable();
            $t->string('source_url')->nullable();
            $t->longText('meta_json')->nullable();
            $t->timestamps();
        });
        $this->root = sys_get_temp_dir() . '/rgfiles-' . bin2hex(random_bytes(4));
        config(['services.resort_guru.frontend_storage_path' => $this->root, 'services.resort_guru.bucket_config' => null,
            'services.resort_guru.bucket' => []]);
        RgFiles::reset();
    }

    protected function tearDown(): void
    {
        RgFiles::reset();
        if (is_dir($this->root)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            rmdir($this->root);
        }
        parent::tearDown();
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->image('Beach Day (1).JPG', 64, 48);
    }

    private function useBucket(): void
    {
        config(['services.resort_guru.bucket_config' => json_encode([[
            'disk' => 'public', 'is_default' => true, 'access_key_id' => 'key', 'access_key_secret' => 'secret',
            'bucket' => 'fls-test', 'default_region' => 'auto', 'endpoint' => 'https://r2.example.test', 'url' => 'https://fls-test.example.test',
            'use_path_style_endpoint' => false,
        ]])]);
        RgFiles::reset();
        Storage::fake(RgFiles::BUCKET_DISK);
    }

    public function test_without_a_bucket_uploads_go_to_the_sites_folder(): void
    {
        $this->assertFalse(RgFiles::usesBucket());
        $res = $this->actingAs($this->admin())->post(route('resort-guru-media.upload'), ['file' => $this->photo()]);
        $res->assertOk()->assertJsonPath('ok', true);
        $path = $res->json('path');
        $this->assertStringStartsWith('rg-media/uploads/', $path);
        $this->assertFileExists($this->root . '/' . $path);
        $row = RgDb::table('rg_media')->where('path', $path)->first();
        $this->assertSame(64, (int) $row->width);
        $this->assertNull($row->meta_json);
        $this->assertStringEndsWith('/storage/' . $path, $res->json('url'));
    }

    public function test_with_the_sites_bucket_uploads_go_there_only_and_are_marked(): void
    {
        $this->useBucket();
        $this->assertTrue(RgFiles::usesBucket());
        $res = $this->actingAs($this->admin())->post(route('resort-guru-blocks.upload-media'), ['file' => $this->photo()]);
        $res->assertOk();
        $path = $res->json('path');
        $this->assertSame('/storage/' . $path, $res->json('url'));
        Storage::disk(RgFiles::BUCKET_DISK)->assertExists($path);
        $this->assertDirectoryDoesNotExist($this->root);
        $row = RgDb::table('rg_media')->where('path', $path)->first();
        $this->assertSame(['disk' => 'bucket'], json_decode($row->meta_json, true));
        $this->assertSame('builder-upload', $row->source);
    }

    public function test_deleting_a_bucket_photo_removes_the_file_but_library_files_stay(): void
    {
        $this->useBucket();
        $up = $this->actingAs($this->admin())->post(route('resort-guru-media.upload'), ['file' => $this->photo()])->json();
        Storage::disk(RgFiles::BUCKET_DISK)->assertExists($up['path']);
        $this->actingAs($this->admin())->post(route('resort-guru-media.delete'), ['id' => $up['id']])->assertOk();
        Storage::disk(RgFiles::BUCKET_DISK)->assertMissing($up['path']);
        $this->assertFalse(RgDb::table('rg_media')->where('id', $up['id'])->exists());

        // a library row (no bucket mark) never deletes a file
        Storage::disk(RgFiles::BUCKET_DISK)->put('rg-media/spots/old.jpg', 'x');
        $id = RgDb::table('rg_media')->insertGetId(['filename' => 'old.jpg', 'path' => 'rg-media/spots/old.jpg', 'size_bytes' => 1, 'kind' => 'image']);
        $this->actingAs($this->admin())->post(route('resort-guru-media.delete'), ['id' => $id])->assertOk();
        Storage::disk(RgFiles::BUCKET_DISK)->assertExists('rg-media/spots/old.jpg');
    }

    public function test_bucket_config_reads_the_cloud_disk_json_and_the_keys_override_it(): void
    {
        $this->useBucket();
        $cfg = RgFiles::bucketConfig();
        $this->assertSame(['s3', 'fls-test', 'https://r2.example.test', 'https://fls-test.example.test'], [$cfg['driver'], $cfg['bucket'], $cfg['endpoint'], $cfg['url']]);
        config(['services.resort_guru.bucket' => ['name' => 'other', 'url' => 'https://cdn.example.test']]);
        $this->assertSame(['other', 'https://cdn.example.test', 'key'], [RgFiles::bucketConfig()['bucket'], RgFiles::bucketConfig()['url'], RgFiles::bucketConfig()['key']]);
        config(['services.resort_guru.bucket_config' => 'not json', 'services.resort_guru.bucket' => []]);
        $this->assertNull(RgFiles::bucketConfig());
        $this->assertMatchesRegularExpression('~^beach-day-1-[0-9a-f]{6}\.jpg$~', RgFiles::safeName('Beach Day (1).JPG'));
    }
}
