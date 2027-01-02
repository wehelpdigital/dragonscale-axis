<?php

namespace App\Http\Controllers\MailFlows;

use App\Http\Controllers\Controller;
use App\Models\MailFlow;
use App\Models\MailFlowContact;
use App\Models\MailFlowEvent;
use App\Models\MailFlowRun;
use App\Models\MailFlowSend;
use App\Services\MailFlows\MailFlowAi;
use App\Services\MailFlows\MailFlowGraph;
use App\Services\MailFlows\MailFlows;
use App\Services\MailFlows\MailFlowSender;
use App\Services\MailFlows\MailFlowTriggers;
use App\Modules\Crm\Services\CrmFlows;
use App\Services\Sales\SalesFlows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Email flows (2026-12-23), the same pages for every audience: TouristGuide.ph > Email flows
 * (/resort-guru-email-*), Games > Salpakan Generals > Email flows (/games-salpakan-email-*) and,
 * since 2026-12-29, Sales & Orders > Email flows, one audience per company (/sales-email-{company}-*,
 * App\Services\Sales\SalesFlows; their ready-made flows are made, switched off, on the first visit).
 * The audience comes from the route (->defaults('audience', ...)). Flows are drawn in the
 * shared builder (public/ai-flow); the engine is App\Services\MailFlows\MailFlowEngine.
 */
class MailFlowsController extends Controller
{
    private function audience(Request $request): string
    {
        $a = (string) $request->route('audience');
        abort_unless(MailFlows::valid($a), 404);

        return $a;
    }

    private function urls(string $audience): array
    {
        $p = MailFlows::audience($audience)['routes'];
        $out = [];
        foreach (['flows', 'flows-data', 'flow-create', 'flow', 'flow-get', 'flow-check', 'flow-save', 'flow-switch', 'flow-copy', 'flow-delete',
            'flow-preview', 'flow-test', 'people', 'people-data', 'person', 'person-subscribe', 'run-stop', 'settings', 'send', 'events'] as $r) {
            $out[str_replace('-', '_', $r)] = route($p . '-' . $r);
        }

        return $out;
    }

    private function flowOr404(Request $request, string $audience): MailFlow
    {
        $flow = MailFlow::active()->for($audience)->where('id', (int) ($request->input('id') ?? $request->query('id')))->first();
        abort_unless($flow, 404, 'That flow was not found.');

        return $flow;
    }

    private function json(bool $ok, string $message, array $data = [], int $code = 200)
    {
        return response()->json(['success' => $ok, 'message' => $message, 'data' => $data], $ok ? $code : ($code === 200 ? 422 : $code));
    }

    // ==================== pages ====================

    public function index(Request $request)
    {
        $audience = $this->audience($request);
        if (! MailFlows::installed()) {
            return view('mailflows.pending', ['a' => MailFlows::audience($audience)]);
        }
        if (SalesFlows::is($audience)) {
            SalesFlows::prefill();
        }
        $s = MailFlows::settings($audience);

        return view('mailflows.index', [
            'companies' => SalesFlows::is($audience) ? $this->salesCompanies() : (CrmFlows::is($audience) ? CrmFlows::nav() : []),
            'a' => MailFlows::audience($audience),
            'urls' => $this->urls($audience),
            'templates' => collect(MailFlows::templates($audience))->map(fn ($t, $k) => ['key' => $k, 'name' => $t['name'], 'about' => $t['about']])->values(),
            'settings' => $s,
            'sender' => MailFlowSender::sender($audience, $s),
            'senders' => MailFlowSender::choices($audience),
            'resendKey' => MailFlowSender::resendKey() !== '',
            'ai' => MailFlowAi::available(),
        ]);
    }

    public function edit(Request $request)
    {
        $audience = $this->audience($request);
        $flow = $this->flowOr404($request, $audience);

        return view('mailflows.edit', [
            'a' => MailFlows::audience($audience),
            'urls' => $this->urls($audience),
            'flow' => $flow,
        ]);
    }

