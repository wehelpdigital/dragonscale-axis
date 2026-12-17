<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The CRM was removed on 2026-12-17 (the user: "we don't need that anymore"). Its last people worth
 * keeping, Joy, George and Herbert, are from the user's old list, so they go to anee.io's old-list
 * onboarding (the newsletter's Onboard door, anisystem's `/mother-api/newsletter/onboard/*`, the same
 * API the /anisenso-newsletter page uses) as people waiting for its emails.
 *
 * It never starts the onboarding ("do not run it"): if the onboarding is switched on already, nobody
 * is moved, because the people would then be emailed. People moved are marked deleted in crm_leads
 * (the table is kept, nothing reads it); people with no email address stay there.
 */
final class CrmOldListMove
{
    /** The first names the user gave. */
    public const NAMES = ['joy', 'george', 'herbert'];

    private const ANEE = 'https://anee.io';

    /** @return array{moved: int, message: string} */
    public static function run(): array
    {
        if (! Schema::hasTable('crm_leads')) {
            return self::said(0, 'There is no crm_leads table: nobody to move.');
        }
        $people = DB::table('crm_leads')->where('delete_status', 'active')
            ->whereIn(DB::raw('LOWER(TRIM(firstName))'), self::NAMES)
            ->orderBy('id')->get(['id', 'firstName', 'lastName', 'email']);
        if ($people->isEmpty()) {
            return self::said(0, 'No Joy, George or Herbert left in the CRM: nobody to move.');
        }
        $withEmail = $people->filter(fn ($p) => filter_var(trim((string) $p->email), FILTER_VALIDATE_EMAIL))->values();
        $noEmail = $people->count() - $withEmail->count();
        if ($withEmail->isEmpty()) {
            return self::said(0, 'Joy, George and Herbert have no email address in the CRM, so the old list cannot take them.');
        }
        $token = (string) config('services.anisystem_media.token');
        if ($token === '') {
            return self::said(0, 'This app is not linked to anee.io (ANISYSTEM_MEDIA_TOKEN is not set): nobody was moved.');
        }

        $http = Http::timeout(20)->acceptJson()->withHeaders([
            'X-Anee-Token' => $token,
            'X-Anee-Actor' => 'DS AXIS (the CRM was removed)',
            'X-Anee-Actor-Email' => '',
        ]);
        $text = $withEmail->map(fn ($p) => trim((string) $p->email) . ', ' . trim(trim((string) $p->firstName) . ' ' . trim((string) $p->lastName)))
            ->implode("\n");

        foreach (self::bases() as $base) {
            try {
                $state = $http->get($base . '/mother-api/newsletter/onboard')->json();
            } catch (\Throwable $e) {
                continue;
            }
            // Only anee.io answers with the module's own JSON; any other address is skipped.
            if (! is_array($state) || ! array_key_exists('success', $state)) {
                continue;
            }
            if (! $state['success']) {
                return self::said(0, 'anee.io would not show the old list: ' . ($state['message'] ?? 'no reason given') . '.');
            }
            if (($state['data']['state'] ?? '') === 'on') {
                return self::said(0, 'The old list onboarding is switched on, so nobody was moved (they would be emailed straight away).');
            }
            try {
                $res = $http->post($base . '/mother-api/newsletter/onboard/import', ['text' => $text])->json();
            } catch (\Throwable $e) {
                return self::said(0, 'anee.io could not be reached for the import: ' . $e->getMessage());
            }
            if (! is_array($res) || ! ($res['success'] ?? false)) {
                return self::said(0, 'anee.io did not take them: ' . (is_array($res) ? ($res['message'] ?? 'no reason given') : 'no answer') . '.');
            }
            DB::table('crm_leads')->whereIn('id', $withEmail->pluck('id')->all())
                ->update(['delete_status' => 'deleted', 'updated_at' => now()]);

            return self::said($withEmail->count(), 'Moved ' . $withEmail->pluck('firstName')->implode(', ') . ' to the old list onboarding (not started). anee.io: '
                . ($res['message'] ?? 'ok') . ($noEmail ? ' ' . $noEmail . ' had no email address and stayed.' : ''));
        }

        return self::said(0, 'anee.io could not be reached: nobody was moved.');
    }

    /** ANISYSTEM_URL first, then anee.io's public address (as the newsletter page does). */
    private static function bases(): array
    {
        $set = rtrim(trim((string) config('anisystem.url')), '/');
        if ($set !== '' && ! preg_match('#^https?://#i', $set)) {
            $set = 'https://' . $set;
        }

        return array_values(array_unique(array_filter([$set, self::ANEE])));
    }

    private static function said(int $moved, string $message): array
    {
        Log::info('CRM old list move: ' . $message);

        return ['moved' => $moved, 'message' => $message];
    }
}
