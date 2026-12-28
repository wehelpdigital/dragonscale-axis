<?php

namespace App\Services\Sales\Sources;

use App\Models\SalesOrder;
use App\Services\Games\GameEcomOrderLogger;
use App\Services\Games\SalpakanSyncService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Salpakan Generals' app-store orders (games_orders from Google Play or Steam, synced
 * from the game server): paid in the store, never decided here. The website's own
 * orders are SalpakanWebSales (games_payments), so store "web" is left out here.
 * Prices are in the store's currency; the peso amount is the one logged to
 * /ecom-orders, else the games' saved rate.
 */
class SalpakanAppSales extends SaleSource
{
    private ?float $rate = null;

    public function key(): string
    {
        return 'salpakan_app';
    }

    public function label(): string
    {
        return 'Salpakan Generals (app stores)';
    }

    public function available(): bool
    {
        return Schema::hasTable('games_orders');
    }

    public function changed(?Carbon $since): iterable
    {
        $query = $this->query()->when($since, fn ($q) => $q->where('o.updated_at', '>=', $since->format('Y-m-d H:i:s')));
        foreach ($query->lazyById(500, 'o.id', 'id') as $row) {
            yield $this->row($row);
        }
    }

    public function one(int $sourceId): ?array
    {
        $row = $this->query()->where('o.id', $sourceId)->first();

        return $row ? $this->row($row) : null;
    }

    private function query()
    {
        $players = Schema::hasTable('games_players');

        return DB::table('games_orders as o')->where('o.store', '!=', 'web')
            ->when($players, fn ($q) => $q->leftJoin('games_players as p', function ($join) {
                $join->on('p.gameKey', '=', 'o.gameKey')->on('p.remotePlayerId', '=', 'o.remotePlayerId');
            })->select('o.*', 'p.username as playerName', 'p.email as playerEmail'))
            ->when(! $players, fn ($q) => $q->select('o.*'));
    }

    private function row(object $o): array
    {
        $currency = strtoupper((string) ($o->currency ?? 'USD')) ?: 'USD';
        $cents = (int) ($o->priceCents ?? 0);
        $php = $o->ecomPhpAmount !== null && $o->ecomPhpAmount !== '' ? round((float) $o->ecomPhpAmount, 2)
            : (GameEcomOrderLogger::pesoAmount($cents, $currency, $this->rate())['amount'] ?? null);
        $store = (string) ($o->store ?? '');

        return [
            'source' => $this->key(),
            'sourceId' => (int) $o->id,
            'orderNo' => self::cut((string) config('games.salpakan.ecom_order_prefix', 'SAL').'-'.$o->remoteOrderId, 60),
            'businessKey' => 'dragonscalegames',
            'company' => 'Dragon Scale Games',
            'product' => SalpakanWebSales::gameName((string) $o->gameKey),
            'itemType' => self::cut(($o->orderKind ?? '') === 'remove_ads' ? 'remove_ads' : ($o->itemCategory ?? 'item'), 30),
            'itemTitle' => self::cut($o->itemName ?? (($o->orderKind ?? '') === 'remove_ads' ? 'Remove ads' : ($o->productId ?? null)), 191),
            'buyerName' => self::cut($o->playerName ?? null, 150),
            'buyerEmail' => self::cut($o->playerEmail ?? null, 191),
            'buyerRef' => ! empty($o->remotePlayerId) ? 'player '.$o->remotePlayerId : null,
            'amount' => round($cents / 100, 2),
            'currency' => $currency,
            'amountPhp' => $php,
            'method' => self::cut(in_array($store, ['google_play', 'steam'], true) ? $store : 'other', 20),
            'payAccountId' => null,
            'payAccountLabel' => null,
            'reference' => self::cut($o->storeOrderId ?? null, 100),
            'channel' => 'app_store',
            'status' => match ((string) ($o->orderStatus ?? '')) {
                'completed' => SalesOrder::PAID,
                'cancelled' => SalesOrder::CANCELLED,
                'refunded' => SalesOrder::REFUNDED,
                default => SalesOrder::PENDING,
            },
            'sourceStatus' => self::cut($o->orderStatus ?? null, 40),
            'aiVerdict' => null,
            'isTest' => (bool) ($o->isTestPurchase ?? false),
            'orderedAt' => self::at($o->orderedAt ?? ($o->created_at ?? null)),
            'paidAt' => ($o->orderStatus ?? '') === 'completed' ? self::at($o->completedAt ?? ($o->orderedAt ?? null)) : null,
            'decidedAt' => null,
            'delete_status' => ($o->delete_status ?? 'active') === 'deleted' ? 'deleted' : 'active',
        ];
    }

    public function detail(SalesOrder $order): array
    {
        $o = DB::table('games_orders')->where('id', $order->sourceId)->first();
        if (! $o) {
            return [];
        }
        $facts = [['Store', $order->methodLabel()], ['Store order', (string) ($o->storeOrderId ?: '—')], ['Game order', (string) $o->remoteOrderId]];
        if ($order->currency !== 'PHP' && $order->amountPhp !== null) {
            $facts[] = ['In pesos', SalesOrder::formatMoney((float) $order->amountPhp).(! empty($o->ecomRate) ? ' (at '.rtrim(rtrim((string) $o->ecomRate, '0'), '.').')' : '')];
        }

        return [
            'facts' => $facts,
            'proofUrl' => null,
            'proofIsPdf' => false,
            'ai' => null,
            'gives' => 'Paid in the app store: the game gave the item when the store confirmed it.',
            'link' => route('games-salpakan-sales.index'),
            'linkLabel' => 'Open Salpakan Generals › Sales',
        ];
    }

    private function rate(): float
    {
        if ($this->rate === null) {
            try {
                $this->rate = app(SalpakanSyncService::class)->usdToPhpRate();
            } catch (\Throwable $e) {
                $this->rate = (float) config('games.salpakan.usd_to_php_rate', 58);
            }
        }

        return $this->rate;
    }
}
