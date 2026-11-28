<?php

namespace App\Http\Controllers\Linkedin;

use App\Models\LinkedinPost;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinAi;
use App\Services\Linkedin\LinkedinOfficialApi;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * LinkedIn > Posts: write (with AI help), add pictures, save as a draft,
 * schedule, or publish now. The server publishes scheduled posts itself
 * (linkedin:run), so the computer can be off.
 */
class LinkedinPostsController extends LinkedinController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Posts');
        }
        $settings = $this->settings();

        return view('linkedin.posts', [
            'settings' => $settings,
            'maxLength' => LinkedinPost::MAX_LENGTH,
            'maxImages' => LinkedinPost::MAX_IMAGES,
        ]);
    }

    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The LinkedIn tables are not installed yet.', 503);
        }
        $tab = (string) $request->query('tab', 'upcoming');
        $query = LinkedinPost::active()->forUser($this->userId());
        match ($tab) {
            'drafts' => $query->where('status', 'draft')->orderByDesc('updated_at'),
            'published' => $query->where('status', 'published')->orderByDesc('publishedAt'),
            'failed' => $query->where('status', 'failed')->orderByDesc('updated_at'),
            default => $query->whereIn('status', ['scheduled', 'publishing'])->orderBy('scheduledAt'),
        };
        $counts = LinkedinPost::active()->forUser($this->userId())->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        return $this->json([
            'posts' => $query->limit(100)->get()->map(fn (LinkedinPost $p) => $this->row($p))->values(),
            'counts' => [
                'upcoming' => (int) (($counts['scheduled'] ?? 0) + ($counts['publishing'] ?? 0)),
                'drafts' => (int) ($counts['draft'] ?? 0),
                'published' => (int) ($counts['published'] ?? 0),
                'failed' => (int) ($counts['failed'] ?? 0),
            ],
        ]);
    }

    private function row(LinkedinPost $p): array
    {
        return [
            'id' => $p->id,
            'source' => $p->source,
            'body' => $p->body,
            'excerpt' => $p->excerpt(120),
            'status' => $p->status,
            'statusLabel' => LinkedinPost::STATUSES[$p->status] ?? $p->status,
            'statusBadge' => LinkedinPost::STATUS_BADGES[$p->status] ?? 'bg-secondary',
            'media' => collect((array) $p->media)->map(fn ($m) => ['path' => $m['path'] ?? '', 'name' => $m['name'] ?? '', 'url' => isset($m['path']) ? Storage::disk('public')->url($m['path']) : null])->values(),
            'scheduledAt' => $p->scheduledAt ? $p->scheduledAt->format('Y-m-d\TH:i') : null,
            'scheduledLabel' => $p->scheduledAt ? $p->scheduledAt->format('D, M j · g:i A') : null,
            'publishedLabel' => $p->publishedAt ? $p->publishedAt->format('D, M j · g:i A') : null,
            'reactions' => (int) $p->reactionsCount,
            'comments' => (int) $p->commentsCount,
            'reposts' => (int) $p->repostsCount,
            'impressions' => $p->impressionsCount,
            'autoReply' => (bool) $p->autoReply,
            'url' => $p->status === 'published' ? $p->linkedinUrl() : null,
            'lastError' => $p->lastError,
            'editable' => $p->source === 'axis' && in_array($p->status, ['draft', 'scheduled', 'failed'], true),
        ];
    }

    /** action: draft | schedule | now */
    public function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'body' => 'required|string|max:' . LinkedinPost::MAX_LENGTH,
            'action' => 'required|in:draft,schedule,now',
            // Either an exact time, or a random time inside a window on a day.
            'randomTime' => 'nullable|boolean',
            'scheduledAt' => 'nullable|date',
            'randomDate' => 'nullable|date_format:Y-m-d',
            'windowFrom' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'windowTo' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'keep' => 'nullable|array',
            'keep.*' => 'string|max:255',
            'images' => 'nullable|array|max:' . LinkedinPost::MAX_IMAGES,
            'images.*' => 'file|mimes:jpg,jpeg,png,gif|max:8192',
        ], [
            'body.required' => 'Write the post first.',
            'body.max' => 'LinkedIn takes up to ' . number_format(LinkedinPost::MAX_LENGTH) . ' characters.',
            'windowFrom.regex' => 'The window\'s times are HH:MM.',
            'windowTo.regex' => 'The window\'s times are HH:MM.',
            'images.*.mimes' => 'Pictures must be JPG, PNG or GIF.',
            'images.*.max' => 'Each picture can be up to 8 MB.',
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }
        $settings = $this->settings();
        $action = (string) $request->input('action');
        if ($action !== 'draft' && ! $settings->officialConnected()) {
            return $this->fail('Connect LinkedIn for posting in LinkedIn > Settings first (or save this as a draft).');
        }

        $post = $request->filled('id')
            ? LinkedinPost::active()->forUser($this->userId())->find((int) $request->input('id'))
            : new LinkedinPost(['usersId' => $this->userId(), 'source' => 'axis', 'status' => 'draft', 'autoReply' => true, 'delete_status' => 'active']);
        if (! $post) {
            return $this->fail('Post not found.', 404);
        }
        if ($post->exists && ($post->source !== 'axis' || ! in_array($post->status, ['draft', 'scheduled', 'failed'], true))) {
            return $this->fail('This post has already gone out and cannot be changed here.');
        }

        $when = null;
        $random = false;
        if ($action === 'schedule' && $request->boolean('randomTime')) {
            $picked = $this->randomTime((string) $request->input('randomDate'), (string) $request->input('windowFrom'), (string) $request->input('windowTo'));
            if (is_string($picked)) {
                return $this->fail($picked);
            }
            [$when, $random] = [$picked, true];
        } elseif ($action === 'schedule') {
            if (! $request->filled('scheduledAt')) {
                return $this->fail('Pick the date and time to publish.');
            }
            try {
                $when = Carbon::parse((string) $request->input('scheduledAt'), LinkedinSetting::TZ);
            } catch (\Throwable $e) {
                return $this->fail('That date and time could not be read.');
            }
            if ($when->lt(LinkedinSetting::now()->addMinute())) {
                return $this->fail('Pick a time in the future (Philippine time), or use Publish now.');
            }
        }

        // Pictures: the ones kept, then the new uploads.
        $keep = array_values(array_intersect((array) $request->input('keep', []), collect((array) $post->media)->pluck('path')->all()));
        $media = collect((array) $post->media)->filter(fn ($m) => in_array($m['path'] ?? '', $keep, true))->values()->all();
        foreach ((array) $request->file('images', []) as $file) {
            if (count($media) >= LinkedinPost::MAX_IMAGES) {
                break;
            }
            $path = Storage::disk('public')->putFile('linkedin/posts/' . $this->userId(), $file);
            if ($path) {
                $media[] = ['path' => $path, 'name' => mb_substr((string) $file->getClientOriginalName(), 0, 120), 'mime' => $file->getMimeType(), 'size' => $file->getSize()];
            }
        }
        foreach (collect((array) $post->media)->pluck('path')->diff(collect($media)->pluck('path')) as $gone) {
            Storage::disk('public')->delete($gone);
        }

        $post->fill([
            'body' => trim(str_replace("\r\n", "\n", (string) $request->input('body'))),
            'media' => $media ?: null,
            'status' => $action === 'schedule' ? 'scheduled' : 'draft',
            'scheduledAt' => $when,
            'attempts' => 0,
            'lastError' => null,
        ])->save();

        if ($action === 'now') {
            if (LinkedinPost::where('id', $post->id)->whereIn('status', ['draft', 'scheduled', 'failed'])->update(['status' => 'publishing']) !== 1) {
                return $this->fail('This post is already being published.');
            }
            $post->refresh();
            if (! LinkedinOfficialApi::publishOne($post)) {
                $post->refresh();
                // A post that failed on the spot goes back to being a draft with the reason.
                $post->update(['status' => 'failed']);

                return $this->fail('LinkedIn did not take the post: ' . $post->lastError, 502, $this->row($post));
            }

            return $this->json($this->row($post->refresh()), 'Published on LinkedIn.');
        }

        return $this->json($this->row($post), $action === 'schedule'
            ? ($random ? 'Scheduled for a random time: ' : 'Scheduled for ') . $when->format('D, M j \a\t g:i A') . '.'
            : 'Draft saved.');
    }

    /** A random minute between $from and $to on $date (Philippine time), never in the past; or why not. */
    private function randomTime(string $date, string $from, string $to)
    {
        if ($date === '' || $from === '' || $to === '') {
            return 'Pick the day and the window (from and until) for the random time.';
        }
        try {
            $start = Carbon::parse($date . ' ' . $from, LinkedinSetting::TZ);
            $end = Carbon::parse($date . ' ' . $to, LinkedinSetting::TZ);
        } catch (\Throwable $e) {
            return 'That day or window could not be read.';
        }
        if ($end->lte($start)) {
            return 'The window must end after it starts.';
        }
        $earliest = LinkedinSetting::now()->addMinutes(5);
        if ($start->lt($earliest)) {
            $start = $earliest->copy()->second(0);
        }
        if ($end->lte($start)) {
            return 'That window has already passed. Pick a later one.';
        }

        return $start->copy()->addSeconds(random_int(0, (int) $start->diffInSeconds($end)))->second(0);
    }

    public function delete(Request $request)
    {
        $post = LinkedinPost::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $post) {
            return $this->fail('Post not found.', 404);
        }
        if ($post->status === 'publishing') {
            return $this->fail('This post is being published right now.');
        }
        if ($post->status !== 'published') {
            foreach ((array) $post->media as $m) {
                if (! empty($m['path'])) {
                    Storage::disk('public')->delete($m['path']);
                }
            }
        }
        $post->update(['delete_status' => 'deleted']);

        return $this->json(null, $post->status === 'published' ? 'Removed from this list (it stays on LinkedIn).' : 'Post deleted.');
    }

    public function autoReply(Request $request)
    {
        $post = LinkedinPost::active()->forUser($this->userId())->find((int) $request->input('id'));
        if (! $post) {
            return $this->fail('Post not found.', 404);
        }
        $post->update(['autoReply' => $request->boolean('on')]);

        return $this->json(['autoReply' => (bool) $post->autoReply], $post->autoReply ? 'Comments on this post are answered.' : 'Comments on this post are left alone.');
    }

    public function ai(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'topic' => 'required|string|max:2000',
            'tone' => 'nullable|in:friendly,professional,inspiring,storytelling,educational,bold',
            'length' => 'nullable|in:short,medium,long',
            'draft' => 'nullable|string|max:' . LinkedinPost::MAX_LENGTH,
        ], ['topic.required' => 'Tell the AI what the post is about.']);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }
        try {
            $text = (new LinkedinAi($this->settings()))->writePost((string) $request->input('topic'), (string) $request->input('tone', 'friendly'),
                (string) $request->input('length', 'medium'), (string) $request->input('draft', ''));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage(), 502);
        }

        return $this->json(['text' => $text], 'Written. Read it over before you post.');
    }
}