    public function people(Request $request)
    {
        $audience = $this->audience($request);
        if (! MailFlows::installed()) {
            return view('mailflows.pending', ['a' => MailFlows::audience($audience)]);
        }

        return view('mailflows.people', [
            'a' => MailFlows::audience($audience),
            'urls' => $this->urls($audience),
            'flows' => MailFlow::active()->for($audience)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    // ==================== flows ====================

    public function data(Request $request)
    {
        $audience = $this->audience($request);
        $a = MailFlows::audience($audience);
        $flows = MailFlow::active()->for($audience)->orderByDesc('isOn')->orderBy('name')->get();
        $ids = $flows->pluck('id')->all();
        $runs = MailFlowRun::whereIn('flowId', $ids)->selectRaw('flowId, status, COUNT(*) n')->groupBy('flowId', 'status')->get()->groupBy('flowId');
        $sends = MailFlowSend::whereIn('flowId', $ids)->where('status', 'sent')
            ->selectRaw('flowId, COUNT(*) n, SUM(CASE WHEN openedAt IS NULL THEN 0 ELSE 1 END) opened, SUM(CASE WHEN clickedAt IS NULL THEN 0 ELSE 1 END) clicked')
            ->groupBy('flowId')->get()->keyBy('flowId');
        $failed = MailFlowSend::whereIn('flowId', $ids)->where('status', 'failed')->selectRaw('flowId, COUNT(*) n')->groupBy('flowId')->pluck('n', 'flowId');

        return $this->json(true, 'ok', ['flows' => $flows->map(function (MailFlow $f) use ($runs, $sends, $failed, $a) {
            $by = collect($runs[$f->id] ?? [])->pluck('n', 'status');
            $sent = $sends[$f->id] ?? null;
            $g = MailFlowGraph::from($f->graph)->validate(['audience' => $f->audience]);

            return [
                'id' => $f->id, 'name' => $f->name, 'on' => (bool) $f->isOn,
                'trigger' => $a['triggers'][$f->trigger] ?? 'No trigger picked yet',
                'active' => (int) ($by['active'] ?? 0), 'done' => (int) ($by['done'] ?? 0) + (int) ($by['stopped'] ?? 0),
                'sent' => (int) ($sent->n ?? 0), 'opened' => (int) ($sent->opened ?? 0), 'clicked' => (int) ($sent->clicked ?? 0),
                'failed' => (int) ($failed[$f->id] ?? 0),
                'problem' => $g->firstError(),
                'url' => route(MailFlows::audience($f->audience)['routes'] . '-flow', ['id' => $f->id]),
            ];
        })->values()]);
    }

    public function create(Request $request)
    {
        $audience = $this->audience($request);
        $templates = MailFlows::templates($audience);
        $key = (string) $request->input('template', '');
        $t = $templates[$key] ?? null;
        $graph = $t ? $t['graph'] : ['version' => 1, 'steps' => [['id' => 's1', 'kind' => 'start', 'data' => ['trigger' => '']]]];
        $name = trim((string) $request->input('name', '')) ?: ($t['name'] ?? 'New email flow');
        $g = MailFlowGraph::from($graph);
        $flow = MailFlow::create([
            'usersId' => Auth::id(), 'audience' => $audience, 'name' => mb_substr($name, 0, 160), 'trigger' => $g->trigger(),
            'graph' => $g->toJson(), 'isOn' => false, 'delete_status' => 'active',
        ]);

        return $this->json(true, 'Flow made. It is off until you switch it on.', ['url' => route(MailFlows::audience($audience)['routes'] . '-flow', ['id' => $flow->id])]);
    }

    public function get(Request $request)
    {
        $audience = $this->audience($request);
        $flow = $this->flowOr404($request, $audience);
        $g = MailFlowGraph::from($flow->graph)->validate(['audience' => $audience]);
        $start = (array) ($g->start()['data'] ?? []);

        return $this->json(true, 'ok', [
            'flow' => ['id' => $flow->id, 'name' => $flow->name, 'on' => (bool) $flow->isOn, 'startedAt' => optional($flow->startedAt)->format('M j, Y g:i A')],
            'graph' => $g->toArray(),
            'errors' => $g->errors(),
            'warnings' => $g->warnings(),
            'stats' => $this->stats($flow, $g),
            'context' => $this->context($audience),
            'reach' => MailFlowTriggers::preview($audience, $start, $flow->startedAt),
            'setup' => $this->setup($audience),
        ]);
    }

    public function check(Request $request)
    {
        $audience = $this->audience($request);
        $g = MailFlowGraph::from((string) $request->input('graph'))->validate(['audience' => $audience]);
        $start = (array) ($g->start()['data'] ?? []);

        return $this->json(true, 'ok', ['errors' => $g->errors(), 'warnings' => $g->warnings(), 'reach' => MailFlowTriggers::preview($audience, $start)]);
    }

    public function save(Request $request)
    {
        $audience = $this->audience($request);
        $flow = $this->flowOr404($request, $audience);
        $v = Validator::make($request->all(), ['name' => 'required|string|max:160', 'graph' => 'required|string|max:2000000'],
            ['name.required' => 'Give the flow a name.']);
        if ($v->fails()) {
            return $this->json(false, $v->errors()->first());
        }
        $g = MailFlowGraph::from((string) $request->input('graph'))->validate(['audience' => $audience]);
        // people at a step that is no longer there: say so before saving (they finish there)
        $ids = array_keys($g->nodes());
        $lost = MailFlowRun::where('flowId', $flow->id)->where('status', 'active')->whereNotIn('stepId', $ids ?: ['-'])->count();
        if ($lost > 0 && ! $request->boolean('confirm')) {
            return $this->json(false, $lost . ' ' . ($lost === 1 ? 'person is' : 'people are') . ' at steps you took out: if you save, their run ends there.', ['needsConfirm' => true], 409);
        }
        $flow->name = trim((string) $request->input('name'));
        $flow->graph = $g->toJson();
        $flow->trigger = $g->trigger();
        if ($flow->isOn && ! $g->isValid()) {
            $flow->isOn = false;
        }
        $flow->save();

        return $this->json(true, $g->isValid() ? 'Saved.' : 'Saved, with problems to fix before it can be switched on' . (! $flow->isOn && $request->boolean('wasOn') ? ' (it was switched off)' : '') . '.', [
            'flow' => ['id' => $flow->id, 'name' => $flow->name, 'on' => (bool) $flow->isOn],
            'graph' => $g->toArray(), 'errors' => $g->errors(), 'warnings' => $g->warnings(), 'stats' => $this->stats($flow, $g),
        ]);
    }

    public function toggle(Request $request)
    {
        $audience = $this->audience($request);
        $flow = $this->flowOr404($request, $audience);
        $on = $request->boolean('on');
        if ($on) {
            $g = MailFlowGraph::from($flow->graph)->validate(['audience' => $audience]);
            if (! $g->isValid()) {
                return $this->json(false, 'Fix this first: ' . $g->firstError());
            }
            if ($g->usesAi() && ! MailFlowAi::available()) {
                return $this->json(false, 'An email in this flow is written by the AI, and no AI key is set. Add one in Studio > Settings, or write the email yourself.');
            }
            $who = MailFlowSender::sender($audience);
            if (! $who['type']) {
                return $this->json(false, 'Nothing can send the emails yet: ' . $who['problem']);
            }
            $flow->startedAt = $flow->startedAt ?? now();
        }
        $flow->isOn = $on;
        $flow->save();

        return $this->json(true, $on ? 'On: people go in and the emails go out.' : 'Off: nobody new goes in, and the people in it wait where they are.', ['on' => $on]);
    }

    public function copy(Request $request)
    {
        $audience = $this->audience($request);
        $flow = $this->flowOr404($request, $audience);
        $new = $flow->replicate(['isOn', 'startedAt', 'lastEnrollAt']);
        $new->name = mb_substr('Copy of ' . $flow->name, 0, 160);
        $new->isOn = false;
        $new->usersId = Auth::id();
        $new->save();

        return $this->json(true, 'Copied.', ['url' => route(MailFlows::audience($audience)['routes'] . '-flow', ['id' => $new->id])]);
    }

    public function destroy(Request $request)
    {
        $audience = $this->audience($request);
        $flow = $this->flowOr404($request, $audience);
        $flow->update(['delete_status' => 'deleted', 'isOn' => false]);
        MailFlowRun::where('flowId', $flow->id)->where('status', 'active')->update(['status' => 'stopped', 'outcome' => 'The flow was deleted', 'nextAt' => null, 'endedAt' => now()]);

        return $this->json(true, 'Deleted.');
    }

    /** An email step as a sample person would get it. */
    public function preview(Request $request)
    {
        $audience = $this->audience($request);
        $step = (array) json_decode((string) $request->input('step', '{}'), true);
        [$mail, $error] = $this->sample($audience, $step);
        if ($error) {
            return $this->json(false, $error);
        }

        return $this->json(true, 'ok', ['subject' => $mail['subject'], 'html' => $mail['html']]);
    }

    /** Sends an email step, as a sample person would get it, to the admin's address. */
    public function test(Request $request)
    {
        $audience = $this->audience($request);
        $to = trim((string) $request->input('to', ''));
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return $this->json(false, 'Type the address to send the test to.');
        }
        $step = (array) json_decode((string) $request->input('step', '{}'), true);
        [$mail, $error] = $this->sample($audience, $step);
        if ($error) {
            return $this->json(false, $error);
        }
        $mail['subject'] = '[Test] ' . $mail['subject'];
        $r = MailFlowSender::deliver($audience, $to, '', $mail, null);
        MailFlowSend::create([
            'audience' => $audience, 'toEmail' => mb_strtolower($to), 'subject' => mb_substr($mail['subject'], 0, 300), 'html' => $mail['html'],
            'status' => $r['ok'] ? 'test' : 'failed', 'error' => $r['ok'] ? null : $r['error'], 'via' => mb_substr((string) $r['via'], 0, 60),
            'messageId' => $r['id'], 'token' => MailFlowSender::newToken(), 'sentAt' => now(), 'delete_status' => 'active',
        ]);

        return $r['ok'] ? $this->json(true, 'Test sent to ' . $to . '.') : $this->json(false, 'Not sent: ' . $r['error']);
    }

    private function sample(string $audience, array $step): array
    {
        $clean = MailFlowGraph::from(['steps' => [['id' => 's1', 'kind' => 'start', 'data' => []], ['id' => 's2', 'kind' => 'email', 'data' => $step]]])->node('s2');
        $d = (array) ($clean['data'] ?? []);
        $a = MailFlows::audience($audience);
        $sample = $a['sample'];
        $contact = new MailFlowContact(['audience' => $audience, 'email' => $sample['email'], 'name' => $sample['name'], 'data' => $sample]);
        $values = MailFlowSender::values($audience, $contact);
        $s = MailFlows::settings($audience);
        if ($d['mode'] === 'ai') {
            if (! MailFlowAi::available()) {
                return [null, 'No AI key is set (Studio > Settings).'];
            }
            try {
                $w = MailFlowAi::write($audience, $d, $values, [], $s);
            } catch (\Throwable $e) {
                return [null, 'The AI could not write it: ' . $e->getMessage()];
            }
            $d['subject'] = $w['subject'];
            $d['body'] = $w['body'];
        }
        if (trim($d['subject']) === '' && trim($d['body']) === '') {
            return [null, 'Write the email first.'];
        }

        return [MailFlowSender::render($audience, $d, $values, null, $s), null];
    }

    // ==================== people ====================

    public function peopleData(Request $request)
    {
        $audience = $this->audience($request);
        $q = MailFlowContact::query()->for($audience)->active();
        if (($s = trim((string) $request->query('q', ''))) !== '') {
            $q->where(fn ($w) => $w->where('email', 'like', '%' . $s . '%')->orWhere('name', 'like', '%' . $s . '%'));
        }
        $flowId = (int) $request->query('flow', 0);
        if ($flowId > 0) {
            $q->whereIn('id', MailFlowRun::where('flowId', $flowId)->select('contactId'));
        }
        match ((string) $request->query('show', '')) {
            'in' => $q->whereIn('id', MailFlowRun::where('status', 'active')->select('contactId')),
            'unsubscribed' => $q->whereNotNull('unsubscribedAt'),
            'labelled' => $q->whereNotNull('label')->where('label', '!=', ''),
            default => null,
        };
        $total = (clone $q)->count();
        $page = max(1, (int) $request->query('page', 1));
        $rows = $q->orderByDesc('updated_at')->skip(($page - 1) * 50)->take(50)->get();
        $ids = $rows->pluck('id')->all();
        $active = MailFlowRun::whereIn('contactId', $ids)->where('status', 'active')->selectRaw('contactId, COUNT(*) n')->groupBy('contactId')->pluck('n', 'contactId');
        $sent = MailFlowSend::whereIn('contactId', $ids)->where('status', 'sent')->selectRaw('contactId, COUNT(*) n')->groupBy('contactId')->pluck('n', 'contactId');

        return $this->json(true, 'ok', ['total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / 50)), 'people' => $rows->map(fn ($c) => [
            'id' => $c->id, 'email' => $c->email, 'name' => $c->name, 'label' => $c->label, 'source' => $this->sourceLabel($c->sourceType),
            'unsubscribed' => (bool) $c->unsubscribedAt, 'inFlows' => (int) ($active[$c->id] ?? 0), 'emails' => (int) ($sent[$c->id] ?? 0),
            'lastEmail' => optional($c->lastEmailAt)->format('M j, g:i A'), 'since' => optional($c->created_at)->format('M j, Y'),
        ])->values()]);
    }

