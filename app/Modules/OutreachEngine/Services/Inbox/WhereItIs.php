<?php

namespace App\Modules\OutreachEngine\Services\Inbox;

use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;

/**
 * Where an email that came in shows in the Inbox (2026-12-17): in a conversation (open,
 * Done, Moved or the Trash), taken by a flow, or under Other mail. Used by "Missing an
 * answer?" and by "Check for replies", which names where the newest email went, so an
 * email that came in but is not in the list says where it is.
 */
class WhereItIs
{
    /**
     * @param  string  $in  When it came in, already written for people ("10:42 AM"), or ''.
     * @return array{state: string, text: string, short: string, conversationId: ?int, leadId: ?int}
     */
    public static function stored(int $userId, string $mailbox, OutreachInboundMessage $row, string $in = ''): array
    {
        $came = 'It came in' . ($in !== '' ? ' ' . $in : '');
        $lead = $row->leadId ? OutreachLead::query()->forUser($userId)->where('id', $row->leadId)->first() : null;

        if (!$lead) {
            return ['state' => 'other', 'text' => $came . ' under Other mail: it matched no lead.', 'short' => 'in Other mail (from no lead)',
                'conversationId' => null, 'leadId' => null];
        }

        $name = (string) ($lead->businessName ?: $lead->email);

        if ($lead->delete_status !== 'active' && $lead->emailSource !== OutreachLead::SOURCE_DMARC) {
            return ['state' => 'lead', 'text' => $came . ' for ' . $name . ', a lead deleted since, so it shows nowhere.',
                'short' => 'for ' . $name . ', a deleted lead, so it shows nowhere', 'conversationId' => null, 'leadId' => null];
        }

        $live = OutreachFlowRun::query()->forUser($userId)->where('activeLeadId', $lead->id)->first();
        $liveFlow = $live ? (string) OutreachFlow::query()->forUser($userId)->where('id', $live->flowId)->value('name') : '';

        $conversation = OutreachConversation::tableExists()
            ? OutreachConversation::query()->active()->forUser($userId)->where('leadId', $lead->id)->where('mailbox', $mailbox ?: 'main')->orderByDesc('id')->first()
            : null;

        if ($conversation) {
            $where = $conversation->trashedAt ? 'in the Trash'
                : ([OutreachConversation::STATUS_DONE => 'under Done', OutreachConversation::STATUS_MOVED => 'under Moved'][$conversation->status] ?? 'in the Inbox');

            return [
                'state' => 'in',
                'text' => $came . ' and is in the conversation with ' . $name . ', ' . $where
                    . ($liveFlow !== '' ? ' (the flow "' . $liveFlow . '" is talking to them, so the flow answers it)' : '') . '.',
                'short' => 'in the conversation with ' . $name . ', ' . $where . ($liveFlow !== '' ? ' (the flow "' . $liveFlow . '" answers it)' : ''),
                'conversationId' => (int) $conversation->id,
                'leadId' => (int) $lead->id,
            ];
        }

        // No conversation: a flow took it (live then, maybe finished since).
        $flow = $liveFlow;
        if ($flow === '') {
            $run = OutreachFlowRun::query()->forUser($userId)->where('leadId', $lead->id)->orderByDesc('id')->first();
            $flow = $run ? (string) OutreachFlow::query()->forUser($userId)->where('id', $run->flowId)->value('name') : '';
        }

        return [
            'state' => $flow !== '' ? 'flow' : 'lead',
            'text' => $flow !== ''
                ? $came . ' for ' . $name . ', who is in the flow "' . $flow . '", so the flow took the answer (see Flows). Open it here to answer it yourself.'
                : $came . ' for ' . $name . ', but no conversation was opened for it. Open it here.',
            'short' => $flow !== '' ? 'taken by the flow "' . $flow . '" (' . $name . ')' : 'for ' . $name . ', with no conversation (Missing an answer? opens it)',
            'conversationId' => null,
            'leadId' => (int) $lead->id,
        ];
    }
}
