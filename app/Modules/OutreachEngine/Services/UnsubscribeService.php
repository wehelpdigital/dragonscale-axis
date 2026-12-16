<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use Illuminate\Support\Facades\Log;

/**
 * Every cold email carries a way out: a link in the body and the List-Unsubscribe
 * headers Gmail and Yahoo look for (with RFC 8058 one-click). Each send gets its own
 * random trackingId, which is the only thing the public unsubscribe page needs - no
 * lead id or email address ever appears in the link.
 */
class UnsubscribeService
{
    /** Template authors can place the link themselves; otherwise a footer is added. */
    const TOKEN = '{unsubscribe_link}';

    public static function newTrackingId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isValidTrackingId(?string $value): bool
    {
        return is_string($value) && strlen($value) === 32 && ctype_xdigit($value);
    }

    /**
     * Public address of the unsubscribe page for one send. trackingDomain (if set)
     * wins over APP_URL, so the link can live on the sender's own domain.
     */
    public function url(OutreachSetting $settings, string $trackingId): string
    {
        return self::base($settings) . '/outreach-unsubscribe?t=' . $trackingId;
    }

    /** The public address emails link to: trackingDomain when set, else APP_URL (no trailing slash). */
    public static function base(OutreachSetting $settings): string
    {
        $base = trim((string) ($settings->trackingDomain ?? ''));

        if ($base === '') {
            $base = (string) config('app.url');
        } elseif (!preg_match('#^https?://#i', $base)) {
            $base = 'https://' . $base;
        }

        return rtrim($base, '/');
    }

    /**
     * Put the link into the body: where the author wrote {unsubscribe_link}, or as a
     * short footer line when they did not.
     */
    public function apply(string $htmlBody, string $url): string
    {
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

        if (strpos($htmlBody, self::TOKEN) !== false) {
            return str_replace(self::TOKEN, $safeUrl, $htmlBody);
        }

        return $htmlBody
            . '<p style="margin-top:24px;font-size:12px;color:#8a8a8a;">'
            . 'If you would rather not hear from me again, '
            . '<a href="' . $safeUrl . '" style="color:#8a8a8a;">unsubscribe here</a>.'
            . '</p>';
    }

    /**
     * List-Unsubscribe (link + mailto) and List-Unsubscribe-Post for one-click.
     *
     * @return array<string,string>
     */
    public function headers(OutreachSetting $settings, string $url): array
    {
        $targets = ['<' . $url . '>'];

        $from = trim((string) $settings->smtpFromEmail);
        if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $targets[] = '<mailto:' . $from . '?subject=unsubscribe>';
        }

        return [
            'List-Unsubscribe' => implode(', ', $targets),
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ];
    }

    /**
     * The send a link belongs to, or null when the token is unknown.
     */
    public function findLog(string $trackingId): ?OutreachEmailLog
    {
        if (!self::isValidTrackingId($trackingId)) {
            return null;
        }

        return OutreachEmailLog::query()
            ->active()
            ->where('trackingId', strtolower($trackingId))
            ->first();
    }

    /**
     * Stop all email to the person behind this link. Safe to call twice.
     *
     * @return bool True when the token matched a real send.
     */
    public function unsubscribe(string $trackingId, string $source): bool
    {
        $log = $this->findLog($trackingId);

        if (!$log) {
            return false;
        }

        try {
            $lead = OutreachLead::query()
                ->where('id', $log->leadId)
                ->where('usersId', $log->usersId)
                ->first();

            if ($lead && !empty($lead->email)) {
                if ($lead->outreachStatus !== OutreachLead::OUTREACH_UNSUBSCRIBED) {
                    $lead->update(['outreachStatus' => OutreachLead::OUTREACH_UNSUBSCRIBED]);
                }

                OutreachSuppression::record(
                    (int) $log->usersId,
                    (string) $lead->email,
                    OutreachSuppression::REASON_UNSUBSCRIBED,
                    OutreachSuppression::BOUNCE_UNKNOWN,
                    $source,
                    null,
                    (int) $lead->id,
                    (int) $log->id
                );
            }

            return true;
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Unsubscribe failed for log ' . $log->id . ': ' . $e->getMessage());

            return false;
        }
    }
}