    private function sourceLabel(?string $type): string
    {
        return match ($type) {
            'sale' => 'Buyer',
            'rg_inquiry' => 'Business inquiry',
            'rg_account' => 'Account on the site',
            CrmFlows::SOURCE_TYPE => 'CRM contact',
            'game_player' => 'Player',
            default => '',
        };
    }

    public function person(Request $request)
    {
        $audience = $this->audience($request);
        $c = MailFlowContact::for($audience)->where('id', (int) $request->query('id'))->first();
        if (! $c) {
            return $this->json(false, 'Not found.', [], 404);
        }
        $flows = MailFlow::where('audience', $audience)->pluck('name', 'id');
        $runs = MailFlowRun::where('contactId', $c->id)->orderByDesc('id')->limit(30)->get();
        $graphs = [];

        return $this->json(true, 'ok', [
            'person' => ['id' => $c->id, 'email' => $c->email, 'name' => $c->name, 'label' => $c->label, 'unsubscribed' => (bool) $c->unsubscribedAt,
                'source' => $this->sourceLabel($c->sourceType), 'data' => collect((array) $c->data)->filter(fn ($v) => is_scalar($v) && ! is_bool($v) && $v !== '')->all()],
            'runs' => $runs->map(function ($r) use ($flows, &$graphs) {
                $g = $graphs[$r->flowId] ??= MailFlowGraph::from((string) MailFlow::where('id', $r->flowId)->value('graph'));

                return ['id' => $r->id, 'flow' => $flows[$r->flowId] ?? 'A deleted flow', 'status' => $r->status, 'step' => $r->status === 'active' ? $g->label($r->stepId) : null,
                    'next' => $r->status === 'active' && $r->nextAt ? $r->nextAt->format('M j, g:i A') : null, 'outcome' => $r->outcome,
                    'entered' => optional($r->enteredAt)->format('M j, Y g:i A'), 'trail' => array_reverse((array) $r->trail)];
            })->values(),
            'sends' => MailFlowSend::where('contactId', $c->id)->orderByDesc('id')->limit(50)->get()->map(fn ($s) => [
                'id' => $s->id, 'subject' => $s->subject, 'status' => $s->status, 'error' => $s->error, 'at' => optional($s->sentAt)->format('M j, g:i A'),
                'opened' => (bool) $s->openedAt, 'clicked' => (bool) $s->clickedAt, 'flow' => $flows[$s->flowId] ?? '',
            ])->values(),
        ]);
    }

