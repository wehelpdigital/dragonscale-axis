<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioSwipe;
use App\Models\StudioSwipeCategory;
use App\Models\StudioSwipeSetting;
use App\Services\Studio\StudioSwipeExtension;
use App\Services\Studio\StudioSwipes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Studio > Swipe file (2026-12-16): the posts the admin saved from social
 * sites with the "DS AXIS Swipe File" extension, by category, to look through,
 * search, sort into categories, note, open, and turn into a post of their own
 * (the AI post maker, ?swipe=). The extension's download and key live here too.
 */
class StudioSwipesController extends StudioBaseController
{
    private const PER_PAGE = 30;

    public function index(Request $request)
    {
        $installed = StudioSwipes::installed();
        $uid = $this->uid();
        $setting = $installed ? StudioSwipeSetting::for($uid) : null;

        return view('studio.swipes', [
            'installed' => $installed,
            'routes' => [
                'data' => route('studio-swipes.data'),
                'save' => route('studio-swipes.save'),
                'action' => route('studio-swipes.action'),
                'category' => route('studio-swipes.category'),
                'token' => route('studio-swipes.token'),
                'status' => route('studio-swipes.status'),
                'download' => route('studio-swipes.download'),
                'make' => route('studio-make.index'),
            ],
            'platforms' => StudioSwipes::PLATFORMS,
            'categories' => $installed ? StudioSwipes::categories($uid) : [],
            'colors' => StudioSwipeCategory::COLORS,
            'agent' => $setting ? $setting->toStatus() : null,
            'version' => StudioSwipeExtension::version(),
            'open' => $request->filled('open') ? (int) $request->query('open') : null,
        ]);
    }

