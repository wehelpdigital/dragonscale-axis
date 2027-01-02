<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Modules\VetDentistry\Models\VdSupportDraft;
use App\Modules\VetDentistry\Models\VdSupportMessage;
use App\Modules\VetDentistry\Models\VdSupportSeen;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Email support's minute (vd:run): read the support mailbox, mark sends cut off half way as
 * "unknown", and (when Settings says so) let the AI write drafts for a few new emails. Nothing is
 * ever sent from here: every reply and change waits for a person.
 */
final class SupportWorker
{
    public const READ_LIMIT = 30;

    public static function minute(Carbon $now): string
    {
        if (! Schema::hasTable('vd_support_tickets')) {
            return 'not installed (migrate)';
        }
        $lock = Cache::lock('vd.support.minute', 240);
        if (! $lock->get()) {
            return 'still busy with the last minute';
        }
        try {
            $said = [];
            if ($read = self::read($now)) {
                $said[] = $read;
            }
            if ($n = SupportSend::staleSending($now)) {
                $said[] = $n . ' cut-off send' . ($n === 1 ? '' : 's') . ' marked "check before sending again"';
            }
            if ($drafted = self::drafts($now)) {
                $said[] = $drafted;
            }

            return implode('; ', $said);
        } finally {
            $lock->release();
        }
    }

    /** Read the mailbox now (the worker, and Settings' "Read the mailbox now"). */
    public static function read(Carbon $now, bool $force = false): string
    {
        if ((! $force && ! SupportSettings::get('mail.on')) || ! SupportMail::canRead()) {
            return '';
        }
        $last = SupportSettings::get('mail.lastReadAt');
        $days = $last ? (int) ceil(max(1, Carbon::parse($last, 'Asia/Manila')->diffInHours($now, true) + 24) / 24) : max(1, min(14, (int) SupportSettings::get('mail.firstDays', 2)));
        $days = max(2, min(14, $days));
        $known = VdSupportSeen::where('seenAt', '>=', $now->copy()->subDays($days + 2))->get(['uid', 'uidValidity'])
            ->map(fn ($s) => $s->uid . ($s->uidValidity !== '' ? '@' . $s->uidValidity : ''))->all();
        try {
            $r = SupportMail::reader()->fetch(self::READ_LIMIT, $days, $known);
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'error' => $e->getMessage(), 'messages' => []];
        }
        if (empty($r['ok'])) {
            SupportSettings::put('mail.lastError', mb_substr((string) ($r['error'] ?? 'The mailbox could not be read.'), 0, 500));
            SupportSettings::put('mail.lastTriedAt', $now->format('Y-m-d H:i:s'));

            return 'mailbox: ' . mb_substr((string) ($r['error'] ?? 'not read'), 0, 160);
        }
        $counts = ['ticket' => 0, 'reply' => 0, 'other' => 0, 'error' => 0];
        foreach ((array) $r['messages'] as $m) {
            try {
                $res = SupportInbound::take((array) $m);
                $key = in_array($res['result'], ['ticket', 'reply'], true) ? $res['result'] : 'other';
                $counts[$key]++;
            } catch (\Throwable $e) {
                $counts['error']++;
                Log::warning('Veterinary Dentistry support: an email could not be filed', ['uid' => $m['uid'] ?? null, 'error' => $e->getMessage()]);
            }
        }
        SupportSettings::put('mail.lastReadAt', $now->format('Y-m-d H:i:s'));
        SupportSettings::put('mail.lastTriedAt', $now->format('Y-m-d H:i:s'));
        SupportSettings::put('mail.lastError', $counts['error'] ? $counts['error'] . ' email(s) could not be filed; they are tried again next minute.' : null);
        SupportSettings::put('mail.lastFound', json_encode($counts));
        if (! $counts['ticket'] && ! $counts['reply']) {
            return $counts['error'] ? $counts['error'] . ' email(s) could not be filed' : '';
        }

        return 'read ' . ($counts['ticket'] + $counts['reply']) . ' email' . ($counts['ticket'] + $counts['reply'] === 1 ? '' : 's')
            . ' (' . $counts['ticket'] . ' new ticket' . ($counts['ticket'] === 1 ? '' : 's') . ', ' . $counts['reply'] . ' repl' . ($counts['reply'] === 1 ? 'y' : 'ies') . ')';
    }

    /** The AI drafts a reply for a few tickets whose newest email it has not answered yet. */
    private static function drafts(Carbon $now): string
    {
        if (! SupportSettings::get('ai.autoDraft') || ! SupportAi::available()) {
            return '';
        }
        $per = max(1, min(10, (int) SupportSettings::get('ai.perMinute', 3)));
        $started = microtime(true);
        $done = 0;
        $failed = 0;
        $tickets = VdSupportTicket::active()->whereIn('status', ['new', 'open'])->where('lastFrom', 'customer')
            ->where('lastMessageAt', '>=', $now->copy()->subDays(14))->orderBy('lastMessageAt')->limit(40)->get();
        foreach ($tickets as $t) {
            if ($done + $failed >= $per || microtime(true) - $started > 150) {
                break;
            }
            $lastIn = VdSupportMessage::active()->where('ticketId', $t->id)->where('kind', 'in')->orderByDesc('id')->value('id');
            if (! $lastIn || (int) $t->aiForMessage === (int) $lastIn || $t->aiState === 'working') {
                continue;
            }
            // a draft in the making (a person's, or one being sent) is never replaced by itself
            if (VdSupportDraft::active()->where('ticketId', $t->id)->whereIn('status', ['sending', 'unknown'])->exists()
                || VdSupportDraft::active()->where('ticketId', $t->id)->where('status', 'draft')->where('source', 'agent')->exists()) {
                continue;
            }
            try {
                SupportAi::draft($t, null, null);
                $done++;
            } catch (\Throwable $e) {
                $failed++;
            }
        }
        if (! $done && ! $failed) {
            return '';
        }

        return 'the AI wrote ' . $done . ' draft' . ($done === 1 ? '' : 's') . ($failed ? ' (' . $failed . ' could not be written)' : '');
    }
}
