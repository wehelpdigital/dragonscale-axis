<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Flows\FlowText;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Lead Finder > Flows: was the email opened? (2026-12-17, the user: "can you have a tracker
 * for us to see if client opened the email")
 *
 * Each flow email gets a 1x1 picture whose address carries the send's random trackingId
 * (the one the unsubscribe link uses: no lead id or address in it). When the email client
 * loads the picture, the send's openedAt (first), lastOpenedAt and openCount are set, and
 * the first open is a line in the lead's flow timeline. Settings > Sending > "Track when
 * emails are opened" (trackOpens) switches it off.
 *
 * Opens are a rough sign, not a count of people:
 *  - Apple Mail (Mail Privacy Protection) loads every picture by itself, opened or not.
 *    Its requests say only "Mozilla/5.0": such opens are marked "maybe Apple Mail".
 *  - Gmail loads the picture through its own proxy when the email is opened, then keeps
 *    it: later opens may not show.
 *  - Inboxes that block pictures (some Outlook setups) never show an open.
 *  - Mail scanners load it right when the email arrives: a load in the first AUTO_SECONDS
 *    after sending is not counted.
 * The admin never loads the picture: the copy kept of each email (bodyUsed) has no picture.
 */
class OpenTracker
{
    /** A load this soon after sending is a mail scanner, not a person. */
    const AUTO_SECONDS = 60;

    /** The 1x1 transparent GIF every request gets. */
    const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public static function enabled(OutreachSetting $settings): bool
    {
        return $settings->trackOpens === null || (bool) $settings->trackOpens;
    }

    public static function url(OutreachSetting $settings, string $trackingId): string
    {
        return UnsubscribeService::base($settings) . '/outreach-open?t=' . strtolower($trackingId);
    }

    /** The picture at the very end of the email. */
    public static function apply(string $htmlBody, string $url): string
    {
        return $htmlBody . '<img src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" width="1" height="1" alt=""'
            . ' style="display:block;width:1px;height:1px;border:0;margin:0;padding:0;">';
    }

    /** Apple Mail's privacy proxy says only this. */
    public static function looksLikeApple(string $userAgent): bool
    {
        return trim($userAgent) === 'Mozilla/5.0';
    }

    /**
     * The picture of one send was loaded. True when it counted as an open.
     */
    public function record(string $trackingId, string $userAgent = '', ?Carbon $now = null): bool
    {
        if (!UnsubscribeService::isValidTrackingId($trackingId)) {
            return false;
        }

        try {
            $log = OutreachEmailLog::query()->where('trackingId', strtolower($trackingId))->where('delete_status', 'active')->first();

            if (!$log || $log->status !== OutreachEmailLog::STATUS_SENT || !$log->openTracked) {
                return false;
            }

            $now = ($now ?: Carbon::now())->copy()->timezone('Asia/Manila');

            if ($log->sentAt && $now->lt(Carbon::parse($log->sentAt)->addSeconds(self::AUTO_SECONDS))) {
                return false;
            }

            $at = $now->format('Y-m-d H:i:s');
            OutreachEmailLog::query()->whereKey($log->id)->increment('openCount', 1, ['lastOpenedAt' => $at]);
            $first = OutreachEmailLog::query()->whereKey($log->id)->whereNull('openedAt')->update(['openedAt' => $at]) === 1;

            if ($first && $log->flowRunId) {
                $this->firstOpenInTimeline($log, $userAgent);
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Could not record an email open: ' . $e->getMessage());

            return false;
        }
    }

    protected function firstOpenInTimeline(OutreachEmailLog $log, string $userAgent): void
    {
        $run = OutreachFlowRun::query()->find($log->flowRunId);

        if (!$run) {
            return;
        }

        $subject = trim((string) $log->subjectUsed);

        OutreachFlowEvent::create([
            'usersId' => $run->usersId,
            'flowId' => $run->flowId,
            'runId' => $run->id,
            'leadId' => $run->leadId,
            'nodeId' => $log->flowNodeId,
            'type' => OutreachFlowEvent::TYPE_OPENED,
            'summary' => mb_substr('Opened the email' . ($subject !== '' ? ' "' . FlowText::clip($subject, 120) . '"' : '')
                . (self::looksLikeApple($userAgent) ? ' (maybe Apple Mail, which opens emails by itself)' : '') . '.', 0, 500),
            'emailLogId' => $log->id,
            'delete_status' => 'active',
        ]);
    }
}
