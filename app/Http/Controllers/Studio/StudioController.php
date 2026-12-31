<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioProject;
use App\Services\Studio\StudioAi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Studio home: start something (record, upload, AI), the projects being
 * edited, the library, what is scheduled next. Also makes projects.
 */
class StudioController extends StudioBaseController
{
    public function index()
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $uid = $this->uid();
        $projects = StudioProject::active()->forUser($uid)->orderByDesc('updated_at')->limit(24)->with('lastExport')->get();
        $counts = StudioMedia::active()->forUser($uid)->where('status', 'ready')->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind');
        $upcoming = StudioPost::active()->forUser($uid)->whereIn('status', ['scheduled', 'publishing'])->orderBy('scheduledAt')->with(['brand', 'targets', 'media'])->limit(6)->get();

        return view('studio.index', [
            'projects' => $projects,
            'counts' => $counts,
            'upcoming' => $upcoming,
            'brands' => $this->brands(),
            'presets' => config('studio.presets'),
            'ai' => StudioAi::offer(),
            'routes' => $this->routes(),
            'vendor' => $this->vendor(),
        ]);
    }

    /** The library, newest first: ?kind=video|image|audio, ?source=, ?q=, ?per= */
    public function library(Request $request)
    {
        $q = StudioMedia::active()->forUser($this->uid())->whereIn('status', ['ready', 'generating']);
        if (in_array($request->input('kind'), StudioMedia::KINDS, true)) {
            $q->where('kind', $request->input('kind'));
        }
        if (array_key_exists((string) $request->input('source'), StudioMedia::SOURCES)) {
            $q->where('source', $request->input('source'));
        }
        if ($request->filled('q')) {
            $q->where('name', 'like', '%' . str_replace(['%', '_'], ['\%', '\_'], mb_substr((string) $request->input('q'), 0, 80)) . '%');
        }
        $per = max(1, min(300, (int) $request->input('per', 60)));
        $rows = $q->orderByDesc('id')->limit($per)->get();

        return $this->ok($rows->map->toLibrary()->values());
    }

    /**
     * A new project (optionally starting with a library file), or a file
     * added to the end of an existing project's main track. Answers with the
     * editor's address.
     */
    public function createProject(Request $request)
    {
        $v = Validator::make($request->all(), [
            'name' => 'nullable|string|max:150',
            'presetKey' => 'nullable|string|max:30',
            'brandId' => 'nullable|integer',
            'mediaId' => 'nullable|integer',
            'projectId' => 'nullable|integer',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $media = $request->filled('mediaId') ? $this->ownMedia($request->input('mediaId')) : null;
        if ($request->filled('mediaId') && (! $media || $media->status !== 'ready')) {
            return $this->fail('That file is not in your library (or is not ready yet).', 404);
        }

        if ($request->filled('projectId')) {
            $project = $this->ownProject($request->input('projectId'));
            if (! $project) {
                return $this->fail('Project not found.', 404);
            }
            if ($media) {
                $timeline = $project->timelineArray() ?: self::blankTimeline($project);
                $this->appendMedia($timeline, $media);
                $project->forceFill(['timeline' => json_encode($timeline)])->save();
            }

            return $this->ok(['id' => $project->id, 'url' => route('studio-editor.index', ['id' => $project->id])]);
        }

        $presets = (array) config('studio.presets');
        $key = array_key_exists((string) $request->input('presetKey'), $presets) ? (string) $request->input('presetKey') : 'tiktok';
        $preset = $presets[$key];
        $brand = $request->filled('brandId') ? StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('brandId')) : null;
        $name = trim((string) $request->input('name')) ?: ($media ? pathinfo($media->name, PATHINFO_FILENAME) : $preset['label'] . ' video ' . now('Asia/Manila')->format('M j'));

        $project = new StudioProject([
            'usersId' => $this->uid(),
            'brandId' => $brand?->id,
            'themeId' => $brand?->themeId,
            'name' => mb_substr($name, 0, 150),
            'presetKey' => $key,
            'width' => $preset['width'],
            'height' => $preset['height'],
            'fps' => 30,
            'maxSeconds' => $preset['maxSeconds'],
            'delete_status' => 'active',
        ]);
        $timeline = self::blankTimeline($project);
        if ($media) {
            $this->appendMedia($timeline, $media);
        }
        $project->timeline = json_encode($timeline);
        $project->durationMs = $media && $media->kind === 'video' ? (int) $media->durationMs : 0;
        $project->thumbPath = null;
        $project->save();

        return $this->ok(['id' => $project->id, 'url' => route('studio-editor.index', ['id' => $project->id])], 'Project created');
    }

    /** rename | duplicate | delete */
    public function projectAction(Request $request)
    {
        $project = $this->ownProject($request->input('id'));
        if (! $project) {
            return $this->fail('Project not found.', 404);
        }
        $action = (string) $request->input('action');
        if ($action === 'rename') {
            $name = trim((string) $request->input('name'));
            if ($name === '' || mb_strlen($name) > 150) {
                return $this->fail('Give the project a name of up to 150 characters.');
            }
            $project->update(['name' => $name]);

            return $this->ok(null, 'Renamed');
        }
        if ($action === 'duplicate') {
            $copy = $project->replicate(['lastExportId', 'lastOpenedAt']);
            $copy->name = mb_substr($project->name . ' (copy)', 0, 150);
            $copy->save();

            return $this->ok(['id' => $copy->id, 'url' => route('studio-editor.index', ['id' => $copy->id])], 'Duplicated');
        }
        if ($action === 'delete') {
            $project->update(['delete_status' => 'deleted']);

            return $this->ok(null, 'Project deleted');
        }

        return $this->fail('Unknown action.');
    }

    public function record(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $project = $request->filled('project') ? $this->ownProject($request->input('project')) : null;

        return view('studio.record', [
            'config' => array_merge($this->vendor(), [
                'presets' => config('studio.presets'),
                'routes' => $this->routes(),
                'defaultPreset' => $project ? $project->presetKey : (string) $request->input('preset', 'tiktok'),
                'projectId' => $project?->id,
                'brandId' => $request->filled('brand') ? (int) $request->input('brand') : $project?->brandId,
            ]),
            'project' => $project,
        ]);
    }

    // ------------------------------------------------------------------

    public static function blankTimeline(StudioProject $p): array
    {
        return [
            'version' => 1,
            'width' => $p->width,
            'height' => $p->height,
            'fps' => $p->fps ?: 30,
            'background' => '#000000',
            'themeId' => $p->themeId,
            'masterVolume' => 1,
            'tracks' => [
                ['id' => 't_text', 'type' => 'overlay', 'name' => 'Text', 'items' => []],
                ['id' => 't_over', 'type' => 'overlay', 'name' => 'Overlay', 'items' => []],
                ['id' => 't_main', 'type' => 'main', 'name' => 'Main video', 'items' => []],
                ['id' => 't_music', 'type' => 'audio', 'name' => 'Music', 'items' => []],
                ['id' => 't_voice', 'type' => 'audio', 'name' => 'Voice & sounds', 'items' => []],
            ],
        ];
    }

    /** The file at the end of the main track (pictures 5 s), or under it for audio. */
    private function appendMedia(array &$timeline, StudioMedia $m): void
    {
        $id = 'i' . bin2hex(random_bytes(5));
        $len = $m->durationMs ? $m->durationMs / 1000 : 5;
        foreach ($timeline['tracks'] as &$track) {
            if ($m->kind === 'audio' && $track['type'] === 'audio') {
                $track['items'][] = ['id' => $id, 'type' => 'audio', 'mediaId' => $m->id, 'start' => 0, 'in' => 0, 'out' => $len, 'speed' => 1, 'volume' => 1];

                return;
            }
            if ($m->kind !== 'audio' && $track['type'] === 'main') {
                $start = 0;
                foreach ($track['items'] as $it) {
                    $start += (($it['out'] ?? 0) - ($it['in'] ?? 0)) / (($it['speed'] ?? 1) ?: 1);
                }
                $track['items'][] = ['id' => $id, 'type' => $m->kind, 'mediaId' => $m->id, 'start' => $start, 'in' => 0, 'out' => $m->kind === 'video' ? $len : 5,
                    'speed' => 1, 'volume' => 1, 'fit' => 'cover', 'zoom' => 1, 'panX' => 0.5, 'panY' => 0.5];

                return;
            }
        }
    }
}
