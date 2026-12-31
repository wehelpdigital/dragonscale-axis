<?php

namespace App\Services\Meetly;

use App\Models\MeetlyPayment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Logs paid Meetly payments into the e-commerce orders (/ecom-orders), so
 * Meetly's sales sit beside every other store's (the way the games' sales do,
 * App\Services\Games\GameEcomOrderLogger).
 *
 *   order number  MLY-000123 (the payment's id; ecom_orders keeps it unique, so
 *                 logging twice, or from two requests at once, makes one order)
 *   store         "Meetly" (config meetly.store_name; a store row is made the first time)
 *   one item      the payment's title, productType access, no shipping
 *   status        complete; payment verification not_required (the payment
 *                 was checked in Meetly > Payments); paymentMethod manual_gcash
 *                 or online_payment (PayPal); handled by "System" (usersId 0)
 *
 * Written with the query builder: no model events (no other venture's order
 * hook is rung). Never throws: a failure is kept on the payment (ecomError)
 * and never undoes the payment. A test payment (PayPal's Sandbox, isTest) is
 * never a sale: skipped. A refunded payment's order becomes refunded too
 * (refunded(), with a line in the order's audit log).
 */
class MeetlyEcomOrderLogger
{
    public static function orderNumber(MeetlyPayment $payment): string
    {
        return (string) config('meetly.order_prefix', 'MLY').'-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT);
    }

    public static function storeName(): string
    {
        $name = trim((string) config('meetly.store_name', 'Meetly'));

        return $name !== '' ? $name : 'Meetly';
    }

    /** @return string created | exists | skipped | failed */
    public function log(MeetlyPayment $payment): string
    {
        if ($payment->status !== MeetlyPayment::PAID || $payment->isTest) {
            return 'skipped';
        }

        try {
            if (! Schema::hasTable('ecom_orders') || ! Schema::hasTable('ecom_order_items')) {
                return 'skipped';
            }

            $number = self::orderNumber($payment);
            $existing = DB::table('ecom_orders')->where('orderNumber', $number)->value('id');
            if ($existing) {
                $this->link($payment, (int) $existing);

                return 'exists';
            }

            try {
                $id = DB::transaction(fn () => $this->create($payment, $number));
            } catch (QueryException $e) {
                $id = DB::table('ecom_orders')->where('orderNumber', $number)->value('id');
                if (! $id) {
                    throw $e;
                }

                return 'exists';
            }
            $this->link($payment, (int) $id);

            return 'created';
        } catch (\Throwable $e) {
            report($e);
            MeetlyPayment::whereKey($payment->id)->toBase()->update(['ecomError' => mb_substr($e->getMessage(), 0, 500)]);

            return 'failed';
        }
    }

    private function create(MeetlyPayment $payment, string $number): int
    {
        $store = self::storeName();
        $this->ensureStore($store);
        $at = ($payment->paidAt ?? now())->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
        $now = now()->format('Y-m-d H:i:s');
        // The store's books are in pesos: a payment in US dollars counts at its worth in pesos (amountPhp).
        $amount = $payment->pesos();
        $name = mb_substr(trim((string) $payment->name) ?: 'Meetly user '.$payment->ref, 0, 100);
        $email = $payment->email ? mb_substr((string) $payment->email, 0, 255) : null;
        $variant = match ($payment->itemType) {
            'credits' => number_format((int) $payment->credits).' credits (valid '.(int) $payment->validDays.' days)',
            'hours' => MeetlyPayments::hoursText((int) $payment->hours).' of webinar time (valid '.(int) $payment->validDays.' days)',
            'ai' => MeetlyPayments::aiText((int) $payment->credits).' (valid '.(int) $payment->validDays.' days)',
            'team' => 'Team accounts · '.MeetlyPayments::monthsText((int) $payment->months),
            'storage' => MeetlyPayments::storageText((int) $payment->storageMb).' extra storage ('.(int) $payment->validDays.' days)',
            default => ucfirst((string) $payment->plan).' · '.($payment->months === 12 ? '12 months' : $payment->months.' month'.($payment->months === 1 ? '' : 's')),
        };
        $sku = match ($payment->itemType) {
            'credits' => 'meetly:credits:'.(int) $payment->credits,
            'hours' => 'meetly:webinar:'.(int) $payment->hours.'h',
            'ai' => 'meetly:ai:'.(int) $payment->credits,
            'team' => 'meetly:team:'.(int) $payment->months,
            'storage' => 'meetly:storage:'.$payment->storagePack,
            default => 'meetly:plan:'.$payment->plan.':'.$payment->months,
        };
        $kind = ['credits' => 'credits', 'hours' => 'webinar time', 'ai' => 'AI credits', 'team' => 'team accounts', 'storage' => 'storage'][$payment->itemType] ?? 'subscription';

        $id = (int) DB::table('ecom_orders')->insertGetId([
            'usersId' => 0,
            'orderNumber' => $number,
            'orderStatus' => 'complete',
            'shippingStatus' => 'not_applicable',
            'clientId' => null,
            'clientFirstName' => $name,
            'clientEmail' => $email,
            'subtotal' => $amount,
            'shippingTotal' => 0,
            'discountTotal' => 0,
            'grandTotal' => $amount,
            'affiliateCommissionTotal' => 0,
            'netRevenue' => $amount,
            'orderNotes' => mb_substr('Meetly '.$kind.' checkout. '.$payment->title
                .'. Meetly account '.$payment->ref.'. Paid with '.($payment->methodLabel() ?? 'unknown')
                .($payment->reference ? ' (ref '.$payment->reference.')' : '').'. Payment '.$payment->token.'.', 0, 2000),
            'isPackage' => false,
            'paymentMethod' => match ($payment->method) {
                'gcash' => 'manual_gcash',
                'bank' => 'manual_bank',
                default => 'online_payment',
            },
            'paymentVerificationStatus' => 'not_required',
            'paymentPayerName' => $payment->senderName ? mb_substr((string) $payment->senderName, 0, 255) : null,
            'paymentAmountSent' => $amount,
            'paymentReferenceNumber' => $payment->reference ? mb_substr((string) $payment->reference, 0, 100) : null,
            'paymentPhoneNumber' => $payment->senderNumber ? mb_substr((string) $payment->senderNumber, 0, 20) : null,
            'deleteStatus' => 1,
            // Dated when it was paid, so the Sales Report puts it on the right day.
            'created_at' => $at,
            'updated_at' => $now,
        ]);

        DB::table('ecom_order_items')->insert([
            'orderId' => $id,
            'productId' => null,
            'productName' => mb_substr((string) $payment->title, 0, 255),
            'productStore' => $store,
            'productType' => 'access',
            'variantId' => null,
            'variantName' => mb_substr($variant, 0, 255),
            'variantSku' => mb_substr($sku, 0, 100),
            'unitPrice' => $amount,
            'quantity' => 1,
            'subtotal' => $amount,
            'shippingCost' => 0,
            'accessClientName' => $name,
            'accessClientEmail' => $email,
            'deleteStatus' => 1,
            'created_at' => $at,
            'updated_at' => $now,
        ]);

        if (Schema::hasTable('ecom_order_audit_logs')) {
            DB::table('ecom_order_audit_logs')->insert([
                'orderId' => $id,
                'orderNumber' => $number,
                'userId' => null,
                'userName' => 'System',
                'actionType' => 'order_created',
                'description' => mb_substr("Order #{$number} logged from {$store}: {$payment->title}, ₱".number_format($amount, 2)
                    .(MeetlyPayments::inDollars($payment) ? ' (US$'.number_format((float) $payment->amount, 2).')' : '')
                    .' paid with '.($payment->methodLabel() ?? 'unknown').'.', 0, 2000),
                'deleteStatus' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $id;
    }

    /**
     * The order of a payment refunded in LemonJuice > Payments is marked refunded (never throws).
     *
     * @return string updated | unchanged | skipped | failed
     */
    public function refunded(MeetlyPayment $payment, ?int $by = null): string
    {
        if ($payment->status !== MeetlyPayment::REFUNDED || $payment->isTest) {
            return 'skipped';
        }

        try {
            if (! Schema::hasTable('ecom_orders')) {
                return 'skipped';
            }
            $number = self::orderNumber($payment);
            $order = DB::table('ecom_orders')->where('orderNumber', $number)->first(['id', 'orderStatus']);
            if (! $order) {
                return 'skipped';
            }
            if ($order->orderStatus === 'refunded') {
                return 'unchanged';
            }

            $now = now()->format('Y-m-d H:i:s');
            DB::table('ecom_orders')->where('id', $order->id)->update(['orderStatus' => 'refunded', 'updated_at' => $now]);
            if (Schema::hasTable('ecom_order_audit_logs')) {
                $name = $by ? DB::table('users')->where('id', $by)->value('name') : null;
                DB::table('ecom_order_audit_logs')->insert([
                    'orderId' => $order->id,
                    'orderNumber' => $number,
                    'userId' => $by ?: null,
                    'userName' => $name ? mb_substr((string) $name, 0, 255) : 'System',
                    'actionType' => 'order_refunded',
                    'fieldChanged' => 'orderStatus',
                    'previousValue' => $order->orderStatus,
                    'newValue' => 'refunded',
                    'description' => mb_substr("Order #{$number} refunded in LemonJuice > Payments: {$payment->title}.", 0, 2000),
                    'deleteStatus' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return 'updated';
        } catch (\Throwable $e) {
            report($e);

            return 'failed';
        }
    }

    /** Meetly's store in E-commerce > Stores, made the first time an order needs it. */
    private function ensureStore(string $store): void
    {
        if (! Schema::hasTable('ecom_product_stores')) {
            return;
        }
        if (DB::table('ecom_product_stores')->where('storeName', $store)->exists()) {
            return;
        }
        $now = now()->format('Y-m-d H:i:s');
        DB::table('ecom_product_stores')->insert([
            'storeName' => $store,
            'storeDescription' => 'Meetly plans, webinar time and storage, logged automatically from Meetly > Payments.',
            'storeLogo' => null,
            'isActive' => 1,
            'deleteStatus' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function link(MeetlyPayment $payment, int $ecomOrderId): void
    {
        MeetlyPayment::whereKey($payment->id)->toBase()->update(['ecomOrderId' => $ecomOrderId, 'ecomError' => null]);
    }
}
