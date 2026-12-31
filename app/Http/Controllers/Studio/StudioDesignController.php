<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Models\StudioProject;
use App\Services\Studio\StudioAi;
use App\Services\Studio\StudioStorage;
use App\Services\Studio\StudioText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * The Post designer: one branded still image (a feed post, a story, a link
 * image, a thumbnail) made from templates that take the company's colours,
 * fonts and logo. Everything is drawn in the browser
 * (public/studio-app/js/studio-design.js); a design is a studio_projects row
 * with kind = design and its layers in `timeline`.
 */
class StudioDesignController extends StudioBaseController
{
    public function index(Request $request)
    {
        if (! $this->installed() || ! Schema::hasColumn('studio_projects', 'kind')) {
            return view('studio.not-installed');
        }
        // ?embed=1 (2026-12-09): inside the AI post maker's Design step; the maker hands the design in (no project).
        // Since 2026-12-14 it fills the maker's whole window, with the designer's full top bar (Back to Pick / Next).
        $embed = $request->boolean('embed');
        $project = ! $embed && $request->filled('id') ? $this->ownProject($request->query('id')) : null;
        if (! $embed && $request->filled('id') && ! $project) {
            return redirect()->route('studio.index')->with('error', 'That design was not found.');
        }
        if ($project && ! $project->isDesign()) {
            return redirect()->route('studio-editor.index', ['id' => $project->id]);
        }
        if ($project) {
            $project->forceFill(['lastOpenedAt' => now('Asia/Manila')])->saveQuietly();
        }

        $brands = StudioBrand::active()->visibleTo($this->uid())->ordered()->with('theme')->get()->map(fn (StudioBrand $b) => [
            'id' => $b->id,
            'name' => $b->name,
            'website' => $b->website ? preg_replace('#^https?://(www\.)?#', '', rtrim($b->website, '/')) : '',
            'hashtags' => (string) $b->defaultHashtags,
            'themeId' => $b->themeId,
            'logoUrl' => $b->logoUrl(),
            'initials' => $b->initials(),
        ])->values();
        $photos = StudioMedia::active()->forUser($this->uid())->where('status', 'ready')->where('kind', 'image')
            ->orderByDesc('id')->limit(120)->get();
        // and the photos the design itself uses, however old (a Post library photo, say)
        $used = array_diff($project ? StudioPostsController::docMedia($project->timelineArray()) : [], $photos->pluck('id')->all());
        if ($used) {
            $photos = $photos->concat(StudioMedia::active()->forUser($this->uid())->where('status', 'ready')->where('kind', 'image')->whereIn('id', $used)->get());
        }
        $photos = $photos->map->toLibrary()->values();
        $offer = StudioAi::offer();

        $config = array_merge($this->vendor(), [
            'project' => $project ? [
                'id' => $project->id,
                'name' => $project->name,
                'sizeKey' => $project->presetKey,
                'width' => $project->width,
                'height' => $project->height,
                'brandId' => $project->brandId,
                'themeId' => $project->themeId,
                'doc' => $project->timelineArray() ?: null,
            ] : null,
            'preBrand' => $request->filled('brand') ? (int) $request->query('brand') : null,
            'brands' => $brands,
            'themes' => $this->themes()->map->toEditor()->values(),
            'sizes' => config('studio.design_sizes'),
            'fonts' => config('studio.fonts'),
            'photos' => $photos,
            'routes' => $this->routes() + [
                'designCreate' => route('studio-design.create'),
                'designSave' => route('studio-design.save'),
                'design' => route('studio-design.index'),
            ],
            'ai' => ['image' => $offer['image'], 'text' => StudioText::available()],
            'embed' => $embed,
        ]);
        // ?back=/studio-posts-item?id=5 (2026-12-14): the designer's Back returns where it was opened from
        $back = $embed ? null : self::safeBack($request->query('back'));
        $config['back'] = $back;
        $config['backLabel'] = $back ? self::backLabel($back) : null;
        // ?size=story (2026-12-14): the Scheduler opens a design in a platform's size; the page switches to it
        // as the Size list does (undoable, saved). Only a known size key, only for a design that is open.
        $size = $request->query('size');
        $config['openSize'] = $project && ! $embed && is_string($size) && array_key_exists($size, (array) config('studio.design_sizes')) ? $size : null;

        return view('studio.design', ['project' => $project, 'config' => $config, 'embed' => $embed]);
    }

