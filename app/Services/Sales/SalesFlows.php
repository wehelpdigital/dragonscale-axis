<?php

namespace App\Services\Sales;

use App\Models\MailFlow;
use App\Models\MailFlowContact;
use App\Models\MailFlowRun;
use App\Models\SalesOrder;
use App\Services\MailFlows\MailFlowGraph;
use App\Services\MailFlows\MailFlows;
use App\Services\MailFlows\MailFlowTemplates;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Sales & Orders' email flows (2026-12-29; the user: "a flow builder as well for sales and
 * orders for card abandonment reminders, etc. and prefill them for each company (do not
 * turn them on)"). The Email flows engine (App\Services\MailFlows) with one audience per
 * company, its people the buyers in the ledger (sales_orders):
 *
 *   sales_lemonjuice    LemonJuice.io       (businessKey meetly)
 *   sales_anee          anee.io             (anee)
 *   sales_touristguide  TouristGuide.ph     (touristguideph: Gold Points; no unpaid checkouts)
 *   sales_salpakan      Salpakan Generals   (dragonscalegames)
 *   sales_store         E-commerce stores   (store)
 *
 * The Start step's triggers (find(), every EVERY minutes):
 *   abandoned  a checkout still not paid N hours after it started (waiting for payment or
 *              expired; cancelled ones too when ticked). Never an app-store order or cash on
 *              delivery / pick-up, and only a buyer's newest checkout of the company that
 *              they did not pay another way. The run stops by itself when the sale is paid,
 *              a receipt comes in or they pay another order (check(); unless "keep going").
 *   review     a payment receipt waits for a person
 *   rejected   a payment was not accepted (with the reason the buyer was told)
 *   paid       a sale is paid
 *
 * Each sale goes into a flow once (cycle "sale:{id}"); tests, ignored sales and buyers who
 * unsubscribed never go in, and ignoring a sale ends its runs. Only sales from the time the
 * flow was first switched on (less "also take the last N days") go in. The emails' words
 * ({order_no}, {item}, {amount}, {pay_link}, {reason}...) are the sale's, read again before
 * every step. The ready-made flows (MailFlowTemplates) are made once per company, switched off,
 * the first time Sales & Orders > Email flows is opened (prefill()).
 */
final class SalesFlows
{
    /** audience => its company: slug (in the addresses), business (the ledger's businessKey), mailbox (config/outreach.php). */
    public const COMPANIES = [
        'sales_lemonjuice' => ['slug' => 'lemonjuice', 'business' => 'meetly', 'mailbox' => 'meetly', 'name' => 'LemonJuice.io'],
        'sales_anee' => ['slug' => 'anee', 'business' => 'anee', 'mailbox' => 'anee', 'name' => 'anee.io'],
        'sales_touristguide' => ['slug' => 'touristguide', 'business' => 'touristguideph', 'mailbox' => 'touristguideph', 'name' => 'TouristGuide.ph'],
        'sales_salpakan' => ['slug' => 'salpakan', 'business' => 'dragonscalegames', 'mailbox' => 'dragonscalegames', 'name' => 'Salpakan Generals'],
        'sales_store' => ['slug' => 'store', 'business' => 'store', 'mailbox' => 'store', 'name' => 'E-commerce stores'],
    ];

    /** How often a sales flow looks for new sales (minutes): a reminder should not wait long. */
    public const EVERY = 5;

    public const TRIGGERS = ['abandoned', 'review', 'rejected', 'paid'];

    /** Never "unpaid": cash on delivery or pick-up is paid when it arrives. */
    private const PAID_LATER = ['cod', 'cop'];

    public static function is(?string $audience): bool
    {
        return isset(self::COMPANIES[(string) $audience]);
    }

    public static function first(): string
    {
        return (string) array_key_first(self::COMPANIES);
    }

