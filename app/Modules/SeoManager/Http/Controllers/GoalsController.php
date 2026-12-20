<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Services\GoalAdvisor;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Services\SeoAi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * SEO Manager > Goals: per site, how visitors reach its goals (GA4 key events, TouristGuide.ph's
 * own behaviour reports) and what to change to get more of them (Services\GoalAdvisor). Claude
 * writes the list only when the admin presses the button; until then the page shows the
 * rule-based list. "Add to the action plan" turns an item into a problem (category growth) and
 * puts it in the newest open batch.
 */
class GoalsController extends SeoController
{
    public function index(Request $request)
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }
        $sites = $this->sites();
        $siteId = (int) $request->siteId;
        if (!$sites->contains('id', $siteId)) {
            $siteId = (int) optional($sites->first())->id;
        }

        return view('seo::goals', [
            'sites' => $sites->map->toBrief()->values()->all(),
            'siteId' => $siteId ?: null,
            'aiReady' => (new SeoAi(SeoSetting::for($this->uid())))->ready(),
        ]);
    }

    public function data(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        $advisor = new GoalAdvisor($site, SeoSetting::for($this->uid()));
        $data = $advisor->data($request->boolean('fresh'));
        $added = $this->added($site->id);
        $data['rules'] = $advisor->annotate($data['rules'], $added);
        $data['ai'] = GoalAdvisor::cachedAi($site->id);
        if ($data['ai']) {
            $data['ai']['items'] = $advisor->annotate($data['ai']['items'], $added);
        }
        $data['aiReady'] = (new SeoAi(SeoSetting::for($this->uid())))->ready();

        return $this->ok('OK', $data);
    }

    /** Claude writes the list again (only on a button press). */
    public function ai(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        $advisor = new GoalAdvisor($site, SeoSetting::for($this->uid()));
        try {
            $out = $advisor->ai();
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage(), 422);
        }
        $out['items'] = $advisor->annotate($out['items'], $this->added($site->id));

        return $this->ok('Claude wrote the list.', $out);
    }

    /** One recommendation -> a growth problem, in the newest open batch of the action plan. */
    public function add(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $v = Validator::make($request->all(), [
            'siteId' => 'required|integer',
            'title' => 'required|string|max:200',
            'goal' => 'nullable|string|max:100',
            'page' => 'nullable|string|max:500',
            'change' => 'required|string|max:2000',
            'why' => 'nullable|string|max:1500',
            'impact' => 'nullable|in:high,medium,low',
        ], [
            'title.required' => 'The idea has no title.',
            'change.required' => 'The idea has no change to make.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        $advisor = new GoalAdvisor($site, SeoSetting::for($this->uid()));
        $url = $advisor->absolute((string) $request->page);
        $title = trim((string) $request->title);
        $fingerprint = GoalAdvisor::fingerprint($url, $title);
        $goal = trim((string) $request->goal);

        $issue = SeoIssue::where('siteId', $site->id)->where('fingerprint', $fingerprint)->first();
        if (in_array($fingerprint, $this->added($site->id), true)) {
            return $this->ok('It is already in the action plan.', ['id' => optional($issue)->id, 'already' => true, 'fp' => $fingerprint]);
        }
        $fields = [
            'usersId' => $this->uid(),
            'code' => 'goal_idea',
            'category' => SeoIssue::GROWTH,
            'severity' => ['high' => 'medium', 'medium' => 'low', 'low' => 'low'][$request->impact ?: 'medium'],
            'fixType' => 'manual',
            'url' => $url,
            'title' => mb_substr($title, 0, 200),
            'detail' => mb_substr(trim((string) $request->why), 0, 1500) ?: null,
            'instructions' => mb_substr(trim((string) $request->change), 0, 2000),
            'evidence' => array_filter(['goal' => $goal ?: null, 'from' => 'Goals', 'impact' => $request->impact]),
            'status' => SeoIssue::OPEN,
            'doneAt' => null,
            'delete_status' => 'active',
        ];
        if ($issue) {
            $issue->update($fields);   // a closed or deleted one comes back
        } else {
            $issue = SeoIssue::create($fields + ['siteId' => $site->id, 'fingerprint' => $fingerprint]);
        }
        $batch = Plans::bringBack(collect([$issue]));
        Plans::forget($this->uid());

        return $this->ok($batch ? 'Added to ' . $batch->name() . ' of the action plan.' : 'Added. It goes into the action plan when the analysis that is running is finished.',
            ['id' => $issue->id, 'already' => false, 'fp' => $fingerprint]);
    }

    /** Fingerprints of the ideas that are to do in the action plan (added here, or taken in by an analysis), so their buttons say so. */
    private function added(int $siteId): array
    {
        $open = SeoIssue::where('siteId', $siteId)->where('code', 'goal_idea')->where('delete_status', 'active')
            ->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->pluck('fingerprint')->all();
        foreach (Plans::places([$siteId])['keys'] as $key => $p) {
            $key = explode('|', $key, 2)[1];
            if ($p['open'] && $p['status'] === SeoPlanItem::TODO && str_starts_with($key, 'g:')) {
                $open[] = substr($key, 2);
            }
        }

        return $open;
    }
}
