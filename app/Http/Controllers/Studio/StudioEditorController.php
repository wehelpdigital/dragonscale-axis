<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioMedia;
use App\Models\StudioProject;
use App\Services\Studio\StudioAi;
use App\Services\Studio\StudioStorage;
use App\Services\Studio\StudioText;
use App\Services\Studio\StudioTrivia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The editor page (everything happens in the browser: public/studio-app/js) and
 * its autosave.
 */
class StudioEditorController extends StudioBaseController
{
    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $project = $this->ownProject($request->query('id'));
        if (! $project) {
            return redirect()->route('studio.index')->with('error', 'That project was not found.');
        }
        if ($project->isDesign()) {
            return redirect()->to($project->openUrl());
        }
        $project->forceFill(['lastOpenedAt' => now('Asia/Manila')])->saveQuietly();

        $timeline = $project->timelineArray();
        $used = [];
        array_walk_recursive($timeline, function ($v, $k) use (&$used) {
            if ($k === 'mediaId' && is_numeric($v)) {
                $used[(int) $v] = true;
            }
        });
        $media = StudioMedia::active()->forUser($this->uid())
            ->where(function ($q) use ($used) {
                $q->whereIn('id', array_keys($used))->orWhere('status', 'ready');
            })
            ->orderByDesc('id')->limit(120 + count($used))->get()
            ->filter(fn ($m) => isset($used[$m->id]) || $m->status === 'ready')
            ->map->toLibrary()->values();

        $themes = $this->themes()->map->toEditor()->values();
        $brandRows = $this->brands();
        $brands = $brandRows->map(fn ($b) => ['id' => $b->id, 'key' => $b->brandKey, 'name' => $b->name, 'themeId' => $b->themeId])->values();
        $offer = StudioAi::offer();

        $config = array_merge($this->vendor(), [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'presetKey' => $project->presetKey,
                'width' => $project->width,
                'height' => $project->height,
                'fps' => $project->fps,
                'maxSeconds' => $project->maxSeconds,
                'themeId' => $project->themeId ?: optional($project->brand)->themeId,
                'brandId' => $project->brandId,
                'timeline' => $timeline ?: null,
            ],
            'brandName' => optional($project->brand)->name,
            'media' => $media,
            'themes' => $themes,
            'brands' => $brands,
            // ready-made trivia cards per company, for the Trivia tab (database/data/studio-trivia)
            'trivia' => StudioTrivia::forEditor($brandRows),
            'presets' => config('studio.presets'),
            'fonts' => config('studio.fonts'),
            'routes' => $this->routes(),
            'ai' => [
                'image' => $offer['image'],
                'video' => $offer['video'],
                'text' => StudioText::available(),
                'seconds' => config('studio.ai.video_seconds'),
                'resolutions' => config('studio.ai.video_resolutions'),
            ],
            'startTab' => $request->query('tab'),
        ]);

        return view('studio.editor', ['project' => $project, 'config' => $config]);
    }

    public function save(Request $request)
    {
        $project = $this->ownProject($request->input('id'));
        if (! $project) {
            return $this->fail('Project not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'name' => 'required|string|max:150',
            'presetKey' => 'nullable|string|max:30',
            'width' => 'required|integer|min:240|max:3840',
            'height' => 'required|integer|min:240|max:3840',
            'fps' => 'required|integer|in:24,25,30,60',
            'maxSeconds' => 'nullable|integer|min:1|max:43200',
            'themeId' => 'nullable|integer',
            'brandId' => 'nullable|integer',
            'durationMs' => 'required|integer|min:0|max:86400000',
            'timeline' => 'required|string',
        ], ['name.required' => 'The project needs a name.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $raw = (string) $request->input('timeline');
        if (strlen($raw) > StudioProject::MAX_TIMELINE_BYTES) {
            return $this->fail('This timeline is too big to save.');
        }
        $timeline = json_decode($raw, true);
        if (! is_array($timeline) || ! isset($timeline['tracks']) || ! is_array($timeline['tracks'])) {
            return $this->fail('The timeline could not be read.');
        }

        $preset = (string) $request->input('presetKey');
        $fields = [
            'name' => trim((string) $request->input('name')),
            'presetKey' => array_key_exists($preset, (array) config('studio.presets')) || $preset === 'custom' ? $preset : $project->presetKey,
            'width' => (int) $request->input('width'),
            'height' => (int) $request->input('height'),
            'fps' => (int) $request->input('fps'),
            'maxSeconds' => $request->filled('maxSeconds') ? (int) $request->input('maxSeconds') : null,
            'themeId' => $request->filled('themeId') ? (int) $request->input('themeId') : null,
            'brandId' => $request->filled('brandId') ? (int) $request->input('brandId') : null,
            'durationMs' => (int) $request->input('durationMs'),
            'timeline' => json_encode($timeline),
        ];
        if ($thumb = StudioStorage::putDataUrl($this->uid(), $request->input('thumb'), 'thumbs')) {
            $old = $project->thumbPath;
            $fields['thumbPath'] = $thumb;
            StudioStorage::delete($old);
        }
        $project->update($fields);

        return $this->ok(['savedAt' => now('Asia/Manila')->format('g:i:s A')], 'Saved');
    }
}
