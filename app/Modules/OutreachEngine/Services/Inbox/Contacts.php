<?php

namespace App\Modules\OutreachEngine\Services\Inbox;

use App\Modules\OutreachEngine\Models\OutreachLead;
use Carbon\Carbon;

/**
 * People the Inbox talks with who are not from a search ("contacts"): someone written to from
 * the Inbox (status contacted), or someone who wrote in (status replied: since 2026-12-17 every
 * email that comes into a mailbox shows in the Inbox, the user: "any email should also go to
 * the inbox as long as it is sent to hello@..."). Neither status lets a flow start on them.
 */
class Contacts
{
    public static function make(int $userId, string $email, string $name, string $status): OutreachLead
    {
        $email = strtolower(trim($email));
        $now = Carbon::now('Asia/Manila');
        $placeId = 'inbox:' . $userId . ':' . sha1($email);

        // placeId is unique across every lead, deleted ones too: a contact deleted before keeps its own
        if (OutreachLead::query()->where('placeId', $placeId)->exists()) {
            $placeId .= ':' . $now->format('YmdHis') . mt_rand(100, 999);
        }

        $lead = new OutreachLead();
        $lead->forceFill([
            'usersId' => $userId,
            'placeId' => $placeId,
            'businessName' => mb_substr(trim($name) !== '' ? trim($name) : $email, 0, 255),
            'email' => $email,
            'emailSource' => OutreachLead::SOURCE_INBOX,
            'enrichmentStatus' => OutreachLead::ENRICHMENT_SKIPPED,
            'outreachStatus' => $status,
            'lastContactedAt' => $status === OutreachLead::OUTREACH_CONTACTED ? $now : null,
            'repliedAt' => $status === OutreachLead::OUTREACH_REPLIED ? $now : null,
            'notes' => 'Added from the Inbox on ' . $now->format('M j, Y') . '.',
            'delete_status' => 'active',
        ])->save();

        return $lead;
    }

    /** The lead with this address (the first), else a new contact who wrote in. */
    public static function forSender(int $userId, string $email, string $name): OutreachLead
    {
        $lead = OutreachLead::query()->active()->forUser($userId)->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->orderBy('id')->first();

        return $lead ?: self::make($userId, $email, $name, OutreachLead::OUTREACH_REPLIED);
    }
}