    /** What a sales audience is (MailFlows::audience() hands these here). */
    public static function audience(string $audience): array
    {
        $c = self::COMPANIES[$audience];
        $triggers = [
            'abandoned' => 'A checkout is not paid (an unfinished checkout)',
            'review' => 'A payment receipt waits for a person to check',
            'rejected' => 'A payment is not accepted (rejected)',
            'paid' => 'A sale is paid',
        ];
        if ($audience === 'sales_touristguide') {
            unset($triggers['abandoned']); // a Gold Points top-up comes with its receipt: it is never left unpaid
        }

        return [
            'key' => $audience,
            'name' => $c['name'],
            'business' => $c['mailbox'],
            'color' => SalesLedger::color($c['business']),
            'site' => self::site($audience),
            'routes' => 'sales-email-'.$c['slug'],
            'crumb' => 'Sales & Orders',
            'sales' => true,
            'salesBusiness' => $c['business'],
            'triggers' => $triggers,
            'segments' => [],
            'conditions' => [
                'opened' => 'They opened an email of this flow',
                'clicked' => 'They clicked a link in an email of this flow',
                'paid' => 'This sale is paid now',
                'receipt' => 'They sent a receipt for this sale (it waits for a person, or it is paid)',
                'bought' => 'They paid for a sale of '.$c['name'].' since they went in',
            ],
            'tokens' => [
                ['token' => '{first_name}', 'label' => 'First name'],
                ['token' => '{name}', 'label' => 'Full name'],
                ['token' => '{email}', 'label' => 'Email'],
                ['token' => '{order_no}', 'label' => 'Order number'],
                ['token' => '{item}', 'label' => 'What they ordered'],
                ['token' => '{product}', 'label' => 'Product'],
                ['token' => '{amount}', 'label' => 'Amount'],
                ['token' => '{company}', 'label' => 'Company (the store\'s name for a store order)'],
                ['token' => '{ordered}', 'label' => 'When they ordered'],
                ['token' => '{pay_link}', 'label' => 'Where they pay (their own checkout when there is one)'],
                ['token' => '{reason}', 'label' => 'Why the payment was not accepted'],
                ['token' => '{site_link}', 'label' => 'The website'],
            ],
            'sample' => self::sample($audience),
            'itemTypes' => self::itemTypes($audience),
        ];
    }

    /** The company's website (the links' fallback). */
    public static function site(string $audience): string
    {
        $site = match ($audience) {
            'sales_lemonjuice' => (string) config('meetly.app_url') ?: 'https://lemonjuice.io',
            'sales_anee' => (string) config('anisystem.url') ?: 'https://anee.io',
            'sales_touristguide' => MailFlows::audience('touristguide')['site'],
            'sales_salpakan' => MailFlows::audience('salpakan')['site'],
            default => '',
        };

        return rtrim($site, '/');
    }

    public static function links(string $audience): array
    {
        return ['site_link' => self::site($audience)];
    }

    /** The sample buyer the editor's preview and test use. */
    private static function sample(string $audience): array
    {
        $site = self::site($audience);
        $base = ['name' => 'Maria Santos', 'email' => 'maria@example.com', 'ordered' => 'Dec 29, 2026 10:15 AM',
            'reason' => 'The amount on the receipt is not the amount of the order.'];

        return $base + match ($audience) {
            'sales_lemonjuice' => ['order_no' => 'LJ-000123', 'item' => 'A plan for 1 month', 'product' => 'LemonJuice', 'amount' => '₱499.00',
                'company' => 'LemonJuice.io', 'pay_link' => $site.'/billing'],
            'sales_anee' => ['order_no' => 'AS-000123', 'item' => 'A plan for 1 month', 'product' => 'anee.io', 'amount' => '₱299.00',
                'company' => 'anee.io', 'pay_link' => $site.'/pricing'],
            'sales_touristguide' => ['order_no' => 'GP-000042', 'item' => '1,000 Gold Points', 'product' => 'Gold Points', 'amount' => '₱1,000.00',
                'company' => 'TouristGuide.ph', 'pay_link' => $site.'/dashboard/gold-points/topup'],
            'sales_salpakan' => ['order_no' => 'SG-000123', 'item' => 'Bamboo board', 'product' => 'Salpakan Generals', 'amount' => '₱99.00',
                'company' => 'Dragon Scale Games', 'pay_link' => $site],
            default => ['order_no' => 'ORD-000123', 'item' => 'Rice seeds, 1 kg', 'product' => 'Store order', 'amount' => '₱350.00',
                'company' => 'The store', 'pay_link' => ''],
        };
    }

