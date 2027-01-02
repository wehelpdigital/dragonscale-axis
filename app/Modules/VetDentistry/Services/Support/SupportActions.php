<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Models\User;
use App\Modules\VetDentistry\Models\VdSupportAction;
use App\Modules\VetDentistry\Models\VdSupportEvent;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\Keap\KeapClient;
use App\Modules\VetDentistry\Services\Keap\KeapError;
use App\Modules\VetDentistry\Services\WordPress\WpError;
use Carbon\Carbon;

/**
 * The changes Email support can make, each only after a person approved it (the AI only proposes):
 * a fixed list, nothing else. Each runs once: it is marked running before the call (an update that
 * only one request can win), then done, failed (the other side said no: it can be tried again) or
 * unknown (no answer: look in Keap or on the course site before trying again). Every result is on the
 * ticket's timeline (or the explorer's log when there is no ticket).
 *
 * params: keap kinds carry contactId (and tagId / campaignId + sequenceId / title + text), course
 * kinds carry email and courseId; names (tagName, courseTitle, …) are kept for the words only.
 */
final class SupportActions
{
    public const KINDS = [
        'keap_apply_tag' => 'Apply a Keap tag',
        'keap_remove_tag' => 'Remove a Keap tag',
        'keap_add_to_sequence' => 'Add to a Keap campaign sequence',
        'keap_add_note' => 'Add a note in Keap',
        'wp_enroll' => 'Give course access',
        'wp_unenroll' => 'Remove course access',
        'wp_sync_tags' => 'Course site: read the Keap tags again',
        'include_password_link' => 'Put the password link in the reply',
        'set_status' => 'Set the ticket\'s status',
    ];

    /** A proposal (or a person's own change) waiting for approval. */
    public static function propose(?VdSupportTicket $t, string $kind, array $params, string $why = '', string $by = 'ai', ?int $draftId = null, ?int $userId = null): VdSupportAction
    {
        return VdSupportAction::create([
            'ticketId' => $t?->id, 'draftId' => $draftId, 'kind' => $kind, 'params' => $params, 'label' => self::label($kind, $params),
            'why' => $why !== '' ? mb_substr($why, 0, 1000) : null, 'status' => 'proposed', 'proposedBy' => $by, 'createdBy' => $userId, 'delete_status' => 'active',
        ]);
    }

    /** A person's own change (the explorer, the access checker, the ticket's panels): the click is the approval. */
    public static function runNow(?VdSupportTicket $t, string $kind, array $params, User $by, string $why = ''): VdSupportAction
    {
        $a = self::propose($t, $kind, $params, $why, 'person', null, $by->id);

        return self::run($a, $by);
    }

    public static function label(string $kind, array $p): string
    {
        $tag = trim(($p['tagName'] ?? '') !== '' ? '"' . $p['tagName'] . '" (' . ($p['tagId'] ?? '') . ')' : 'tag ' . ($p['tagId'] ?? ''));
        $course = ($p['courseTitle'] ?? '') !== '' ? '"' . $p['courseTitle'] . '"' : 'course ' . ($p['courseId'] ?? '');
        $contact = 'Keap contact ' . ($p['contactId'] ?? '');

        return match ($kind) {
            'keap_apply_tag' => 'Apply the Keap tag ' . $tag . ' to ' . $contact,
            'keap_remove_tag' => 'Remove the Keap tag ' . $tag . ' from ' . $contact,
            'keap_add_to_sequence' => 'Add ' . $contact . ' to the sequence "' . ($p['sequenceName'] ?? $p['sequenceId'] ?? '') . '" of the campaign "' . ($p['campaignName'] ?? $p['campaignId'] ?? '') . '"',
            'keap_add_note' => 'Add a note to ' . $contact . ': "' . mb_substr((string) ($p['title'] ?? ''), 0, 80) . '"',
            'wp_enroll' => 'Give ' . ($p['email'] ?? '') . ' access to ' . $course,
            'wp_unenroll' => 'Remove ' . ($p['email'] ?? '') . '\'s access to ' . $course,
            'wp_sync_tags' => 'Ask the course site to read ' . ($p['email'] ?? '') . '\'s Keap tags again',
            'include_password_link' => 'Put a link to set a new password in the reply (made for ' . ($p['email'] ?? 'the customer') . ' when it is sent)',
            'set_status' => 'Set the ticket to ' . (VdSupportTicket::STATUSES[$p['status'] ?? ''] ?? ($p['status'] ?? '')),
            default => $kind,
        };
    }

