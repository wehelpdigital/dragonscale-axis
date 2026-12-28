<?php

namespace App\Services\TouristGuide;

use App\Support\RgDb;

/**
 * TouristGuide.ph's Gold Points top-ups (rg_gp_topups, on the site's database): a
 * business owner sent GCash money and a screenshot; a person approves (the points go
 * into rg_gp_ledger, the owner's balance) or rejects with a reason. Used by
 * TouristGuidePh > GCash Approvals and by Sales & Orders.
 *
 * Only a pending top-up is decided, once: the status changes only while it is still
 * pending, so two admins approving at the same moment credit the points once. Times
 * are written in UTC, as the site writes its own.
 */
final class GoldPointTopups
{
    /**
     * @return array{ok: bool, status: int, message: string}
     */
    public static function approve(int $id, ?int $by): array
    {
        $topup = RgDb::table('rg_gp_topups')->where('id', $id)->first();
        if (! $topup) {
            return ['ok' => false, 'status' => 404, 'message' => 'That top-up is not there any more.'];
        }
        if ($topup->status !== 'pending') {
            return ['ok' => false, 'status' => 422, 'message' => 'Already reviewed.'];
        }
        $now = now('UTC')->format('Y-m-d H:i:s');
        $done = RgDb::transaction(function () use ($topup, $by, $now) {
            $moved = RgDb::table('rg_gp_topups')->where('id', $topup->id)->where('status', 'pending')->update([
                'status' => 'approved',
                'reviewed_by' => $by,
                'reviewed_at' => $now,
                'updated_at' => $now,
            ]);
            if (! $moved) {
                return false;
            }
            RgDb::table('rg_gp_ledger')->insert([
                'owner_id' => $topup->owner_id,
                'amount' => (int) $topup->gp_amount,
                'reason' => 'topup',
                'ref_type' => 'rg_gp_topups',
                'ref_id' => $topup->id,
                'status' => 'posted',
                'meta_json' => json_encode(['php_amount' => $topup->php_amount, 'gcash_ref' => $topup->gcash_ref_number]),
                'created_at' => $now,
            ]);

            return true;
        });

        return $done
            ? ['ok' => true, 'status' => 200, 'message' => number_format((int) $topup->gp_amount).' Gold Points were added to the owner\'s balance.']
            : ['ok' => false, 'status' => 422, 'message' => 'Already reviewed.'];
    }

    /**
     * @return array{ok: bool, status: int, message: string}
     */
    public static function reject(int $id, ?int $by, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            return ['ok' => false, 'status' => 422, 'message' => 'Say why, in words the owner will read.'];
        }
        $now = now('UTC')->format('Y-m-d H:i:s');
        $moved = RgDb::table('rg_gp_topups')->where('id', $id)->where('status', 'pending')->update([
            'status' => 'rejected',
            'reviewed_by' => $by,
            'reviewed_at' => $now,
            'rejection_reason' => mb_substr($reason, 0, 500),
            'updated_at' => $now,
        ]);
        if (! $moved) {
            return RgDb::table('rg_gp_topups')->where('id', $id)->exists()
                ? ['ok' => false, 'status' => 422, 'message' => 'Already reviewed.']
                : ['ok' => false, 'status' => 404, 'message' => 'That top-up is not there any more.'];
        }

        return ['ok' => true, 'status' => 200, 'message' => 'Rejected. The owner sees your reason.'];
    }
}
