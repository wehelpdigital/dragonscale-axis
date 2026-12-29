<?php

namespace App\Services\Sales\Sources;

use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Sales\SalesActionException;
use App\Services\TouristGuide\GoldPointTopups;
use App\Support\RgDb;
use App\Support\RgFrontend;
use Carbon\Carbon;

/**
 * TouristGuide.ph's Gold Points (rg_gp_topups, on the site's database): a business
 * owner sends GCash money and a screenshot. A pending top-up needs a person; approving
 * adds the points to the owner's balance (GoldPointTopups). The site writes UTC times.
 */
class TouristGuideSales extends SaleSource
{
    public function key(): string
    {
        return 'touristguide';
    }

    public function label(): string
    {
        return 'TouristGuide.ph';
    }

    public function available(): bool
    {
        return RgDb::schema()->hasTable('rg_gp_topups');
    }

    public function changed(?Carbon $since): iterable
    {
        $query = $this->query()->when($since, fn ($q) => $q->where('t.updated_at', '>=', $since->copy()->timezone('UTC')->format('Y-m-d H:i:s')));
        foreach ($query->lazyById(500, 't.id', 'id') as $row) {
            yield $this->row($row);
        }
    }

    public function one(int $sourceId): ?array
    {
        $row = $this->query()->where('t.id', $sourceId)->first();

        return $row ? $this->row($row) : null;
    }

    private function query()
    {
        $owners = RgDb::schema()->hasTable('rg_owners');

        return RgDb::table('rg_gp_topups as t')
            ->when($owners, fn ($q) => $q->leftJoin('rg_owners as o', 'o.id', '=', 't.owner_id')
                ->select('t.*', 'o.name as owner_name', 'o.email as owner_email'))
            ->when(! $owners, fn ($q) => $q->select('t.*'));
    }

    private function row(object $t): array
    {
        $status = (string) ($t->status ?? 'pending');
        $amount = round((float) ($t->php_amount ?? 0), 2);

        return [
            'source' => $this->key(),
            'sourceId' => (int) $t->id,
            'orderNo' => 'GP-'.str_pad((string) $t->id, 6, '0', STR_PAD_LEFT),
            'businessKey' => 'touristguideph',
            'company' => 'TouristGuide.ph',
            'product' => 'Gold Points',
            'itemType' => 'gold_points',
            'itemTitle' => number_format((int) ($t->gp_amount ?? 0)).' Gold Points',
            'buyerName' => self::cut($t->owner_name ?? null, 150),
            'buyerEmail' => self::cut($t->owner_email ?? null, 191),
            'buyerRef' => isset($t->owner_id) ? 'owner '.$t->owner_id : null,
            'amount' => $amount,
            'currency' => 'PHP',
            'amountPhp' => $amount,
            'method' => 'gcash',
            'payAccountId' => null,
            'payAccountLabel' => null,
            'reference' => self::cut($t->gcash_ref_number ?? null, 100),
            'channel' => 'web',
            'status' => match ($status) {
                'approved' => SalesOrder::PAID,
                'rejected' => SalesOrder::REJECTED,
                default => SalesOrder::REVIEW,  // A top-up comes with its screenshot: a person checks it.
            },
            'sourceStatus' => self::cut($status, 40),
            'aiVerdict' => null,
            'isTest' => false,
            'orderedAt' => self::at($t->created_at ?? null, true),
            'paidAt' => $status === 'approved' ? self::at($t->reviewed_at ?? ($t->updated_at ?? null), true) : null,
            'decidedAt' => self::at($t->reviewed_at ?? null, true),
            'delete_status' => 'active',
        ];
    }

    /** TouristGuide.ph: the Gold Points top-up page; why a top-up was rejected. */
    public function forBuyer(SalesOrder $order): array
    {
        $t = RgDb::table('rg_gp_topups')->where('id', $order->sourceId)->first();
        $site = \App\Services\MailFlows\MailFlows::audience('touristguide')['site'];

        return array_filter([
            'pay_link' => $site.'/dashboard/gold-points/topup',
            'reason' => $order->status === SalesOrder::REJECTED ? trim((string) ($t->rejection_reason ?? '')) : null,
        ]);
    }

    public function detail(SalesOrder $order): array
    {
        $t = RgDb::table('rg_gp_topups')->where('id', $order->sourceId)->first();
        if (! $t) {
            return [];
        }
        $facts = [['Gold Points', number_format((int) $t->gp_amount)]];
        if (! empty($t->gcash_phone)) {
            $facts[] = ['Paid from (number)', (string) $t->gcash_phone];
        }
        if (! empty($t->rejection_reason)) {
            $facts[] = ['Why it was rejected', (string) $t->rejection_reason];
        }
        $proof = null;
        if (! empty($t->screenshot_path)) {
            $path = (string) $t->screenshot_path;
            $proof = preg_match('#^https?://#i', $path) ? $path : rtrim(RgFrontend::url(), '/').'/storage/'.ltrim((string) preg_replace('~^/?storage/~', '', $path), '/');
        }

        return [
            'facts' => $facts,
            'proofUrl' => $proof,
            'proofIsPdf' => false,
            'ai' => null,
            'gives' => 'Approving it adds '.number_format((int) $t->gp_amount).' Gold Points to the owner\'s balance on TouristGuide.ph.',
            'link' => route('resort-guru-gcash.show', ['id' => $t->id]),
            'linkLabel' => 'Open TouristGuidePh › GCash Approvals',
        ];
    }

    public function canApprove(SalesOrder $order): bool
    {
        return $order->sourceStatus === 'pending';
    }

    public function canReject(SalesOrder $order): bool
    {
        return $order->sourceStatus === 'pending';
    }

    public function approve(SalesOrder $order, User $by, ?string $note = null): string
    {
        return $this->said(GoldPointTopups::approve((int) $order->sourceId, (int) $by->id));
    }

    public function reject(SalesOrder $order, User $by, string $reason): string
    {
        return $this->said(GoldPointTopups::reject((int) $order->sourceId, (int) $by->id, $reason));
    }

    private function said(array $done): string
    {
        if (! $done['ok']) {
            throw new SalesActionException($done['message'], $done['status']);
        }

        return $done['message'];
    }
}