    /** ?q, category (an id, "none" or empty), platform, sort (new | old | posted), page. */
    public function data(Request $request)
    {
        if (! StudioSwipes::installed()) {
            return $this->fail('The swipe file is not installed yet (php artisan migrate).');
        }
        $uid = $this->uid();
        $base = StudioSwipe::active()->forUser($uid);

        $query = (clone $base);
        $category = (string) $request->query('category', '');
        if ($category === 'none') {
            $query->whereNull('categoryId');
        } elseif (ctype_digit($category)) {
            $query->where('categoryId', (int) $category);
        }
        $platform = (string) $request->query('platform', '');
        if ($platform !== '' && array_key_exists($platform, StudioSwipes::PLATFORMS)) {
            $query->where('platform', $platform);
        }
        $q = trim((string) $request->query('q', ''));
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($q, 0, 100)) . '%';
            $query->where(fn ($w) => $w->where('text', 'like', $like)->orWhere('title', 'like', $like)
                ->orWhere('authorName', 'like', $like)->orWhere('note', 'like', $like)->orWhere('url', 'like', $like));
        }
        // ?open=<id> on the first page: that save first, whatever the filters
        $openId = (int) $request->query('open', 0);
        if ($openId > 0) {
            $query->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$openId]);
        }
        match ((string) $request->query('sort', 'new')) {
            'old' => $query->orderBy('created_at')->orderBy('id'),
            'posted' => $query->orderByRaw('CASE WHEN postedAt IS NULL THEN 1 ELSE 0 END')->orderByDesc('postedAt')->orderByDesc('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };

        $page = max(1, (int) $request->query('page', 1));
        $total = (clone $query)->count();
        $rows = $query->with('category')->skip(($page - 1) * self::PER_PAGE)->take(self::PER_PAGE)->get();

        return $this->ok([
            'items' => $rows->map->toCard()->values(),
            'total' => $total,
            'page' => $page,
            'more' => $page * self::PER_PAGE < $total,
            'counts' => [
                'all' => (clone $base)->count(),
                'none' => (clone $base)->whereNull('categoryId')->count(),
                'platforms' => (clone $base)->selectRaw('platform, COUNT(*) as n')->groupBy('platform')->pluck('n', 'platform'),
            ],
            'categories' => StudioSwipes::categories($uid),
        ]);
    }

    /** One save changed (id: category, note, title) or a link added by hand (no id: url, title, text, note, category). */
    public function save(Request $request)
    {
        if (! StudioSwipes::installed()) {
            return $this->fail('The swipe file is not installed yet (php artisan migrate).');
        }
        $editing = $request->filled('id');
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'url' => ($editing ? 'nullable' : 'required') . '|string|max:1000|url:http,https',
            'title' => 'nullable|string|max:300',
            'text' => 'nullable|string|max:20000',
            'note' => 'nullable|string|max:5000',
            'categoryId' => 'nullable|integer',
            'newCategory' => 'nullable|string|max:60',
        ], [
            'url.required' => 'Paste the post\'s address.',
            'url.url' => 'That is not a web address (it starts with https://).',
            'note.max' => 'Keep the note under 5,000 letters.',
            'newCategory.max' => 'Keep the category\'s name under 60 letters.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $uid = $this->uid();
        if ($request->filled('categoryId') && ! StudioSwipes::ownCategory($uid, $request->input('categoryId'))) {
            return $this->fail('That category is gone. Reload the page.', 404);
        }
        $category = $request->filled('newCategory') ? StudioSwipes::category($uid, (string) $request->input('newCategory'))
            : StudioSwipes::ownCategory($uid, $request->input('categoryId'));

        if ($editing) {
            $swipe = StudioSwipe::active()->forUser($uid)->where('id', (int) $request->input('id'))->first();
            if (! $swipe) {
                return $this->fail('That save is gone. Reload the page.', 404);
            }
            $swipe->categoryId = $category ? $category->id : null;
            $swipe->note = trim((string) $request->input('note')) !== '' ? trim(str_replace("\r\n", "\n", (string) $request->input('note'))) : null;
            if ($request->has('title')) {
                $swipe->title = trim((string) $request->input('title')) !== '' ? trim((string) $request->input('title')) : null;
            }
            $swipe->save();
            $swipe->load('category');

            return $this->ok(['item' => $swipe->toCard(), 'categories' => StudioSwipes::categories($uid)], 'Saved');
        }

        $url = (string) $request->input('url');
        [$swipe, $before] = StudioSwipes::save($uid, [
            'platform' => self::platformOf($url),
            'url' => $url,
            'title' => $request->input('title'),
            'text' => $request->input('text'),
            'note' => $request->input('note'),
            'mediaType' => 'link',
            'categoryId' => $category ? $category->id : null,
        ], null, 'page');
        $swipe->load('category');

        return $this->ok(['item' => $swipe->toCard(), 'updated' => $before, 'categories' => StudioSwipes::categories($uid)],
            $before ? 'You had saved that one already; it is updated.' : 'Added to your swipe file');
    }

    /** {action: delete | move, ids[], categoryId (move; empty: no category)} */
    public function action(Request $request)
    {
        if (! StudioSwipes::installed()) {
            return $this->fail('The swipe file is not installed yet (php artisan migrate).');
        }
        $v = Validator::make($request->all(), [
            'action' => 'required|in:delete,move',
            'ids' => 'required|array|min:1|max:500',
            'ids.*' => 'integer',
            'categoryId' => 'nullable|integer',
        ], ['ids.required' => 'Pick at least one save.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $uid = $this->uid();
        $rows = StudioSwipe::active()->forUser($uid)->whereIn('id', array_map('intval', (array) $request->input('ids')))->get();
        if ($rows->isEmpty()) {
            return $this->fail('Those saves are gone. Reload the page.', 404);
        }

        if ($request->input('action') === 'delete') {
            $rows->each(fn ($s) => StudioSwipes::remove($s));

            return $this->ok(['ids' => $rows->pluck('id'), 'categories' => StudioSwipes::categories($uid)], $rows->count() === 1 ? 'Removed' : $rows->count() . ' saves removed');
        }

        $category = null;
        if ($request->filled('categoryId') && ! ($category = StudioSwipes::ownCategory($uid, $request->input('categoryId')))) {
            return $this->fail('That category is gone. Reload the page.', 404);
        }
        StudioSwipe::whereIn('id', $rows->pluck('id'))->update(['categoryId' => $category ? $category->id : null, 'updated_at' => StudioSwipes::now()]);

        return $this->ok(['ids' => $rows->pluck('id'), 'categories' => StudioSwipes::categories($uid)],
            ($rows->count() === 1 ? 'Moved' : $rows->count() . ' saves moved') . ' to ' . ($category ? $category->name : 'No category'));
    }

    /** {action: add | rename | color | delete, id, name, color} */
    public function category(Request $request)
    {
        if (! StudioSwipes::installed()) {
            return $this->fail('The swipe file is not installed yet (php artisan migrate).');
        }
        $v = Validator::make($request->all(), [
            'action' => 'required|in:add,rename,color,delete',
            'id' => 'nullable|integer',
            'name' => 'nullable|string|max:60',
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ],['name.max' => 'Keep the name under 60 letters.', 'color.regex' => 'Pick one of the colours.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $uid = $this->uid();
        $action = (string) $request->input('action');
        $name = trim(preg_replace('/\s+/u', ' ', (string) $request->input('name')));

        if ($action === 'add') {
            if ($name === '') {
                return $this->fail('Type the category\'s name.');
            }
            $category = StudioSwipes::category($uid, $name);

            return $this->ok(['category' => $category->toBrief(), 'categories' => StudioSwipes::categories($uid)], 'Category added');
        }
        $category = StudioSwipes::ownCategory($uid, $request->input('id'));
        if (! $category) {
            return $this->fail('That category is gone. Reload the page.', 404);
        }
        if ($action === 'rename') {
            if ($name === '') {
                return $this->fail('Type the category\'s name.');
            }
            $taken = StudioSwipeCategory::active()->forUser($uid)->where('id', '!=', $category->id)->get()
                ->contains(fn ($c) => mb_strtolower($c->name) === mb_strtolower($name));
            if ($taken) {
                return $this->fail('You have a category with that name already.');
            }
            $category->update(['name' => $name]);
        } elseif ($action === 'color') {
            $category->update(['color' => strtolower((string) $request->input('color')) ?: StudioSwipeCategory::COLORS[0]]);
        } else {
            // its saves stay, with no category
            StudioSwipe::active()->forUser($uid)->where('categoryId', $category->id)->update(['categoryId' => null]);
            $category->update(['delete_status' => 'deleted']);

            return $this->ok(['categories' => StudioSwipes::categories($uid)], 'Category removed; its saves are under "No category" now');
        }

        return $this->ok(['category' => $category->toBrief(), 'categories' => StudioSwipes::categories($uid)], 'Saved');
    }

    public function token()
    {
        if (! StudioSwipes::installed()) {
            return $this->fail('The swipe file is not installed yet (php artisan migrate).');
        }
        $token = StudioSwipeSetting::for($this->uid())->issueAgentToken();

        return $this->ok(['token' => $token], 'New key made. Paste it into the extension; an older key no longer works.');
    }

    public function status()
    {
        if (! StudioSwipes::installed()) {
            return $this->fail('The swipe file is not installed yet (php artisan migrate).');
        }

        return $this->ok(['agent' => StudioSwipeSetting::for($this->uid())->toStatus(), 'version' => StudioSwipeExtension::version()]);
    }

    public function download()
    {
        try {
            $path = StudioSwipeExtension::zip(url('/'));
        } catch (\RuntimeException $e) {
            return redirect()->route('studio-swipes.index')->with('error', $e->getMessage());
        }

        return response()->download($path, StudioSwipeExtension::FOLDER_IN_ZIP . '-' . StudioSwipeExtension::version() . '.zip')->deleteFileAfterSend(true);
    }

    /** The site a pasted address is from. */
    public static function platformOf(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $map = [
            'facebook' => '/(^|\.)(facebook\.com|fb\.watch)$/',
            'instagram' => '/(^|\.)instagram\.com$/',
            'linkedin' => '/(^|\.)linkedin\.com$/',
            'x' => '/(^|\.)(x\.com|twitter\.com)$/',
            'tiktok' => '/(^|\.)tiktok\.com$/',
            'youtube' => '/(^|\.)(youtube\.com|youtu\.be)$/',
            'reddit' => '/(^|\.)(reddit\.com|redd\.it)$/',
            'pinterest' => '/(^|\.)(pinterest\.[a-z.]+|pin\.it)$/',
            'threads' => '/(^|\.)threads\.(net|com)$/',
        ];
        foreach ($map as $platform => $re) {
            if (preg_match($re, $host)) {
                return $platform;
            }
        }

        return 'web';
    }
}