    /** Whether the params have what the kind needs (ids are digits). */
    public static function wellFormed(string $kind, array $p): bool
    {
        $digits = fn ($v) => is_scalar($v) && preg_match('/^\d{1,20}$/', (string) $v);

        return match ($kind) {
            'keap_apply_tag', 'keap_remove_tag' => $digits($p['contactId'] ?? null) && $digits($p['tagId'] ?? null),
            'keap_add_to_sequence' => $digits($p['contactId'] ?? null) && $digits($p['campaignId'] ?? null) && $digits($p['sequenceId'] ?? null),
            'keap_add_note' => $digits($p['contactId'] ?? null) && trim((string) ($p['title'] ?? '') . (string) ($p['text'] ?? '')) !== '',
            'wp_enroll', 'wp_unenroll' => filter_var($p['email'] ?? '', FILTER_VALIDATE_EMAIL) && $digits($p['courseId'] ?? null),
            'wp_sync_tags', 'include_password_link' => (bool) filter_var($p['email'] ?? '', FILTER_VALIDATE_EMAIL),
            'set_status' => array_key_exists((string) ($p['status'] ?? ''), VdSupportTicket::STATUSES),
            default => false,
        };
    }

    /** Approve and run one action. Never twice: only a proposed or failed action can start. */
    public static function run(VdSupportAction $a, User $by, bool $again = false): VdSupportAction
    {
        $from = $again ? ['proposed', 'failed', 'unknown'] : ['proposed', 'failed'];
        $now = Carbon::now('Asia/Manila');
        $won = VdSupportAction::whereKey($a->id)->where('delete_status', 'active')->whereIn('status', $from)
            ->update(['status' => 'running', 'approvedBy' => $by->id, 'approvedAt' => $now, 'error' => null, 'updated_at' => $now]);
        $a->refresh();
        if (! $won) {
            throw new \RuntimeException($a->status === 'done' ? 'This was done already.' : ($a->status === 'running' ? 'This is being done right now.' : 'This cannot be done now (it is ' . $a->status . ').'));
        }
        $t = $a->ticketId ? VdSupportTicket::find($a->ticketId) : null;
        VdSupportEvent::log($a->ticketId, 'action_ok', $by->name . ' approved: ' . $a->label, ['actionId' => $a->id], $by->id);

        try {
            if (! self::wellFormed($a->kind, (array) $a->params)) {
                throw new \InvalidArgumentException('This change is missing what it needs (an id or an email).');
            }
            $result = self::execute($a, $t, $by);
            $a->forceFill(['status' => 'done', 'result' => $result, 'doneAt' => Carbon::now('Asia/Manila')])->save();
            VdSupportEvent::log($a->ticketId, 'action_done', 'Done: ' . $a->label . (isset($result['said']) ? ' (' . $result['said'] . ')' : ''), ['actionId' => $a->id], $by->id);
        } catch (KeapError $e) {
            self::failed($a, $e->unclear() ? 'unknown' : 'failed', $e->getMessage() . ($e->unclear() ? ' Look at the contact in Keap before trying again.' : ''), $by);
        } catch (WpError $e) {
            $unclear = $e->reason === 'no_answer';
            self::failed($a, $unclear ? 'unknown' : 'failed', 'The course site: ' . $e->getMessage() . ($unclear ? ' Look on the course site before trying again.' : ''), $by);
        } catch (\Throwable $e) {
            self::failed($a, 'failed', $e->getMessage(), $by);
        }

        return $a->refresh();
    }