    /** The kinds of item the company's sales have (the Start step's "Only for"), [value => label]. */
    public static function itemTypes(string $audience): array
    {
        $labels = ['plan' => 'Plans', 'hours' => 'Webinar time', 'storage' => 'Extra storage', 'credits' => 'AI credits', 'addon' => 'Add-ons',
            'gold_points' => 'Gold Points', 'product' => 'Store products', 'remove_ads' => 'Remove ads', 'item' => 'Items'];
        try {
            // (asked whenever the audience is: every email and check step; it changes rarely)
            $types = SalesLedger::installed() ? Cache::remember('sales-flows-items:'.$audience, 600, fn () => SalesOrder::query()
                ->where('businessKey', self::COMPANIES[$audience]['business'])->whereNotNull('itemType')
                ->distinct()->orderBy('itemType')->pluck('itemType')->all()) : [];
        } catch (\Throwable $e) {
            $types = [];
        }
        $out = [];
        foreach ($types as $t) {
            $out[(string) $t] = $labels[$t] ?? ucfirst(str_replace('_', ' ', (string) $t));
        }

        return $out;
    }

    // ==================== who goes in ====================

    /** The company's real sales with a buyer to email, not ignored, of the kind picked. */
    private static function sales(string $audience, array $d): Builder
    {
        return SalesOrder::query()->active()->real()
            ->where('businessKey', self::COMPANIES[$audience]['business'])
            ->whereNotNull('buyerEmail')->where('buyerEmail', 'like', '%@%')
            ->when(SalesLedger::canIgnore(), fn ($q) => $q->whereNull('ignoredAt'))
            ->when(($d['itemType'] ?? '') !== '', fn ($q) => $q->where('itemType', (string) $d['itemType']));
    }

    /** The sales the Start step takes now (null: not a sales trigger). $startedAt: when the flow was first switched on. */
    public static function matching(string $audience, array $d, Carbon $startedAt, Carbon $now): ?Builder
    {
        $since = $startedAt->copy()->subDays(max(0, (int) ($d['backfillDays'] ?? 0)))->format('Y-m-d H:i:s');
        $q = self::sales($audience, $d);
        switch ((string) ($d['trigger'] ?? '')) {
            case 'abandoned':
                if ($audience === 'sales_touristguide') {
                    return null;
                }
                $statuses = [SalesOrder::PENDING, SalesOrder::EXPIRED];
                if (! empty($d['alsoCancelled'])) {
                    $statuses[] = SalesOrder::CANCELLED;
                }
                $hours = max(1, min(720, (int) ($d['hours'] ?? 2)));

                return $q->whereIn('status', $statuses)->where('channel', '!=', 'app_store')
                    ->where(fn ($w) => $w->whereNull('method')->orWhereNotIn('method', self::PAID_LATER))
                    ->where('orderedAt', '>=', $since)
                    ->where('orderedAt', '<=', $now->copy()->subHours($hours)->format('Y-m-d H:i:s'))
                    // only their newest checkout of this company, and not one they paid another way
                    ->whereNotExists(function ($sub) {
                        $sub->selectRaw('1')->from('sales_orders as later')
                            ->whereColumn('later.businessKey', 'sales_orders.businessKey')
                            ->whereColumn('later.buyerEmail', 'sales_orders.buyerEmail')
                            ->whereColumn('later.id', '!=', 'sales_orders.id')
                            ->where('later.delete_status', 'active')->where('later.isTest', false)
                            ->where(fn ($w) => $w->whereColumn('later.orderedAt', '>', 'sales_orders.orderedAt')
                                ->orWhereColumn('later.paidAt', '>=', 'sales_orders.orderedAt'));
                    });
            case 'review':
                return $q->where('status', SalesOrder::REVIEW)->where('orderedAt', '>=', $since);
            case 'rejected':
                return $q->where('status', SalesOrder::REJECTED)
                    ->where(fn ($w) => $w->where('decidedAt', '>=', $since)->orWhere(fn ($x) => $x->whereNull('decidedAt')->where('orderedAt', '>=', $since)));
            case 'paid':
                return $q->where('status', SalesOrder::PAID)->where('paidAt', '>=', $since);
        }

        return null;
    }