    public function subscribe(Request $request)
    {
        $audience = $this->audience($request);
        $c = MailFlowContact::for($audience)->where('id', (int) $request->input('id'))->first();
        if (! $c) {
            return $this->json(false, 'Not found.', [], 404);
        }
        if ($request->boolean('subscribed')) {
            $c->unsubscribedAt = null;
            $c->save();

            return $this->json(true, $c->email . ' gets emails again.');
        }
        $c->unsubscribedAt = now();
        $c->save();
        $n = MailFlows::stopPerson($c, 'Taken off the list by the admin');

        return $this->json(true, $c->email . ' gets no more emails' . ($n ? ' (' . $n . ' flow' . ($n === 1 ? '' : 's') . ' stopped)' : '') . '.');
    }

    public function stopRun(Request $request)
    {
        $audience = $this->audience($request);
        $run = MailFlowRun::where('audience', $audience)->where('id', (int) $request->input('id'))->where('status', 'active')->first();
        if (! $run) {
            return $this->json(false, 'That run is not going.', [], 404);
        }
        $run->status = 'stopped';
        $run->outcome = 'Taken out by the admin';
        $run->endedAt = now();
        $run->nextAt = null;
        $run->note('Taken out by the admin', $run->stepId);
        $run->save();

        return $this->json(true, 'Taken out of the flow.');
    }