    /**
     * A `back` address the designer may go to: only a path on this site
     * ("/studio-posts-item?id=5#file-9"), never another site ("//x.com",
     * "/\x.com", "https://..."), no spaces or control characters. Null otherwise.
     */
    public static function safeBack($raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 600 || $raw[0] !== '/' || str_starts_with($raw, '//') || str_contains($raw, '\\')) {
            return null;
        }
        if (preg_match('/[\s\x00-\x1F\x7F]/', $raw) || preg_match('/%(0[0-9a-f]|1[0-9a-f]|2f|5c|7f)/i', $raw)) {
            return null;
        }
        $parts = parse_url($raw);
        if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || ! isset($parts['path'])) {
            return null;
        }

        return $raw;
    }

    /** What the Back button says for where it goes. */
    public static function backLabel(string $back): string
    {
        $path = strtolower((string) parse_url($back, PHP_URL_PATH));

        return match (true) {
            $path === '/studio-posts-item' => 'Back to the post',
            $path === '/studio-posts' => 'Back to the Post library',
            $path === '/studio-scheduler' => 'Back to the Scheduler',
            $path === '/studio-exports' => 'Back to Exports',
            $path === '/studio-media-library' => 'Back to the Media library',
            $path === '/studio-create' => 'Back to Studio',
            default => 'Back',
        };
    }

    /** {name?, sizeKey, brandId?, doc (JSON)} → a new design; answers with its address. */
    public function create(Request $request)
    {
        $v = Validator::make($request->all(), [
            'name' => 'nullable|string|max:150',
            'sizeKey' => 'required|string|max:30',
            'brandId' => 'nullable|integer',
            'doc' => 'nullable|string',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $size = config('studio.design_sizes.' . $request->input('sizeKey'));
        if (! $size) {
            return $this->fail('Pick one of the sizes.');
        }
        $brand = $request->filled('brandId') ? StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('brandId')) : null;
        $doc = $this->readDoc($request->input('doc'));
        if ($request->filled('doc') && $doc === null) {
            return $this->fail('The design could not be read.');
        }
        $project = StudioProject::create([
            'usersId' => $this->uid(),
            'kind' => 'design',
            'brandId' => $brand?->id,
            'themeId' => $brand?->themeId,
            'name' => mb_substr(trim((string) $request->input('name')) ?: (($brand ? $brand->name . ' ' : '') . $size['label'] . ' ' . now('Asia/Manila')->format('M j')), 0, 150),
            'presetKey' => $request->input('sizeKey'),
            'width' => $size['width'],
            'height' => $size['height'],
            'fps' => 30,
            'timeline' => $doc ? json_encode($doc) : null,
            'durationMs' => 0,
            'delete_status' => 'active',
        ]);

        return $this->ok(['id' => $project->id, 'url' => $project->openUrl()], 'Design created');
    }

    public function save(Request $request)
    {
        $project = $this->ownProject($request->input('id'));
        if (! $project || ! $project->isDesign()) {
            return $this->fail('Design not found.', 404);
        }
        $v = Validator::make($request->all(), [
            'name' => 'required|string|max:150',
            'sizeKey' => 'required|string|max:30',
            'brandId' => 'nullable|integer',
            'themeId' => 'nullable|integer',
            'doc' => 'required|string',
        ], ['name.required' => 'The design needs a name.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $size = config('studio.design_sizes.' . $request->input('sizeKey'));
        if (! $size) {
            return $this->fail('Pick one of the sizes.');
        }
        $doc = $this->readDoc($request->input('doc'));
        if ($doc === null) {
            return $this->fail('The design could not be read.');
        }
        $fields = [
            'name' => trim((string) $request->input('name')),
            'presetKey' => $request->input('sizeKey'),
            'width' => $size['width'],
            'height' => $size['height'],
            'brandId' => $request->filled('brandId') ? (int) $request->input('brandId') : null,
            'themeId' => $request->filled('themeId') ? (int) $request->input('themeId') : null,
            'timeline' => json_encode($doc),
        ];
        if ($thumb = StudioStorage::putDataUrl($this->uid(), $request->input('thumb'), 'thumbs')) {
            StudioStorage::delete($project->thumbPath);
            $fields['thumbPath'] = $thumb;
        }
        $project->update($fields);

        return $this->ok(['savedAt' => now('Asia/Manila')->format('g:i:s A')], 'Saved');
    }

    /** The design's JSON ({layers: [...]}), or null when it is not one. */
    private function readDoc($raw): ?array
    {
        if (! is_string($raw) || $raw === '' || strlen($raw) > StudioProject::MAX_TIMELINE_BYTES) {
            return null;
        }
        $doc = json_decode($raw, true);

        return is_array($doc) && isset($doc['layers']) && is_array($doc['layers']) ? $doc : null;
    }
}
