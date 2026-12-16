<?php

namespace App\Modules\OutreachEngine\Services\Inbox;

use App\Modules\OutreachEngine\Models\OutreachConversation;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Opens (or opens again) a lead's conversation in the Inbox, for one mailbox.
 *
 * One conversation per lead and mailbox: a later handover or reply in the same mailbox
 * opens the same one again (a "done" or "moved" one becomes "open", one in the Trash comes
 * back), so the owner sees one thread per company they write to. A new email written in the
 * Inbox (SOURCE_COMPOSED) opens one too; its folder and star stay as they were.
 */
class Conversations
{
    /**
     * @param  array{flowId?: ?int, runId?: ?int, note?: ?string, at?: ?Carbon}  $extra
     */
    public static function open(int $userId, int $leadId, string $mailbox, ?int $companyId, string $source, array $extra = []): ?OutreachConversation
    {
        if ($userId <= 0 || $leadId <= 0 || !OutreachConversation::tableExists()) {
            return null;
        }

        try {
            $now = $extra['at'] ?? Carbon::now('Asia/Manila');
            $mailbox = $mailbox !== '' ? $mailbox : 'main';

            $conversation = OutreachConversation::query()->active()->forUser($userId)
                ->where('leadId', $leadId)->where('mailbox', $mailbox)
                ->orderByDesc('id')->first();

            $handed = in_array($source, [OutreachConversation::SOURCE_HANDOFF, OutreachConversation::SOURCE_SKIP, OutreachConversation::SOURCE_MANUAL], true);
            $written = $source === OutreachConversation::SOURCE_COMPOSED;

            if (!$conversation) {
                return OutreachConversation::create([
                    'usersId' => $userId,
                    'leadId' => $leadId,
                    'companyId' => $companyId ?: null,
                    'mailbox' => $mailbox,
                    'status' => OutreachConversation::STATUS_OPEN,
                    'source' => $source,
                    'flowId' => $extra['flowId'] ?? null,
                    'runId' => $extra['runId'] ?? null,
                    'note' => isset($extra['note']) && trim((string) $extra['note']) !== '' ? mb_substr(trim((string) $extra['note']), 0, 300) : null,
                    'handedAt' => $now,
                    'lastMessageAt' => $source === OutreachConversation::SOURCE_REPLY || $written ? $now : null,
                    'delete_status' => 'active',
                ]);
            }

            $conversation->status = OutreachConversation::STATUS_OPEN;
            $conversation->doneAt = null;
            $conversation->trashedAt = null;

            if ($companyId && !$conversation->companyId) {
                $conversation->companyId = $companyId;
            }

            if ($handed) {
                // A new handover: it is about this flow now.
                $conversation->source = $source;
                $conversation->flowId = $extra['flowId'] ?? $conversation->flowId;
                $conversation->runId = $extra['runId'] ?? $conversation->runId;
                $conversation->handedAt = $now;
                if (isset($extra['note']) && trim((string) $extra['note']) !== '') {
                    $conversation->note = mb_substr(trim((string) $extra['note']), 0, 300);
                }
            } else {
                $conversation->lastMessageAt = $now;
            }

            $conversation->save();

            return $conversation;
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Could not open an Inbox conversation for lead ' . $leadId . ': ' . $e->getMessage());

            return null;
        }
    }

    /** Our own reply went out: the conversation's newest message is ours. */
    public static function touched(OutreachConversation $conversation, ?Carbon $at = null): void
    {
        $conversation->lastMessageAt = $at ?? Carbon::now('Asia/Manila');
        $conversation->save();
    }
}