    public function send(Request $request)
    {
        $audience = $this->audience($request);
        $s = MailFlowSend::where('audience', $audience)->where('id', (int) $request->query('id'))->first();
        if (! $s) {
            return $this->json(false, 'Not found.', [], 404);
        }
        // shown in a sandboxed frame: the counting pixel and links are taken out so viewing counts nothing
        $html = preg_replace('/<img[^>]+mail-open[^>]*>/i', '', (string) $s->html);
        $html = preg_replace_callback('/href="([^"]*mail-click\?[^"]*)"/i', function ($m) {
            parse_str((string) parse_url(html_entity_decode($m[1]), PHP_URL_QUERY), $q);

            return 'href="' . e((string) ($q['u'] ?? '#')) . '"';
        }, $html);
        $html = preg_replace('/href="[^"]*mail-unsubscribe[^"]*"/i', 'href="#"', $html);

        return $this->json(true, 'ok', ['subject' => $s->subject, 'to' => $s->toEmail, 'at' => optional($s->sentAt)->format('M j, Y g:i A'), 'html' => $html]);
    }

    /** TouristGuide.ph: the latest events the site sent (to see that sign-ups arrive). */
    public function events(Request $request)
    {
        $audience = $this->audience($request);

        return $this->json(true, 'ok', ['events' => MailFlowEvent::where('audience', $audience)->orderByDesc('id')->limit(50)->get()->map(fn ($e) => [
            'type' => $e->type, 'email' => $e->email, 'at' => optional($e->receivedAt)->format('M j, g:i A'), 'note' => $e->note,
        ])->values()]);
    }