    public static function reject(VdSupportAction $a, User $by, string $why = ''): void
    {
        $won = VdSupportAction::whereKey($a->id)->whereIn('status', ['proposed', 'failed', 'unknown'])->update(['status' => 'rejected', 'updated_at' => Carbon::now('Asia/Manila')]);
        if ($won) {
            VdSupportEvent::log($a->ticketId, 'action_no', $by->name . ' rejected: ' . $a->label . ($why !== '' ? ' (' . $why . ')' : ''), ['actionId' => $a->id], $by->id);
        }
    }

    /** "It was done after all" for an unknown one the person checked. */
    public static function markDone(VdSupportAction $a, User $by): void
    {
        $won = VdSupportAction::whereKey($a->id)->where('status', 'unknown')->update(['status' => 'done', 'doneAt' => Carbon::now('Asia/Manila'), 'updated_at' => Carbon::now('Asia/Manila')]);
        if ($won) {
            VdSupportEvent::log($a->ticketId, 'action_done', $by->name . ' checked it was done: ' . $a->label, ['actionId' => $a->id], $by->id);
        }
    }

    private static function failed(VdSupportAction $a, string $status, string $why, User $by): void
    {
        $a->forceFill(['status' => $status, 'error' => mb_substr($why, 0, 1000)])->save();
        VdSupportEvent::log($a->ticketId, 'action_fail', ($status === 'unknown' ? 'Not sure it was done: ' : 'Not done: ') . $a->label . '. ' . $why, ['actionId' => $a->id], $by->id);
    }

    private static function execute(VdSupportAction $a, ?VdSupportTicket $t, User $by): array
    {
        $p = (array) $a->params;
        $note = 'DS AXIS' . ($t ? ' ticket ' . $t->number : '') . ', approved by ' . $by->name;

        switch ($a->kind) {
            case 'keap_apply_tag':
                $r = KeapClient::make()->applyTag((string) $p['contactId'], (string) $p['tagId']);
                if (! empty($p['email'])) {
                    SupportCourse::forget((string) $p['email']);
                }

                return ['said' => $r['result'] ?? 'SUCCESS'];
            case 'keap_remove_tag':
                KeapClient::make()->removeTag((string) $p['contactId'], (string) $p['tagId']);

                return ['said' => 'removed'];
            case 'keap_add_to_sequence':
                $r = KeapClient::make()->addToSequence((string) $p['campaignId'], (string) $p['sequenceId'], (string) $p['contactId']);

                return ['said' => $r['result'] === 'ALREADY_IN_SEQUENCE' ? 'they were in it already' : 'added'];
            case 'keap_add_note':
                $r = KeapClient::make()->addNote((string) $p['contactId'], (string) ($p['title'] ?? ''), (string) ($p['text'] ?? '') . "\n\n(" . $note . ')');

                return ['said' => 'note added', 'noteId' => $r['id'] ?? ''];
            case 'wp_enroll':
                $r = SupportCourse::enroll((string) $p['email'], (int) $p['courseId'], $note);

                return ['said' => ! empty($r['already']) ? 'they had access already' : 'access given'];
            case 'wp_unenroll':
                SupportCourse::unenroll((string) $p['email'], (int) $p['courseId'], $note);

                return ['said' => 'access removed'];
            case 'wp_sync_tags':
                $r = SupportCourse::syncTags((string) $p['email']);
                $open = array_column(array_filter((array) ($r['courses'] ?? []), fn ($c) => ! empty($c['access'])), 'title');

                return ['said' => ($r['tags'] ?? null) === null ? 'the course site has no tag sync' : 'tags read again' . ($open ? '; can open: ' . implode(', ', $open) : '')];
            case 'include_password_link':
                if ($t && ($d = SupportTickets::currentDraft($t)) && ! str_contains((string) $d->body, SupportMerge::PASSWORD) && in_array($d->status, ['draft', 'failed'], true)) {
                    $d->forceFill(['body' => rtrim((string) $d->body) . "\n\nYou can set a new password here (the link works for 24 hours):\n" . SupportMerge::PASSWORD])->save();
                }

                return ['said' => 'the link is made when the reply is sent'];
            case 'set_status':
                if ($t) {
                    SupportTickets::setStatus($t, (string) $p['status'], $by->id);
                }

                return ['said' => 'status set'];
        }

        throw new \InvalidArgumentException('Unknown change: ' . $a->kind);
    }
}
