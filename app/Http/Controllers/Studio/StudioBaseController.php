<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Models\StudioProject;
use App\Models\StudioTheme;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * What every Studio page shares: the signed-in admin's own rows (media,
 * projects, posts are per admin; the companies, themes and their accounts are
 * shared; since 2026-12-31 each admin's personal account is theirs alone:
 * StudioBrand::visibleTo), the JSON envelope, and the routes the JavaScript calls.
 */
abstract class StudioBaseController extends Controller
{
    protected function uid(): int
    {
        return (int) Auth::id();
    }

    protected function installed(): bool
    {
        return Schema::hasTable('studio_projects') && Schema::hasTable('studio_post_targets');
    }

    protected function ownMedia($id): ?StudioMedia
    {
        return $id ? StudioMedia::active()->forUser($this->uid())->where('id', (int) $id)->first() : null;
    }

    protected function ownProject($id): ?StudioProject
    {
        return $id ? StudioProject::active()->forUser($this->uid())->where('id', (int) $id)->first() : null;
    }

    protected function ok($data = null, string $message = 'Done'): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    protected function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    protected function brands()
    {
        return StudioBrand::active()->visibleTo($this->uid())->ordered()->get();
    }

    protected function themes()
    {
        return StudioTheme::active()->ordered()->get();
    }

    /** Every address the Studio's JavaScript uses. */
    protected function routes(): array
    {
        return [
            'studio' => route('studio.index'),
            'library' => route('studio.library'),
            'record' => route('studio-record.index'),
            'projectCreate' => route('studio-project.create'),
            'save' => route('studio-editor.save'),
            'uploadStart' => route('studio-upload.start'),
            'uploadChunk' => route('studio-upload.chunk'),
            'uploadFinish' => route('studio-upload.finish'),
            'uploadAbort' => route('studio-upload.abort'),
            'aiStart' => route('studio-ai.start'),
            'aiRun' => route('studio-ai.run'),
            'aiStatus' => route('studio-ai.status'),
            'aiText' => route('studio-ai.text'),
            'aiHear' => route('studio-ai.hear'),
            'aiLook' => route('studio-ai.look'),
            'mediaFile' => route('studio-media.file'),
            'musicSearch' => route('studio-music.search'),
            'musicImport' => route('studio-music.import'),
            'mediaAction' => route('studio-media.action'),
            'scheduler' => route('studio-scheduler.index'),
            'exports' => route('studio-exports.index'),
            'mediaLibrary' => route('studio-media-library.index'),
            'settings' => route('studio-settings.index'),
        ];
    }

    protected function vendor(): array
    {
        return [
            'mediabunnyUrl' => asset('studio-app/vendor/mediabunny.min.js'),
            'aacEncoderUrl' => asset('studio-app/vendor/mediabunny-aac-encoder.min.js'),
            // the music pickers' moods, lengths and tempos (studio-music.js)
            'musicOptions' => \App\Services\Studio\StudioMusic::options(),
        ];
    }
}
