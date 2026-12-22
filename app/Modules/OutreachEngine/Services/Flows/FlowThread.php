<?php

namespace App\Modules\OutreachEngine\Services\Flows;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use Carbon\Carbon;

/**
 * The conversation with one lead (what we sent, what they wrote), for the AI to read, and
 * the subject + In-Reply-To + References a flow email needs to land in the same thread.
 */
class FlowThread
{
    /**
     * Every message with this lead, oldest first; with $mailbox, only that mailbox's (a
     * company's flow reads its own conversation, not another company's).
     *
     * @return array<int, array{who: string, at: ?Carbon, subject: string, text: string, messageId: ?string, inboundId: ?int}>
     */
    public static function messages(OutreachLead $lead, int $limit = 30, ?string $mailbox = null): array
    {
        $userId = (int) $lead->usersId;
        $items = [];

        $logs = OutreachEmailLog::query()->active()->forUser($userId)->where('leadId', $lead->id)
            ->when($mailbox !== null, function ($q) use ($mailbox) {
                $q->where('mailbox', $mailbox);
            })
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])
            ->whereNotNull('sentAt')->orderByDesc('sentAt')->orderByDesc('id')->limit($limit)
            ->get(['id', 'subjectUsed', 'bodyUsed', 'messageId', 'sentAt']);

        foreach ($logs as $log) {
            $items[] = [
                'who' => 'us',
                'at' => $log->sentAt ? Carbon::parse($log->sentAt) : null,
                'subject' => (string) $log->subjectUsed,
                'text' => self::withoutFooter(FlowText::toPlain((string) $log->bodyUsed)),
                'messageId' => $log->messageId ?: null,
                'inboundId' => null,
                'sort' => 'l' . $log->id,
            ];
        }

        $messages = OutreachInboundMessage::query()->active()->forUser($userId)->where('leadId', $lead->id)
            ->when($mailbox !== null, function ($q) use ($mailbox) {
                $q->where('mailbox', $mailbox);
            })
            ->where('isBounce', false)->orderByDesc('id')->limit($limit)->get();

        foreach ($messages as $message) {
            $outbound = $message->direction === OutreachInboundMessage::DIRECTION_OUTBOUND;
            $source = trim((string) $message->bodyText) !== '' ? (string) $message->bodyText : FlowText::toPlain((string) $message->bodyHtml);

            $items[] = [
                'who' => $outbound ? 'us' : 'them',
                'at' => $message->receivedAt ? Carbon::parse($message->receivedAt) : ($message->created_at ?: null),
                'subject' => (string) $message->subject,
                'text' => $outbound ? FlowText::toPlain((string) $message->bodyHtml) : FlowText::newPart($source),
                'messageId' => $message->messageId ?: null,
                'inboundId' => $outbound ? null : (int) $message->id,
                'sort' => 'm' . $message->id,
            ];
        }

        usort($items, function ($a, $b) {
            $ta = $a['at'] ? $a['at']->getTimestamp() : 0;
            $tb = $b['at'] ? $b['at']->getTimestamp() : 0;

            return $ta === $tb ? strcmp($a['sort'], $b['sort']) : $ta <=> $tb;
        });

        return array_slice($items, -$limit);
    }

    /**
     * The conversation as text for a prompt: the newest messages that fit.
     */
    public static function forPrompt(array $messages, int $maxChars = 9000): string
    {
        $blocks = [];
        $used = 0;

        foreach (array_reverse($messages) as $message) {
            $block = ($message['who'] === 'us' ? 'WE WROTE' : 'THEY WROTE')
                . ($message['at'] ? ' (' . $message['at']->timezone('Asia/Manila')->format('D j M Y, g:i A') . ')' : '')
                . "\nSubject: " . $message['subject'] . "\n" . FlowText::clip($message['text'], 2500);

            if ($used + mb_strlen($block) > $maxChars && !empty($blocks)) {
                break;
            }

            $blocks[] = $block;
            $used += mb_strlen($block);
        }

        return implode("\n\n---\n\n", array_reverse($blocks));
    }

    /**
     * Subject and threading headers for a flow email.
     *
     * @return array{subject: string, inReplyTo: ?string, references: array<int, string>}
     */
    public static function headers(OutreachFlowRun $run, OutreachLead $lead, OutreachFlowDraft $draft, ?string $mailbox = null): array
    {
        $own = trim((string) $draft->subject);

        $runLogs = OutreachEmailLog::query()->active()->forUser((int) $run->usersId)
            ->where('flowRunId', $run->id)->where('leadId', $lead->id)
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])
            ->whereNotNull('sentAt')->orderBy('sentAt')->orderBy('id')
            ->get(['id', 'subjectUsed', 'messageId', 'sentAt']);

        $reply = $draft->replyToId
            ? OutreachInboundMessage::query()->forUser((int) $run->usersId)->where('id', $draft->replyToId)->first()
            : null;

        $isReply = $draft->purpose === OutreachFlowDraft::PURPOSE_REPLY;

        if (!$isReply && ($runLogs->isEmpty() || $draft->threadMode === 'new')) {
            return ['subject' => $own, 'inReplyTo' => null, 'references' => []];
        }

        // Every message of the conversation since the run began, in time order.
        $chain = [];
        foreach ($runLogs as $log) {
            if (!empty($log->messageId)) {
                $chain[Carbon::parse($log->sentAt)->getTimestamp() . '-l' . $log->id] = (string) $log->messageId;
            }
        }

        $since = $run->startedAt ?: $run->created_at;
        $inbound = OutreachInboundMessage::query()->active()->forUser((int) $run->usersId)->where('leadId', $lead->id)
            ->when($mailbox !== null, function ($q) use ($mailbox) {
                $q->where('mailbox', $mailbox);
            })
            ->inbound()->where('isBounce', false)->whereNotNull('messageId')
            ->when($since, function ($q) use ($since) {
                $q->where('created_at', '>=', Carbon::parse($since)->format('Y-m-d H:i:s'));
            })
            ->orderBy('id')->get(['id', 'messageId', 'receivedAt', 'created_at']);

        foreach ($inbound as $message) {
            $when = $message->receivedAt ?: $message->created_at;
            $chain[($when ? Carbon::parse($when)->getTimestamp() : 0) . '-m' . $message->id] = (string) $message->messageId;
        }

        ksort($chain, SORT_NATURAL);
        $chain = array_values(array_unique($chain));

        $firstSubject = $runLogs->isNotEmpty() ? (string) $runLogs->first()->subjectUsed : '';

        if ($isReply) {
            $base = $reply && trim((string) $reply->subject) !== '' ? (string) $reply->subject : ($firstSubject !== '' ? $firstSubject : $own);
            $inReplyTo = $reply && !empty($reply->messageId) ? (string) $reply->messageId : (end($chain) ?: null);
        } else {
            $base = $firstSubject !== '' ? $firstSubject : $own;
            $inReplyTo = end($chain) ?: null;
        }

        return [
            'subject' => FlowText::replySubject($base),
            'inReplyTo' => $inReplyTo,
            'references' => $chain,
        ];
    }

    /** Our unsubscribe footer is noise for the AI (and is not the words of an email). */
    public static function withoutFooter(string $text): string
    {
        return trim((string) preg_replace('/If you would rather not hear from me again, unsubscribe here\.?\s*$/i', '', $text));
    }
}
