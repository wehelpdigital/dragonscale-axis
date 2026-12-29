<?php

namespace App\Services\Sales\Sources;

use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Sales\SalesActionException;
use Carbon\Carbon;

/**
 * Where one kind of sale is made, read into Sales & Orders (sales_orders). A source
 * maps its rows to the ledger's columns and, when its business lets a person decide
 * (a receipt to check), approves or rejects through that business's own code, so
 * what the sale is for is given there (a LemonJuice plan or storage pack, anee.io
 * credits, Gold Points, a game item).
 *
 * Times in the ledger are Philippine wall-clock times (Asia/Manila), like the rest
 * of this app.
 */
abstract class SaleSource
{
    public const TZ = 'Asia/Manila';

    /** The key in sales_orders.source. */
    abstract public function key(): string;

    /** "LemonJuice", "anee.io"... */
    abstract public function label(): string;

    /** Its tables are there to read. */
    abstract public function available(): bool;

    /**
     * Its sales changed since a Philippine time (null: all of them), as ledger rows.
     *
     * @return iterable<array<string, mixed>>
     */
    abstract public function changed(?Carbon $since): iterable;

    /** One sale as a ledger row, read fresh (null: not there any more). */
    abstract public function one(int $sourceId): ?array;

    /**
     * More about one sale for its page: facts [[label, value]], the receipt (proofUrl,
     * proofIsPdf), the AI's reading (ai: verdict, summary, checks), what approving it
     * gives (gives), and its page in its own business (link, linkLabel).
     */
    public function detail(SalesOrder $order): array
    {
        return [];
    }

    /**
     * What the buyer's emails (Sales & Orders' email flows) may say about this sale:
     * pay_link (where they finish or pay again: a waiting checkout's own page when
     * there is one) and reason (why a payment was not accepted, as the buyer was
     * told). Empty values are left out; the flow then uses its Settings' link.
     */
    public function forBuyer(SalesOrder $order): array
    {
        return [];
    }

    public function canApprove(SalesOrder $order): bool
    {
        return false;
    }

    public function canReject(SalesOrder $order): bool
    {
        return false;
    }

    /**
     * Approve: the business gives what the sale is for. Answers what happened.
     *
     * @throws SalesActionException
     */
    public function approve(SalesOrder $order, User $by, ?string $note = null): string
    {
        throw new SalesActionException('This sale is decided in '.$this->label().' itself.', 409);
    }

    /**
     * Reject with a reason the buyer reads. Answers what happened.
     *
     * @throws SalesActionException
     */
    public function reject(SalesOrder $order, User $by, string $reason): string
    {
        throw new SalesActionException('This sale is decided in '.$this->label().' itself.', 409);
    }

    // ------------------------------------------------------------------

    /** A stored time as Philippine time (from UTC when $utc), as the ledger keeps it. */
    protected static function at(mixed $value, bool $utc = false): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            $at = $value instanceof \DateTimeInterface
                ? Carbon::instance($value)
                : Carbon::parse((string) $value, $utc ? 'UTC' : self::TZ);

            return $at->timezone(self::TZ)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected static function cut(mixed $value, int $max): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** The AI's report as the sale page shows it, from the shape GamesReceiptCheck / MeetlyReceiptCheck write. */
    protected static function aiReport(mixed $report): ?array
    {
        if (is_string($report)) {
            $report = json_decode($report, true);
        }
        if (! is_array($report) || $report === []) {
            return null;
        }

        return [
            'verdict' => (string) ($report['verdict'] ?? ''),
            'summary' => (string) ($report['summary'] ?? ''),
            'checks' => array_values(array_filter((array) ($report['checks'] ?? []), 'is_array')),
        ];
    }

    protected static function trimNote(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 1000);
    }
}
