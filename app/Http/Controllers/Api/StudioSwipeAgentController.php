<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudioSwipe;
use App\Models\StudioSwipeSetting;
use App\Models\User;
use App\Services\Studio\StudioSwipes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The "DS AXIS Swipe File" Chrome extension (2026-12-16): the Save button on
 * each post (and its right-click menu, Alt+Shift+S and its toolbar button)
 * sends the post here with a screenshot of it, into the admin's swipe file.
 *
 *   GET  /ping        who the key belongs to, the categories, how many saves
 *   GET  /categories  the categories (with counts)
 *   POST /categories  {name}: a new category (or the one with that name)
 *   POST /check       {urls[]}: which of these posts are saved already
 *   POST /save        the post (multipart: the fields and "shot", the screenshot)
 *
 * Every answer: {success, data} or {success: false, error: {code, message}}.
 */
class StudioSwipeAgentController extends Controller
{
    private function setting(Request $request): StudioSwipeSetting
    {
        return $request->attributes->get('studioSwipeSetting');
    }

    private function uid(Request $request): int
    {
        return (int) $this->setting($request)->usersId;
    }

    private function ok($data, ?string $message = null)
    {
        return response()->json(array_filter(['success' => true, 'data' => $data, 'message' => $message], fn ($v) => $v !== null));
    }

    private function fail(string $message, string $code = 'invalid', int $status = 422)
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }

    public function ping(Request $request)
    {
        $uid = $this->uid($request);
        $user = User::find($uid);

        return $this->ok([
            'account' => $user ? $user->name : 'your account',
            'categories' => StudioSwipes::categories($uid),
            'count' => StudioSwipe::active()->forUser($uid)->count(),
            'pageUrl' => route('studio-swipes.index'),
        ]);
    }

    public function categories(Request $request)
    {
        return $this->ok(['categories' => StudioSwipes::categories($this->uid($request))]);
    }

    public function addCategory(Request $request)
    {
        $v = Validator::make($request->all(), ['name' => 'required|string|max:60'], [
            'name.required' => 'Type the category\'s name.',
            'name.max' => 'Keep the name under 60 letters.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $uid = $this->uid($request);
        $category = StudioSwipes::category($uid, (string) $request->input('name'));

        return $this->ok(['category' => $category->toBrief(), 'categories' => StudioSwipes::categories($uid)]);
    }

    public function check(Request $request)
    {
        $v = Validator::make($request->all(), ['urls' => 'required|array|max:60', 'urls.*' => 'nullable|string|max:3000']);
        if ($v->fails()) {
            return $this->fail('Send the addresses as a list (at most 60).');
        }

        return $this->ok(['saved' => (object) StudioSwipes::savedOf($this->uid($request), (array) $request->input('urls'))]);
    }

    public function save(Request $request)
    {
        // the figures come as JSON text in a multipart request
        $stats = $request->input('stats');
        if (is_string($stats)) {
            $stats = json_decode($stats, true);
        }
        $v = Validator::make($request->all(), [
            'platform' => 'nullable|string|in:' . implode(',', array_keys(StudioSwipes::PLATFORMS)),
            'url' => 'nullable|string|max:3000',
            'pageUrl' => 'nullable|string|max:3000',
            'authorName' => 'nullable|string|max:500',
            'authorUrl' => 'nullable|string|max:3000',
            'title' => 'nullable|string|max:1000',
            'text' => 'nullable|string|max:40000',
            'note' => 'nullable|string|max:5000',
            'mediaType' => 'nullable|string|max:20',
            'mediaUrl' => 'nullable|string|max:4000',
            'postedAt' => 'nullable|max:40',
            'categoryId' => 'nullable|integer',
            'newCategory' => 'nullable|string|max:60',
            'savedFrom' => 'nullable|string|in:' . implode(',', StudioSwipes::FROM),
            'shot' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:' . (int) (StudioSwipes::SHOT_MAX / 1024),
        ], [
            'shot.max' => 'The screenshot is too big.',
            'shot.mimes' => 'The screenshot must be a JPG, PNG or WebP picture.',
            'text.max' => 'The post\'s words are too long to keep.',
            'newCategory.max' => 'Keep the category\'s name under 60 letters.',
            'platform.in' => 'That site is not one the swipe file knows.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $in = $request->only(['platform', 'url', 'pageUrl', 'authorName', 'authorUrl', 'title', 'text', 'mediaType', 'mediaUrl', 'postedAt', 'categoryId', 'newCategory']);
        if ($request->has('note')) {
            $in['note'] = $request->input('note');
        }
        $in['stats'] = is_array($stats) ? $stats : null;
        $shot = $request->hasFile('shot') && $request->file('shot')->isValid() ? (string) file_get_contents($request->file('shot')->getRealPath()) : null;
        if ($shot !== null && @getimagesizefromstring($shot) === false) {
            return $this->fail('The screenshot could not be read as a picture.');
        }
        if (! filled($in['url'] ?? null) && ! filled($in['text'] ?? null) && ! filled($in['title'] ?? null) && $shot === null) {
            return $this->fail('Nothing to save: no address, words or screenshot came with it.');
        }

        $uid = $this->uid($request);
        [$swipe, $before] = StudioSwipes::save($uid, $in, $shot, (string) $request->input('savedFrom', 'button'));
        $category = $swipe->category;

        return $this->ok([
            'id' => (int) $swipe->id,
            'updated' => $before,
            'url' => $swipe->url,
            'category' => $category ? $category->toBrief() : null,
            'categories' => StudioSwipes::categories($uid),
            'openUrl' => route('studio-swipes.index', ['open' => $swipe->id]),
        ], $before ? 'Updated in your swipe file.' : 'Saved to your swipe file.');
    }
}