    /** The sales a switched-on flow puts in now: [[contact, cycle, context], ...]. */
    public static function find(MailFlow $flow, array $d, Carbon $now, int $limit): array
    {
        $q = self::matching($flow->audience, $d, $flow->startedAt ?? $now, $now);
        if (! $q) {
            return [];
        }
        $cycle = DB::connection()->getDriverName() === 'sqlite' ? "('sale:' || sales_orders.id)" : "CONCAT('sale:', sales_orders.id)";
        $q->whereNotExists(fn ($sub) => $sub->selectRaw('1')->from('mailflow_runs')->where('mailflow_runs.flowId', $flow->id)
            ->whereRaw('mailflow_runs.cycleKey = '.$cycle))
            // buyers who unsubscribed or bounced never go in (so they never block the others)
            ->whereNotIn(DB::raw('LOWER(buyerEmail)'), MailFlowContact::query()->where('audience', $flow->audience)
                ->where(fn ($w) => $w->whereNotNull('unsubscribedAt')->orWhereNotNull('bouncedAt'))->select('email'));
        $trigger = (string) ($d['trigger'] ?? '');
        $out = [];
        foreach ($q->orderBy('id')->limit($limit)->get() as $sale) {
            $contact = MailFlows::contact($flow->audience, (string) $sale->buyerEmail, $sale->buyerName, [], 'sale', (string) $sale->id);
            $out[] = [$contact, 'sale:'.$sale->id, [
                'why' => self::why($trigger, $sale),
                'saleId' => $sale->id,
                'values' => self::values($sale, $flow->audience),
            ]];
        }

        return $out;
    }

