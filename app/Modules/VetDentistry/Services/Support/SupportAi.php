<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Models\User;
use App\Modules\VetDentistry\Models\VdSupportAction;
use App\Modules\VetDentistry\Models\VdSupportDraft;
use App\Modules\VetDentistry\Models\VdSupportEvent;
use App\Modules\VetDentistry\Models\VdSupportMessage;
use App\Modules\VetDentistry\Models\VdSupportPrompt;
use App\Modules\VetDentistry\Models\VdSupportTemplate;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\Keap\KeapClient;
use App\Services\Studio\StudioText;
use Carbon\Carbon;
use RuntimeException;

/**
 * The AI writer (the shared key of Studio > Settings > AI, through StudioText), in two steps:
 *
 *   1. research: it reads the thread and the team's prompts and names the read-only lookups it needs
 *      (SupportLookups::TOOLS); DS AXIS runs them, at most a few, and keeps them on the draft;
 *   2. write: it writes the reply and proposes changes from a fixed list (SupportActions::KINDS), each
 *      with why. Every id in a proposed change is checked against what the lookups returned: a tag,
 *      campaign sequence, course or contact no lookup found is left out (and said so).
 *
 * The draft waits for a person: nothing is sent and nothing changes until someone approves it.
 */
final class SupportAi
{
    private const STALE_MINUTES = 5;

    public static function available(): bool
    {
        return StudioText::available();
    }

