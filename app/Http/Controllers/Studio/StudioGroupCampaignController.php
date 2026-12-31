<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupCampaign;
use App\Models\StudioGroupShare;
use App\Models\StudioPostTarget;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioGroupCampaigns;
use App\Services\Studio\StudioGroupShares;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Group campaigns (2026-12-16): one company's Facebook Page posts shared more
 * often into a few of its groups, picked by the admin or the best ones by their
 * results so far (StudioGroupCampaigns). While one is on (running or paused) the
 * regular group sharing of the FB Groups page is off, so the two never share at
 * once. Campaigns are the admin's own; companies are shared.
 */
class StudioGroupCampaignController extends StudioBaseController
{
    private const NOT_INSTALLED = 'Group campaigns are not installed on this server yet (php artisan migrate).';

    private function ready(): bool
    {
        return StudioGroupShares::installed() && StudioGroupCampaigns::installed();
    }

    private function settings(): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->uid());

        // a row made just now has none of the database defaults loaded
        return $s->wasRecentlyCreated ? $s->fresh() : $s;
    }

    private function own($id): ?StudioGroupCampaign
    {
        return $id ? StudioGroupCampaign::active()->forUser($this->uid())->with('brand')->find((int) $id) : null;
    }

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $ready = $this->ready();
        $s = $ready ? $this->settings() : null;
        $cfg = $s ? StudioGroupShares::cfg($s) : null;

        return view('studio.group-campaign', [
            'installed' => $ready,
            'brands' => $this->brands(),
            'picked' => (int) $request->query('id'),
            'share' => $s,
            'cfg' => $cfg,
            'routes' => [
                'data' => route('studio-group-campaign.data'),
                'options' => route('studio-group-campaign.options'),
                'save' => route('studio-group-campaign.save'),
                'action' => route('studio-group-campaign.action'),
                'details' => route('studio-group-campaign.details'),
                'share' => route('studio-groups.share'),
                'groups' => route('studio-groups.index'),
                'shareSettings' => route('studio-settings.index') . '#share',
                'scheduler' => route('studio-scheduler.index'),
            ],
            'limits' => [
                'autoDefault' => StudioGroupCampaigns::AUTO_DEFAULT,
                'autoMax' => StudioGroupCampaigns::AUTO_MAX,
                'groupsMax' => StudioGroupCampaigns::GROUPS_MAX,
                'postDaysDefault' => StudioGroupCampaigns::POST_DAYS_DEFAULT,
                'postDaysMax' => StudioGroupCampaigns::POST_DAYS_MAX,
                'pickDays' => StudioGroupCampaigns::PICK_DAYS,
                'pickMax' => StudioGroupCampaigns::PICK_MAX,
                'dailyDefault' => StudioGroupCampaigns::DAILY_DEFAULT,
                'dailyMax' => StudioGroupCampaigns::DAILY_MAX,
                'gapDefault' => StudioGroupCampaigns::GAP_DEFAULT,
                'gapMax' => StudioGroupCampaigns::GAP_MAX,
                'briefMax' => StudioGroupCampaigns::BRIEF_MAX,
            ],
        ]);
    }

    /** The admin's campaigns, the one asked for (?id; else the one on, else the newest) in full, the extension, today. */
    public function data(Request $request)
    {
        if (! $this->ready()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $uid = $this->uid();
        $now = StudioGroupCampaigns::now();
        $s = $this->settings();
        $live = StudioGroupShares::live($s);
        $order = ['running' => 0, 'paused' => 1, 'draft' => 2, 'ended' => 3];
        $all = StudioGroupCampaign::active()->forUser($uid)->with('brand')->orderByDesc('id')->limit(100)->get()
            ->sortBy(fn ($c) => sprintf('%d-%012d', $order[$c->status] ?? 9, 999999999999 - $c->id))->values();

        $current = $all->firstWhere('id', (int) $request->query('id')) ?: ($all->first(fn ($c) => $c->isOn()) ?: $all->first());
        $detail = null;
        if ($current) {
            try {
                $detail = StudioGroupCampaigns::detail($current, $now);
            } catch (\Throwable $e) {
                report($e);
                $detail = StudioGroupCampaigns::view($current) + ['groups' => [], 'posts' => [], 'queue' => [], 'error' => 'Its groups and posts could not be read just now.'];
            }
        }
        $dayStart = $now->copy()->startOfDay();

        return $this->ok([
            'campaigns' => $all->map(fn ($c) => StudioGroupCampaigns::view($c))->values(),
            'current' => $detail,
            'agent' => [
                'paired' => $s->paired(),
                'online' => $s->agentOnline(),
                'seen' => optional($s->agentSeenAt)->diffForHumans(),
                'version' => $s->agentVersion,
                'canGroups' => ! $s->agentVersion || StudioGroupShares::agentCanGroups($s),
            ],
            'settings' => [
                'dayStart' => $s->dayStart ?: '08:00',
                'dayEnd' => $s->dayEnd ?: '21:00',
                'minGap' => $live['minGap'],
                'reviewFirst' => $live['reviewFirst'],
                'regularSwitch' => StudioGroupShares::cfg($s)['enabled'],
                'regularOn' => $live['regular'],
            ],
            'today' => [
                'shared' => StudioGroupShares::sharedToday($uid, $now),
                'planned' => StudioGroupShare::active()->forUser($uid)->whereIn('status', ['writing', 'review', 'ready'])
                    ->whereBetween('dueAt', [$dayStart, $dayStart->copy()->addDay()])->count(),
                'max' => $live['dailyMax'],
            ],
        ]);
    }

    /** ?brandId: the company's groups (with their standing) and the Page posts the editor offers. */
    public function options(Request $request)
    {
        if (! $this->ready()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $brand = StudioBrand::active()->visibleTo($this->uid())->find((int) $request->query('brandId'));
        if (! $brand) {
            return $this->fail('Pick a company first.', 404);
        }

        return $this->ok(StudioGroupCampaigns::options($this->uid(), $brand));
    }

    /** Make ({brandId, name, …}) or change ({id, …}) a campaign; start: 1 starts it after saving. */
    public function save(Request $request)
    {
        if (! $this->ready()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'brandId' => 'required|integer',
            'name' => 'required|string|max:120',
            'groupMode' => 'required|in:auto,pick',
            'groupIds' => 'nullable|array|max:' . StudioGroupCampaigns::GROUPS_MAX,
            'groupIds.*' => 'integer',
            'autoCount' => 'nullable|integer|min:1|max:' . StudioGroupCampaigns::AUTO_MAX,
            'postMode' => 'required|in:newest,pick',
            'targetIds' => 'nullable|array|max:' . StudioGroupCampaigns::PICK_MAX,
            'targetIds.*' => 'integer',
            'postDays' => 'nullable|integer|min:1|max:' . StudioGroupCampaigns::POST_DAYS_MAX,
            'dailyMax' => 'required|integer|min:1|max:' . StudioGroupCampaigns::DAILY_MAX,
            'gapDays' => 'required|integer|min:1|max:' . StudioGroupCampaigns::GAP_MAX,
            'endsOn' => 'nullable|date_format:Y-m-d',
            'brief' => 'nullable|string|max:' . StudioGroupCampaigns::BRIEF_MAX,
            'start' => 'nullable|boolean',
        ], [
            'brandId.required' => 'Pick the company this campaign is for.',
            'name.required' => 'Give the campaign a name, like "December sale".',
            'name.max' => 'Keep the name under 120 characters.',
            'groupMode.in' => 'Pick the groups yourself, or let the results pick them.',
            'groupIds.max' => 'At most ' . StudioGroupCampaigns::GROUPS_MAX . ' groups in one campaign.',
            'autoCount.min' => 'At least one group.',
            'autoCount.max' => 'At most ' . StudioGroupCampaigns::AUTO_MAX . ' groups picked by their results.',
            'postMode.in' => 'Share the newest Page posts, or pick them yourself.',
            'targetIds.max' => 'At most ' . StudioGroupCampaigns::PICK_MAX . ' picked posts in one campaign.',
            'postDays.min' => 'Count the Page posts of at least the last day.',
            'postDays.max' => 'At most the Page posts of the last ' . StudioGroupCampaigns::POST_DAYS_MAX . ' days.',
            'dailyMax.required' => 'Say how many group shares a day.',
            'dailyMax.min' => 'At least one group share a day.',
            'dailyMax.max' => StudioGroupCampaigns::DAILY_MAX . ' group shares a day is the most (3 to 5 is safer).',
            'gapDays.required' => 'Say how many days before the same group gets another post.',
            'gapDays.min' => 'Wait at least a day before the same group again.',
            'gapDays.max' => 'At most ' . StudioGroupCampaigns::GAP_MAX . ' days between shares to the same group.',
            'endsOn.date_format' => 'Pick the end day from the calendar.',
            'brief.max' => 'Keep the note for the AI under ' . StudioGroupCampaigns::BRIEF_MAX . ' characters.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $uid = $this->uid();
        $camp = null;
        if ($request->filled('id')) {
            $camp = $this->own($request->input('id'));
            if (! $camp) {
                return $this->fail('That campaign was not found.', 404);
            }
            if ($camp->status === 'ended') {
                return $this->fail('An ended campaign cannot be changed. Copy it to run it again.');
            }
        }
        $brand = StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('brandId'));
        if (! $brand) {
            return $this->fail('Pick the company this campaign is for.');
        }
        if ($camp && (int) $camp->brandId !== (int) $brand->id && $camp->status !== 'draft') {
            return $this->fail('The company cannot change once the campaign has started. Copy it, or make a new one.');
        }

        // only the admin's own groups of this company, in the order ticked
        $asked = array_values(array_unique(array_map('intval', (array) $request->input('groupIds', []))));
        $mineGroups = $asked ? StudioFbGroup::active()->forUser($uid)->where('brandId', $brand->id)->whereIn('id', $asked)->pluck('id')->map(fn ($x) => (int) $x)->all() : [];
        $groupIds = array_values(array_filter($asked, fn ($id) => in_array($id, $mineGroups, true)));
        if ($request->input('groupMode') === 'pick' && ! $groupIds) {
            return $this->fail('Tick at least one of ' . $brand->name . '\'s groups, or let the results pick them.');
        }

        // only the company's published Facebook Page posts, first picked first
        $picked = array_values(array_unique(array_map('intval', (array) $request->input('targetIds', []))));
        $minePosts = $picked ? StudioPostTarget::active()->forUser($uid)->with('post')->whereIn('id', $picked)
            ->where('platform', 'facebook')->where('status', 'published')->whereNotNull('externalUrl')->get()
            ->filter(fn ($t) => $t->post && $t->post->delete_status === 'active' && (int) $t->post->brandId === (int) $brand->id)
            ->pluck('id')->map(fn ($x) => (int) $x)->all() : [];
        $targetIds = array_values(array_filter($picked, fn ($id) => in_array($id, $minePosts, true)));
        if ($request->input('postMode') === 'pick' && ! $targetIds) {
            return $this->fail('Pick at least one of ' . $brand->name . '\'s Facebook Page posts, or share the newest ones.');
        }

        $endsAt = null;
        if ($request->filled('endsOn')) {
            $endsAt = Carbon::createFromFormat('Y-m-d', (string) $request->input('endsOn'), 'Asia/Manila')->endOfDay();
            if ($endsAt->lt(StudioGroupCampaigns::now())) {
                return $this->fail('That end day has passed. Pick today or a later day, or leave it empty.');
            }
        }

        $fields = [
            'brandId' => $brand->id,
            'name' => trim((string) $request->input('name')),
            'groupMode' => (string) $request->input('groupMode'),
            'groupIds' => $groupIds,
            'autoCount' => (int) ($request->input('autoCount') ?: StudioGroupCampaigns::AUTO_DEFAULT),
            'postMode' => (string) $request->input('postMode'),
            'targetIds' => $targetIds,
            'postDays' => (int) ($request->input('postDays') ?: StudioGroupCampaigns::POST_DAYS_DEFAULT),
            'dailyMax' => (int) $request->input('dailyMax'),
            'gapDays' => (int) $request->input('gapDays'),
            'endsAt' => $endsAt,
            'brief' => trim((string) $request->input('brief')) ?: null,
        ];
        if ($camp) {
            $camp->update($fields);
        } else {
            $camp = StudioGroupCampaign::create($fields + ['usersId' => $uid, 'status' => 'draft', 'delete_status' => 'active']);
        }
        $camp->refresh();

        $message = 'Saved.';
        if ($camp->isOn()) {
            try {
                $n = StudioGroupCampaigns::afterEdit($camp);
                $message = 'Saved. ' . ($camp->status === 'running' ? 'The next shares follow these choices' : 'It follows these choices when you resume it')
                    . ($n ? ' (' . $n . ' planned share' . ($n === 1 ? ' no longer fits and was' : 's no longer fit and were') . ' taken back)' : '') . '.';
            } catch (\Throwable $e) {
                report($e);
                $message = 'Saved. The planned shares are checked against these choices at the next round.';
            }
        }
        if ($request->boolean('start') && in_array($camp->status, ['draft', 'paused'], true)) {
            try {
                $message = StudioGroupCampaigns::start($camp);
            } catch (\Throwable $e) {
                return $this->ok(['id' => $camp->id, 'started' => false], 'Saved, but it did not start: ' . StudioErrors::say($e, 'something went wrong. Try "Start" again.'));
            }

            return $this->ok(['id' => $camp->id, 'started' => true], $message);
        }

        return $this->ok(['id' => $camp->id, 'started' => null], $camp->status === 'draft' && $message === 'Saved.' ? 'Saved as a draft. Press "Start" when you are ready.' : $message);
    }

    /**
     * 2026-12-23: what is behind a number. ?id (the campaign), what (interactions | reactions |
     * comments | reshares | views | clicks), and optionally groupId, targetId or shareId.
     */
    public function details(Request $request)
    {
        if (! $this->ready()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $camp = $this->own($request->query('id'));
        if (! $camp) {
            return $this->fail('That campaign was not found.', 404);
        }
        $what = (string) $request->query('what', 'interactions');
        if (! in_array($what, ['interactions', 'reactions', 'comments', 'reshares', 'views', 'clicks'], true)) {
            return $this->fail('Which numbers?');
        }
        $filter = [
            'groupId' => (int) $request->query('groupId'),
            'targetId' => (int) $request->query('targetId'),
            'shareId' => (int) $request->query('shareId'),
        ];
        try {
            return $this->ok(StudioGroupCampaigns::details($camp, $what, $filter));
        } catch (\Throwable $e) {
            report($e);

            return $this->fail('The details could not be read just now. Try again.', 500);
        }
    }

    /** {id, action: start | pause | resume | end | copy | delete | read (2026-12-23: its shares' numbers and comments again)} */
    public function action(Request $request)
    {
        if (! $this->ready()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $camp = $this->own($request->input('id'));
        if (! $camp) {
            return $this->fail('That campaign was not found.', 404);
        }
        try {
            switch ((string) $request->input('action')) {
                case 'start':
                case 'resume':
                    return $this->ok(['id' => $camp->id], StudioGroupCampaigns::start($camp));
                case 'pause':
                    return $this->ok(['id' => $camp->id], StudioGroupCampaigns::pause($camp));
                case 'end':
                    return $this->ok(['id' => $camp->id], StudioGroupCampaigns::end($camp, 'you ended it'));
                case 'read':
                    $n = StudioGroupCampaigns::readAgain($camp);
                    if (! $n) {
                        return $this->fail('None of its shares can be read now: a share is read once it is in its group, with its link.');
                    }
                    $daysNeeded = (int) ceil($n / StudioGroupShares::READS_PER_DAY);

                    return $this->ok(['id' => $camp->id, 'asked' => $n], ($n === 1 ? 'Its share is' : $n . ' shares are') . ' read again: the numbers, the comments and who reacted. '
                        . 'The extension reads up to ' . StudioGroupShares::READS_PER_DAY . ' a day inside your sharing hours, a few minutes apart'
                        . ($daysNeeded > 1 ? ', so this takes about ' . $daysNeeded . ' days.' : '.'));
                case 'copy':
                    $copy = StudioGroupCampaigns::copy($camp);

                    return $this->ok(['id' => $copy->id], 'Copied as a draft: "' . $copy->name . '". Check it, then press "Start".');
                case 'delete':
                    if ($camp->isOn()) {
                        return $this->fail('End the campaign before removing it.');
                    }
                    $camp->update(['delete_status' => 'deleted']);

                    return $this->ok(null, $camp->status === 'ended' ? 'Removed from the list. Its shares stay in the groups and on the FB Groups page.' : 'Draft removed.');
            }
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'Something went wrong. Try again.'));
        }

        return $this->fail('Unknown action.');
    }
}