    /** How many sales the Start step would take now (the editor's "Right now N fit"). */
    public static function preview(string $audience, array $d, ?Carbon $startedAt): ?int
    {
        try {
            $q = self::matching($audience, $d, $startedAt ?? now(), now());

            return $q ? $q->count() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function why(string $trigger, SalesOrder $sale): string
    {
        $no = $sale->orderNo ?: '#'.$sale->sourceId;

        return match ($trigger) {
            'abandoned' => 'checkout '.$no.' not paid',
            'review' => 'receipt for '.$no.' waits for a person',
            'rejected' => 'payment for '.$no.' not accepted',
            default => $no.' paid',
        };
    }

    /** The words a sale gives its emails. */
    public static function values(SalesOrder $sale, string $audience): array
    {
        $extra = [];
        try {
            $extra = (array) (SalesLedger::source($sale->source)?->forBuyer($sale) ?? []);
        } catch (\Throwable $e) {
            report($e);
        }
        $pay = trim((string) ($extra['pay_link'] ?? '')) ?: trim((string) (MailFlows::settings($audience)['payLink'] ?? '')) ?: self::site($audience);

        return [
            'order_no' => (string) ($sale->orderNo ?: '#'.$sale->sourceId),
            'item' => (string) ($sale->itemTitle ?: $sale->product),
            'product' => (string) $sale->product,
            'amount' => $sale->money(),
            'company' => (string) $sale->company,
            'ordered' => $sale->orderedAt?->format('M j, Y g:i A') ?? '',
            'pay_link' => $pay,
            'reason' => trim((string) ($extra['reason'] ?? '')),
        ];
    }

    // ==================== while they are in ====================

    /**
     * Before each step of a sales run: why it ends now (null: it goes on). The sale was
     * removed or ignored; for unpaid-checkout reminders, it was paid, a receipt came in, or
     * the buyer paid another order (unless the Start step keeps going). Going on, the run's
     * words are brought up to date (a payment page that closed, a reason given since).
     */
    public static function check(MailFlowRun $run, array $start, Carbon $now): ?string
    {
        $ctx = (array) ($run->context ?? []);
        if (empty($ctx['saleId'])) {
            return null;
        }
        $sale = SalesOrder::find((int) $ctx['saleId']);
        if (! $sale) {
            return 'The sale is no longer in Sales & Orders';
        }
        if ($sale->delete_status !== 'active') {
            return 'The sale was removed in its business';
        }
        if ($sale->isIgnored()) {
            return 'The sale was ignored in Sales & Orders';
        }
        if (($start['trigger'] ?? '') === 'abandoned' && empty($start['keepGoingWhenPaid'])) {
            if (in_array($sale->status, [SalesOrder::PAID, SalesOrder::REFUNDED], true)) {
                return 'Paid';
            }
            if ($sale->status === SalesOrder::REVIEW) {
                return 'Sent a payment receipt';
            }
            if (self::paidSince($run->audience, (string) $sale->buyerEmail, $run->enteredAt ?? $now, (int) $sale->id)) {
                return 'Paid for another order';
            }
        }
        $ctx['values'] = array_merge((array) ($ctx['values'] ?? []), self::values($sale, $run->audience));
        $run->context = $ctx;

        return null;
    }

    /** A check step's answer for the sales conditions (null: not one of them). */
    public static function met(MailFlowRun $run, MailFlowContact $contact, string $condition, Carbon $since): ?bool
    {
        if (! in_array($condition, ['paid', 'receipt', 'bought'], true)) {
            return null;
        }
        $sale = SalesOrder::find((int) (((array) ($run->context ?? []))['saleId'] ?? 0));

        return match ($condition) {
            'paid' => $sale !== null && $sale->status === SalesOrder::PAID,
            'receipt' => $sale !== null && in_array($sale->status, [SalesOrder::REVIEW, SalesOrder::PAID], true),
            default => self::paidSince($run->audience, (string) $contact->email, $since),
        };
    }

    /** They paid for a sale of the company since $since (another one than $except). */
    private static function paidSince(string $audience, string $email, Carbon $since, int $except = 0): bool
    {
        $email = mb_strtolower(trim($email));

        return $email !== '' && SalesOrder::query()->active()->real()
            ->where('businessKey', self::COMPANIES[$audience]['business'] ?? '')
            ->where(DB::raw('LOWER(buyerEmail)'), $email)
            ->where('status', SalesOrder::PAID)->where('paidAt', '>=', $since->format('Y-m-d H:i:s'))
            ->when($except > 0, fn ($q) => $q->where('id', '!=', $except))
            ->exists();
    }

    // ==================== the ready-made flows ====================

    /**
     * Makes each company's ready-made flows once (switched off), so they are there to check
     * and change. Deleting one later does not bring it back. Returns how many were made.
     */
    public static function prefill(?string $only = null): int
    {
        if (! MailFlows::installed()) {
            return 0;
        }
        $lock = Cache::lock('sales-flows-prefill', 30);
        if (! $lock->get()) {
            return 0;
        }
        $made = 0;
        try {
            foreach (array_keys(self::COMPANIES) as $audience) {
                if ($only !== null && $only !== $audience) {
                    continue;
                }
                if (! empty(MailFlows::settings($audience)['prefilled'])) {
                    continue;
                }
                foreach (MailFlowTemplates::for($audience) as $t) {
                    $g = MailFlowGraph::from($t['graph']);
                    MailFlow::create([
                        'usersId' => null, 'audience' => $audience, 'name' => mb_substr($t['name'], 0, 160), 'trigger' => $g->trigger(),
                        'graph' => $g->toJson(), 'isOn' => false, 'delete_status' => 'active',
                    ]);
                    $made++;
                }
                MailFlows::saveSettings($audience, ['prefilled' => true]);
            }
        } finally {
            $lock->release();
        }

        return $made;
    }

    /** What to keep in mind for a company before switching its flows on (shown above its flows). */
    public static function note(string $audience): string
    {
        return match ($audience) {
            'sales_anee' => 'anee.io already emails the buyer when a payment is approved or rejected: its Thank-you and Payment-not-accepted flows here would be a second email.',
            'sales_salpakan' => 'Games > Salpakan Generals > Email flows has a "Thank buyers" flow of its own: switch on one of the two, not both.',
            'sales_touristguide' => 'A Gold Points top-up always comes with its GCash receipt, so there are no unfinished checkouts to remind.',
            'sales_store' => 'Cash on delivery and pick-up orders are never "unpaid". The emails go from the main mailbox (or Resend): set the From name in Settings.',
            default => '',
        };
    }
}