    public function saveSettings(Request $request)
    {
        $audience = $this->audience($request);
        $v = Validator::make($request->all(), [
            'sender' => 'required|string|max:20',
            'resendFrom' => 'nullable|string|max:191',
            'fromName' => 'nullable|string|max:120',
            'replyTo' => 'nullable|email|max:191',
            'postalAddress' => 'nullable|string|max:300',
            'about' => 'nullable|string|max:4000',
            'sendFrom' => 'required|integer|min:0|max:23',
            'sendUntil' => 'required|integer|min:1|max:24',
            'dailyCap' => 'required|integer|min:1|max:5000',
            'payLink' => 'nullable|string|max:500',
        ], ['replyTo.email' => 'The reply-to address is not an email address.']);
        if ($v->fails()) {
            return $this->json(false, $v->errors()->first());
        }
        $payLink = trim((string) $request->input('payLink'));
        if ($payLink !== '' && ! preg_match('#^https://[^\s]+$#i', $payLink)) {
            return $this->json(false, 'The payment link must be a full https:// address.');
        }
        $from = trim((string) $request->input('resendFrom'));
        if ($from !== '' && ! filter_var(preg_replace('/^.*<([^>]+)>\s*$/', '$1', $from), FILTER_VALIDATE_EMAIL)) {
            return $this->json(false, 'The Resend From address is not an email address (e.g. hello@touristguide.ph or "TouristGuide.ph <hello@touristguide.ph>").');
        }
        if ((int) $request->input('sendUntil') <= (int) $request->input('sendFrom')) {
            return $this->json(false, 'The sending hours end before they start.');
        }
        if (! array_key_exists((string) $request->input('sender'), MailFlowSender::choices($audience))) {
            return $this->json(false, 'Pick who sends the emails.');
        }
        $s = MailFlows::saveSettings($audience, [
            'sender' => (string) $request->input('sender'), 'resendFrom' => $from, 'fromName' => trim((string) $request->input('fromName')),
            'replyTo' => trim((string) $request->input('replyTo')), 'postalAddress' => trim((string) $request->input('postalAddress')),
            'about' => trim((string) $request->input('about')), 'sendFrom' => (int) $request->input('sendFrom'),
            'sendUntil' => (int) $request->input('sendUntil'), 'dailyCap' => (int) $request->input('dailyCap'),
            'paused' => $request->boolean('paused'),
        ] + (SalesFlows::is($audience) ? ['payLink' => $payLink] : []), Auth::id());
        $who = MailFlowSender::sender($audience, $s);

        return $this->json(true, 'Settings saved.', ['sender' => $who]);
    }

    // ==================== the builder's numbers and words ====================

