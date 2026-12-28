<?php

namespace App\Services\Anee;

use Illuminate\Support\Facades\Http;

/**
 * Decisions on anee.io's orders (as_orders) are made by anee.io, never here: approve,
 * reject, revoke and "read it again" are sent to anee.io's /mother-api/orders/{id}/{action}
 * with the shared secret (X-Anee-Token), and anee.io's OrderService applies them (the plan
 * started or lined up, the credits granted or taken back, the buyer emailed). Used by
 * anee.io > Orders and by Sales & Orders.
 */
final class AneeOrderActions
{
    public const ACTIONS = ['approve', 'reject', 'revoke', 'recheck'];

    public const SAID = [
        'approve' => 'Approved. The purchase is applied and the buyer was told.',
        'reject' => 'Rejected. The buyer was told.',
        'revoke' => 'Revoked. What it gave was taken back and the buyer was told.',
        'recheck' => 'Anee read the receipt again.',
    ];

    /**
     * @return array{ok: bool, status: int, message: string}
     */
    public static function act(int $orderId, string $action, string $admin, string $reason = ''): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            return ['ok' => false, 'status' => 422, 'message' => 'Unknown action.'];
        }
        $token = (string) config('services.anisystem_media.token');
        $base = rtrim((string) config('anisystem.url'), '/');
        if ($token === '' || $base === '') {
            return ['ok' => false, 'status' => 422, 'message' => 'This app is not linked to anee.io (ANISYSTEM_URL / ANISYSTEM_MEDIA_TOKEN).'];
        }
        try {
            $res = Http::timeout($action === 'recheck' ? 150 : 45)->acceptJson()
                ->withHeaders(['X-Anee-Token' => $token])
                ->post($base.'/mother-api/orders/'.$orderId.'/'.$action, [
                    'admin' => mb_substr($admin !== '' ? $admin : 'an admin', 0, 60),
                    'reason' => $reason,
                ]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 502, 'message' => 'anee.io could not be reached: '.$e->getMessage()];
        }
        $json = $res->json() ?? [];
        if (! $res->successful() || empty($json['success'])) {
            return ['ok' => false, 'status' => 422, 'message' => (string) ($json['message'] ?? ('anee.io answered '.$res->status().'.'))];
        }

        return ['ok' => true, 'status' => 200, 'message' => self::SAID[$action]];
    }
}