    /**
     * Write a draft for the ticket. $note: what the person wants different ("be shorter").
     *
     * @throws RuntimeException with plain words
     */
    public static function draft(VdSupportTicket $t, ?User $by = null, ?string $note = null): VdSupportDraft
    {
        if (! self::available()) {
            throw new RuntimeException('The AI has no key: add one in Studio > Settings > AI (Claude, OpenAI or Gemini).');
        }
        $now = Carbon::now('Asia/Manila');
        $won = VdSupportTicket::whereKey($t->id)->where(fn ($q) => $q->whereNull('aiState')->orWhere('aiState', '!=', 'working')
            ->orWhere('aiStartedAt', '<', $now->copy()->subMinutes(self::STALE_MINUTES)))
            ->update(['aiState' => 'working', 'aiStartedAt' => $now, 'aiError' => null]);
        if (! $won) {
            throw new RuntimeException('The AI is writing for this ticket already. Wait a moment.');
        }
        $t->refresh();
        $lastIn = VdSupportMessage::active()->where('ticketId', $t->id)->where('kind', 'in')->orderByDesc('id')->value('id');
        $note = trim((string) $note);

        try {
            $thread = self::thread($t);
            $teach = self::prompts();
            $ctx = ['customerEmail' => strtolower((string) $t->customerEmail), 'emails' => self::emailsIn($t), 'done' => [], 'contactId' => null];

            // 1. research
            $plan = self::research($t, $thread, $teach, $note);
            $done = [];
            foreach ($plan['lookups'] as [$tool, $args]) {
                $ctx['done'] = $done;
                $item = SupportLookups::run($tool, $args, $ctx);
                $done[] = $item;
                if ($item['ok'] && $tool === 'keap_find_contact' && ! $ctx['contactId'] && ! empty($item['data'][0]['id']) && ($item['args']['email'] ?? '') === $ctx['customerEmail']) {
                    $ctx['contactId'] = (string) $item['data'][0]['id'];
                }
            }

            // 2. write
            $answer = self::write($t, $thread, $teach, $done, $note);
            [$actions, $left] = self::validate($answer['actions'], $done, $t, $ctx);
            foreach ($left as $why) {
                $done[] = ['tool' => 'check', 'args' => [], 'ok' => false, 'summary' => 'Left out: ' . $why, 'data' => null, 'error' => null];
            }

            // the new draft replaces the AI's earlier one (a person's draft is kept unless a person asked for this one)
            foreach (VdSupportDraft::active()->where('ticketId', $t->id)->where('status', 'draft')->when(! $by, fn ($q) => $q->where('source', 'ai'))->get() as $old) {
                $old->forceFill(['status' => 'discarded'])->save();
                VdSupportAction::where('draftId', $old->id)->where('status', 'proposed')->update(['status' => 'rejected', 'error' => 'Replaced by a new draft.']);
            }
            $draft = VdSupportDraft::create([
                'ticketId' => $t->id, 'source' => 'ai', 'status' => 'draft', 'subject' => SupportTickets::outSubject($t),
                'body' => $answer['reply'], 'summary' => $answer['summary'] ?: null, 'research' => array_map(fn ($i) => array_diff_key($i, ['data' => 1]) + ['data' => self::keepData($i)], $done),
                'note' => $note !== '' ? mb_substr($note, 0, 500) : null, 'forMessage' => $lastIn, 'createdBy' => $by?->id, 'delete_status' => 'active',
            ]);
            foreach ($actions as $a) {
                SupportActions::propose($t, $a['kind'], $a['params'], $a['why'], 'ai', $draft->id, $by?->id);
            }
            $t->forceFill(['aiState' => 'drafted', 'aiForMessage' => $lastIn, 'aiError' => null])->save();
            VdSupportEvent::log($t->id, 'ai_draft', ($by ? $by->name . ' asked the AI: ' : '') . 'the AI wrote a reply' . ($actions ? ' and proposed ' . count($actions) . ' change' . (count($actions) === 1 ? '' : 's') : '')
                . ' after ' . count(array_filter($done, fn ($i) => $i['tool'] !== 'check')) . ' lookup' . (count($done) === 1 ? '' : 's') . '. It waits for approval.' . ($note !== '' ? ' Note: "' . mb_substr($note, 0, 120) . '"' : ''),
                ['draftId' => $draft->id], $by?->id);

            return $draft;
        } catch (\Throwable $e) {
            $t->forceFill(['aiState' => 'failed', 'aiForMessage' => $lastIn, 'aiError' => mb_substr($e->getMessage(), 0, 500)])->save();
            VdSupportEvent::log($t->id, 'ai_failed', 'The AI could not write a reply: ' . mb_substr($e->getMessage(), 0, 300), [], $by?->id);
            throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e);
        }
    }

    // ---------------------------------------------------------------- step 1

    /** @return array{lookups: array<int, array{0: string, 1: array}>, why: string} */
    private static function research(VdSupportTicket $t, string $thread, string $teach, string $note): array
    {
        $keap = KeapClient::configured();
        $course = SupportCourse::site() !== null;
        $max = max(1, min(10, (int) SupportSettings::get('ai.maxLookups', 6)));
        $tools = [];
        foreach (SupportLookups::TOOLS as $name => $def) {
            if ((str_starts_with($name, 'keap_') && ! $keap) || (str_starts_with($name, 'wp_') && ! $course)) {
                continue;
            }
            $tools[] = '- ' . $name . ' ' . json_encode((object) array_fill_keys($def['args'], '…')) . ': ' . $def['about'];
        }
        $lookups = [];
        if ($tools) {
            $system = 'You help the support team of ' . config('vetdentistry.company.name') . ' answer a customer\'s email. Before the reply is written, decide what to look up. '
                . 'The lookups only read; nothing changes. The lookups you can ask for:' . "\n" . implode("\n", $tools) . "\n\n"
                . 'Ask only for what this email needs, at most ' . $max . '. Emails: only the customer\'s (' . $t->customerEmail . ') or one written in the emails. '
                . 'The team\'s instructions below say where to look for what. '
                . 'Answer with JSON only: {"lookups":[{"tool":"…","args":{…}}],"why":"one short sentence"}';
            $user = $teach . "\n\n" . $thread . ($note !== '' ? "\n\nA note from the team for this reply: " . $note : '');
            $json = self::object(StudioText::complete($system, $user, 700, 0.2, [], 90, 'low'));
            foreach ((array) ($json['lookups'] ?? []) as $l) {
                $tool = is_array($l) ? (string) ($l['tool'] ?? '') : '';
                if (isset(SupportLookups::TOOLS[$tool]) && ! ((str_starts_with($tool, 'keap_') && ! $keap) || (str_starts_with($tool, 'wp_') && ! $course))) {
                    $lookups[] = [$tool, is_array($l['args'] ?? null) ? $l['args'] : []];
                }
            }
        }
        // the customer's own contact and account first: most answers and every change need them
        $first = [];
        if ($keap && ! self::has($lookups, 'keap_find_contact', $t->customerEmail)) {
            $first[] = ['keap_find_contact', ['email' => $t->customerEmail]];
        }
        if ($course && ! self::has($lookups, 'wp_user_lookup', $t->customerEmail)) {
            $first[] = ['wp_user_lookup', ['email' => $t->customerEmail]];
        }
        $lookups = array_merge($first, $lookups);
        usort($lookups, fn ($a, $b) => self::rank($a[0]) <=> self::rank($b[0]));
        $seen = [];
        $out = [];
        foreach ($lookups as $l) {
            $sig = $l[0] . json_encode($l[1]);
            if (! isset($seen[$sig])) {
                $seen[$sig] = true;
                $out[] = $l;
            }
        }

        return ['lookups' => array_slice($out, 0, max($max, count($first))), 'why' => (string) ($json['why'] ?? '')];
    }

    private static function has(array $lookups, string $tool, string $email): bool
    {
        foreach ($lookups as [$name, $args]) {
            if ($name === $tool && strtolower((string) ($args['email'] ?? $email)) === strtolower($email)) {
                return true;
            }
        }

        return false;
    }

    private static function rank(string $tool): int
    {
        return ['keap_find_contact' => 0, 'wp_user_lookup' => 1, 'keap_contact' => 2][$tool] ?? 5;
    }

    // ---------------------------------------------------------------- step 2

    /** @return array{reply: string, summary: string, actions: array} */
    private static function write(VdSupportTicket $t, string $thread, string $teach, array $done, string $note): array
    {
        $kinds = [
            'keap_apply_tag {"tagId":"…","contactId":"…"}: apply a tag (contactId may be left out: the customer\'s contact)',
            'keap_remove_tag {"tagId":"…","contactId":"…"}: remove a tag the contact has',
            'keap_add_to_sequence {"campaignId":"…","sequenceId":"…","contactId":"…"}: put the contact in a campaign sequence',
            'keap_add_note {"title":"…","text":"…","contactId":"…"}: a note on the Keap contact',
            'wp_enroll {"courseId":123}: give course access on the course site directly',
            'wp_unenroll {"courseId":123}: remove course access',
            'wp_sync_tags {}: the course site reads the customer\'s Keap tags again (after a tag change, so access follows the tag)',
            'include_password_link {}: DS AXIS makes a link to set a new password and puts it where the reply says {password_link}',
            'set_status {"status":"waiting|solved|open"}: the ticket\'s status after the reply',
        ];
        $system = 'You write the support team\'s reply to a customer of ' . config('vetdentistry.company.name') . ', and propose the changes the reply needs. '
            . 'A person reads the reply and each change and approves them before anything happens; write the reply as it will read once the changes you propose are done.' . "\n\n"
            . "Rules:\n- Plain text with blank lines between paragraphs. No Markdown, no subject line, no signature (it is added).\n"
            . "- Greet the customer by first name. Be short and warm.\n"
            . "- Use only facts from the emails and the lookups. If something is unclear, ask the customer.\n"
            . "- Never write a password or a login or reset link yourself. When they need to set a password, write {password_link} where the link goes and propose include_password_link.\n"
            . "- You may use these merge fields: {customer.first_name}, {customer.email}, {ticket.number}, {company.name}, {course.list}.\n"
            . "- Follow the team's instructions.\n\n"
            . "Changes you may propose (only these, only with ids the lookups returned):\n- " . implode("\n- ", $kinds) . "\n\n"
            . 'Answer with JSON only: {"summary":"what the customer needs, one line","reply":"…","actions":[{"kind":"…","params":{…},"why":"…"}]}';
        $templates = VdSupportTemplate::active()->where('isOn', true)->orderBy('templateOrder')->orderBy('id')->limit(12)->get();
        $tpl = $templates->isEmpty() ? '' : "\n\nThe team's templates (you may base the reply on one):\n" . $templates->map(fn ($x) => '### ' . $x->name . "\n" . mb_substr((string) $x->body, 0, 700))->implode("\n");
        $user = $teach . "\n\n" . $thread . "\n\nWhat the lookups returned:\n" . SupportLookups::forAi($done) . $tpl
            . ($note !== '' ? "\n\nA note from the team for this reply (follow it): " . $note : '');
        $json = self::object(StudioText::complete($system, $user, 1600, 0.4, [], 120, 'medium'));
        $reply = trim((string) ($json['reply'] ?? ''));
        if ($reply === '') {
            throw new RuntimeException('The AI did not write a reply. Try again.');
        }

        return ['reply' => mb_substr(self::plain($reply), 0, 8000), 'summary' => mb_substr(trim((string) ($json['summary'] ?? '')), 0, 400),
            'actions' => array_values(array_filter((array) ($json['actions'] ?? []), 'is_array'))];
    }

    /**
     * Keep only the changes whose ids the lookups found.
     *
     * @return array{0: array<int, array{kind: string, params: array, why: string}>, 1: string[]}
     */
    public static function validate(array $proposed, array $done, VdSupportTicket $t, array $ctx): array
    {
        $k = SupportLookups::known($done);
        $keep = [];
        $left = [];
        $names = [];
        try {
            if (KeapClient::configured()) {
                foreach (KeapClient::make()->tags() as $tag) {
                    $names[$tag['id']] = $tag['name'];
                }
            }
        } catch (\Throwable $e) {
            // names are for the words only
        }
        $wpEmail = array_key_first($k['wpUsers']);
        $contact = function ($p) use ($k, $ctx) {
            $id = trim((string) ($p['contactId'] ?? ''));
            if ($id === '') {
                $id = (string) ($ctx['contactId'] ?? '') ?: (count($k['contacts']) === 1 ? (string) array_key_first($k['contacts']) : '');
            }

            return $id !== '' && isset($k['contacts'][$id]) ? $id : null;
        };
        foreach ($proposed as $a) {
            $kind = (string) ($a['kind'] ?? '');
            $p = is_array($a['params'] ?? null) ? $a['params'] : [];
            $why = mb_substr(trim((string) ($a['why'] ?? '')), 0, 500);
            $label = SupportActions::KINDS[$kind] ?? $kind;
            if (! isset(SupportActions::KINDS[$kind])) {
                $left[] = 'a change DS AXIS does not make ("' . mb_substr($kind, 0, 40) . '").';
                continue;
            }
            $params = null;
            $reason = null;
            switch ($kind) {
                case 'keap_apply_tag':
                case 'keap_remove_tag':
                    $cid = $contact($p);
                    $tid = trim((string) ($p['tagId'] ?? ''));
                    if (! $cid) {
                        $reason = 'no Keap contact was found for it';
                    } elseif ($tid === '' || ! array_key_exists($tid, $k['tags'])) {
                        $reason = 'tag ' . ($tid ?: '(none)') . ' was not in what the lookups returned';
                    } elseif ($kind === 'keap_remove_tag' && isset($k['contactTags'][$cid]) && ! isset($k['contactTags'][$cid][$tid])) {
                        $reason = 'the contact does not have tag ' . $tid;
                    } elseif ($kind === 'keap_remove_tag' && ! isset($k['contactTags'][$cid])) {
                        $reason = 'the contact\'s tags were not looked up';
                    } else {
                        $params = ['contactId' => $cid, 'tagId' => $tid, 'tagName' => ($k['tags'][$tid] ?: ($names[$tid] ?? '')), 'email' => (string) $t->customerEmail];
                    }
                    break;
                case 'keap_add_to_sequence':
                    $cid = $contact($p);
                    $key = trim((string) ($p['campaignId'] ?? '')) . '/' . trim((string) ($p['sequenceId'] ?? ''));
                    if (! $cid) {
                        $reason = 'no Keap contact was found for it';
                    } elseif (! isset($k['sequences'][$key])) {
                        $reason = 'campaign sequence ' . $key . ' was not in what the lookups returned';
                    } else {
                        $params = ['contactId' => $cid] + $k['sequences'][$key];
                    }
                    break;
                case 'keap_add_note':
                    $cid = $contact($p);
                    $text = mb_substr(trim((string) ($p['text'] ?? '')), 0, 3000);
                    $title = mb_substr(trim((string) ($p['title'] ?? '')), 0, 200) ?: 'Support ' . $t->number;
                    if (! $cid) {
                        $reason = 'no Keap contact was found for it';
                    } elseif ($text === '') {
                        $reason = 'the note had no words';
                    } else {
                        $params = ['contactId' => $cid, 'title' => $title, 'text' => $text];
                    }
                    break;
                case 'wp_enroll':
                case 'wp_unenroll':
                    $course = trim((string) ($p['courseId'] ?? ''));
                    if (! $wpEmail) {
                        $reason = 'the course site has no account for the customer (or it was not looked up)';
                    } elseif (! isset($k['courses'][$course])) {
                        $reason = 'course ' . ($course ?: '(none)') . ' was not in what the lookups returned';
                    } else {
                        $params = ['email' => $wpEmail, 'courseId' => (int) $course, 'courseTitle' => $k['courses'][$course]];
                    }
                    break;
                case 'wp_sync_tags':
                case 'include_password_link':
                    if (! $wpEmail) {
                        $reason = 'the course site has no account for the customer (or it was not looked up)';
                    } else {
                        $params = ['email' => $wpEmail];
                    }
                    break;
                case 'set_status':
                    $status = strtolower(trim((string) ($p['status'] ?? '')));
                    if (! in_array($status, ['open', 'waiting', 'solved', 'closed'], true)) {
                        $reason = 'not a status';
                    } else {
                        $params = ['status' => $status];
                    }
                    break;
            }
            if ($params === null) {
                $left[] = $label . ': ' . $reason . '.';
                continue;
            }
            $sig = $kind . json_encode($params);
            if (! isset($keep[$sig])) {
                $keep[$sig] = ['kind' => $kind, 'params' => $params, 'why' => $why];
            }
        }

        return [array_values($keep), $left];
    }

    // ---------------------------------------------------------------- what the AI reads

    /** The emails, oldest first (the last 10; long ones cut, earlier quotes left out). */
    public static function thread(VdSupportTicket $t): string
    {
        $msgs = VdSupportMessage::active()->where('ticketId', $t->id)->orderByDesc('id')->limit(10)->get()->reverse();
        $out = ['Ticket ' . $t->number . ' from ' . ($t->customerName ? $t->customerName . ' <' . $t->customerEmail . '>' : $t->customerEmail) . '. Subject: ' . $t->subject . '. Status: ' . $t->status . '.', ''];
        foreach ($msgs as $m) {
            $who = match ($m->kind) {
                'in' => 'The customer (' . $m->fromEmail . ')',
                'out' => 'Our team',
                default => 'An internal note of our team (the customer never saw it)',
            };
            $text = SupportHtml::withoutQuotes(SupportHtml::text($m->bodyText, $m->bodyHtml));
            $out[] = '--- ' . $who . ', ' . optional($m->at ?? $m->created_at)->format('Y-m-d H:i') . ":\n" . mb_substr($text, 0, 2500);
        }

        return implode("\n", $out);
    }

    /** The switched-on prompts: the "About us and our tone" entry, then the instructions, in order. */
    public static function prompts(): string
    {
        $rows = VdSupportPrompt::active()->where('isOn', true)->orderByRaw("case when kind = 'about' then 0 else 1 end")->orderBy('promptOrder')->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return 'The team\'s instructions: none yet.';
        }
        $out = [];
        $n = 0;
        foreach ($rows as $p) {
            if ($p->kind === 'about') {
                $out[] = 'About us and our tone (' . $p->title . "):\n" . trim((string) $p->doText) . (trim((string) $p->avoidText) !== '' ? "\nNever: " . trim((string) $p->avoidText) : '');
                continue;
            }
            $n++;
            $lines = [$n . '. ' . $p->title];
            foreach (['whenText' => 'When it applies', 'lookText' => 'What to look up and where', 'doText' => 'What to do', 'avoidText' => 'Never'] as $col => $label) {
                if (trim((string) $p->{$col}) !== '') {
                    $lines[] = '   ' . $label . ': ' . trim((string) $p->{$col});
                }
            }
            $out[] = implode("\n", $lines);
        }

        return "The team's instructions for support (follow them):\n" . implode("\n\n", $out);
    }

    /** The email addresses written in the customer's emails (they may use another address for their account). */
    public static function emailsIn(VdSupportTicket $t): array
    {
        $text = VdSupportMessage::active()->where('ticketId', $t->id)->where('kind', 'in')->orderByDesc('id')->limit(10)->pluck('bodyText')->implode("\n");
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $text, $m);
        $own = SupportSettings::address();

        return array_values(array_unique(array_filter(array_map('strtolower', $m[0] ?? []), fn ($e) => $e !== $own)));
    }

    /** What of a lookup is kept on the draft for the page (the rest is already in its summary). */
    private static function keepData(array $item)
    {
        if (empty($item['ok'])) {
            return null;
        }
        $json = json_encode($item['data']);

        return $json !== false && strlen($json) <= 20000 ? $item['data'] : null;
    }

    /** The JSON object in an answer (StudioText::json reads lists first, which would take an object's inner list). */
    public static function object(string $text): array
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $text, $m)) {
            $text = trim($m[1]);
        }
        $json = json_decode($text, true);
        if (! is_array($json)) {
            $start = strpos($text, '{');
            $end = strrpos($text, '}');
            $json = $start !== false && $end > $start ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
        }
        if (! is_array($json) || array_is_list($json)) {
            throw new RuntimeException('The AI\'s answer could not be read. Try again.');
        }

        return $json;
    }

    /** No Markdown in an email: **bold**, # headings and [words](links) made plain. */
    private static function plain(string $text): string
    {
        $text = preg_replace('/\*\*(.+?)\*\*/s', '$1', $text);
        $text = preg_replace('/^#{1,6}\s+/m', '', (string) $text);
        $text = preg_replace('/\[([^\]]+)\]\((https?:[^)]+)\)/', '$1 ($2)', (string) $text);

        return trim((string) $text);
    }
}