    private function stats(MailFlow $flow, MailFlowGraph $g): array
    {
        $at = MailFlowRun::where('flowId', $flow->id)->where('status', 'active')->selectRaw('stepId, COUNT(*) n')->groupBy('stepId')->pluck('n', 'stepId');
        $sends = MailFlowSend::where('flowId', $flow->id)->whereIn('status', ['sent', 'failed'])
            ->selectRaw('stepId, SUM(CASE WHEN status = \'sent\' THEN 1 ELSE 0 END) sent, SUM(CASE WHEN status = \'failed\' THEN 1 ELSE 0 END) failed, SUM(CASE WHEN openedAt IS NULL THEN 0 ELSE 1 END) opened, SUM(CASE WHEN clickedAt IS NULL THEN 0 ELSE 1 END) clicked')
            ->groupBy('stepId')->get()->keyBy('stepId');
        $nodes = [];
        foreach ($g->nodes() as $id => $n) {
            $parts = [];
            if ($n['kind'] === 'start') {
                $in = MailFlowRun::where('flowId', $flow->id)->count();
                $parts[] = $in . ' went in';
            }
            if ($n['kind'] === 'email' && ($row = $sends[$id] ?? null)) {
                $parts[] = (int) $row->sent . ' sent';
                if ((int) $row->sent > 0) {
                    $parts[] = (int) $row->opened . ' opened';
                    $parts[] = (int) $row->clicked . ' clicked';
                }
                if ((int) $row->failed > 0) {
                    $parts[] = (int) $row->failed . ' failed';
                }
            }
            if (($here = (int) ($at[$id] ?? 0)) > 0) {
                $parts[] = $here . ' here';
            }
            if ($parts) {
                $nodes[$id] = ['text' => implode(' · ', $parts)];
            }
        }

        return ['nodes' => $nodes];
    }

    private function context(string $audience): array
    {
        $a = MailFlows::audience($audience);
        $opts = fn (array $m) => collect($m)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all();

        return [
            'audience' => $audience,
            'name' => $a['name'],
            'triggers' => $opts($a['triggers']),
            'eventTriggers' => MailFlows::EVENT_TRIGGERS,
            'segments' => $opts($a['segments']),
            'conditions' => $opts($a['conditions']),
            'tokens' => $a['tokens'],
            'ai' => MailFlowAi::available(),
            // Sales & Orders: the Start step's sales fields
            'sales' => ! empty($a['sales']),
            'itemTypes' => ! empty($a['sales']) ? array_merge([['value' => '', 'label' => 'Every item']], $opts($a['itemTypes'])) : [],
            // CRM: the Start step's tag and where new contacts come from
            'crm' => ! empty($a['crm']),
            'tags' => ! empty($a['crm']) ? CrmFlows::tagOptions() : [],
            'sources' => ! empty($a['crm']) ? $opts(CrmFlows::SOURCES) : [],
            'crmUrl' => ! empty($a['crm']) ? route('crm.contacts') : null,
        ];
    }

    /** Sales & Orders' companies for the pills above their flows: name, address, how many flows are on, what to keep in mind. */
    private function salesCompanies(): array
    {
        $on = MailFlow::active()->whereIn('audience', array_keys(SalesFlows::COMPANIES))->where('isOn', true)
            ->selectRaw('audience, COUNT(*) n')->groupBy('audience')->pluck('n', 'audience');
        $out = [];
        foreach (SalesFlows::COMPANIES as $key => $c) {
            $a = SalesFlows::audience($key);
            $out[] = ['key' => $key, 'name' => $c['name'], 'url' => route($a['routes'] . '-flows'), 'on' => (int) ($on[$key] ?? 0),
                'color' => $a['color'], 'note' => SalesFlows::note($key)];
        }

        return $out;
    }

    private function setup(string $audience): array
    {
        $who = MailFlowSender::sender($audience);

        return ['sender' => $who['type'] ? $who['label'] : null, 'problem' => $who['type'] ? null : $who['problem'], 'ai' => MailFlowAi::available(),
            'paused' => MailFlows::settings($audience)['paused'],
            'lastEvent' => $audience === 'touristguide' ? optional(MailFlowEvent::where('audience', $audience)->where('type', '!=', 'inquiry')->max('receivedAt'), fn ($d) => \Illuminate\Support\Carbon::parse($d)->diffForHumans()) : null];
    }
}
