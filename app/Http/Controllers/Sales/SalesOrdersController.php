<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\SalesOrder;
use App\Services\Sales\SalesActionException;
use App\Services\Sales\SalesFlows;
use App\Services\Sales\SalesLedger;
use App\Services\Sales\SalesReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sales & Orders (2026-12-29): every business's sales in one list (SalesLedger),
 * with one set of filters (SalesReport), a report with charts, CSV exports, and
 * approve / reject for the sales a person decides (a GCash or bank receipt), done
 * by the sale's own business so what it is for is given there. A sale can be
 * ignored (the Ignored tab) and brought back, one or many at once.
 */
class SalesOrdersController extends Controller
{
    public const PER_PAGE = 50;

    public function index(Request $request)
    {
        if (! SalesLedger::installed()) {
            return view('settings.not-installed', ['title' => 'Sales & Orders', 'li' => 'Sales & Orders']);
        }
        SalesLedger::syncIfStale();
        $f = SalesReport::filters($request);
        $orders = SalesReport::sorted(SalesReport::base($f), $f)->paginate(self::PER_PAGE)->appends(SalesReport::query($f));

        return view('sales.orders', [
            'f' => $f,
            'orders' => $orders,
            'kpis' => SalesReport::kpis($f),
            'statuses' => SalesReport::byStatus($f),
            'waitingElsewhere' => SalesReport::waitingElsewhere($f),
            'states' => SalesLedger::states(),
            'options' => SalesReport::options(),
            'narrowed' => SalesReport::narrowed($f),
            'query' => SalesReport::query($f),
        ]);
    }

    public function report(Request $request)
    {
        if (! SalesLedger::installed()) {
            return view('settings.not-installed', ['title' => 'Sales report', 'li' => 'Sales & Orders']);
        }
        SalesLedger::syncIfStale();
        $f = SalesReport::filters($request);

        return view('sales.report', [
            'f' => $f,
            'kpis' => SalesReport::kpis($f),
            'report' => SalesReport::report($f),
            'options' => SalesReport::options(),
            'narrowed' => SalesReport::narrowed($f),
            'query' => SalesReport::query($f),
        ]);
    }

    public function show(Request $request)
    {
        $order = SalesLedger::installed() ? SalesOrder::find((int) $request->query('id')) : null;
        if (! $order) {
            return redirect()->route('sales-orders.index')->with('error', 'That sale is not there.');
        }
        // How it stands now in its own business.
        $order = SalesLedger::touch($order->source, (int) $order->sourceId) ?? $order;
        $source = SalesLedger::source($order->source);
        try {
            $detail = $source?->detail($order) ?? [];
        } catch (\Throwable $e) {
            report($e);
            $detail = ['error' => 'Its details could not be read from '.($source?->label() ?? 'its business').' just now.'];
        }

        return view('sales.order', [
            'order' => $order,
            'detail' => $detail + ['facts' => [], 'proofUrl' => null, 'proofIsPdf' => false, 'ai' => null, 'gives' => null, 'link' => null, 'linkLabel' => null],
            'sourceLabel' => $source?->label() ?? $order->source,
            'canApprove' => SalesLedger::canApprove($order),
            'canReject' => SalesLedger::canReject($order),
            'canIgnore' => SalesLedger::canIgnore() && $order->canIgnore(),
            'ignoredBy' => $order->ignoredBy ? \App\Models\User::find($order->ignoredBy)?->name : null,
            'back' => $this->backTo($request),
        ]);
    }

    /**
     * Sales & Orders > Email flows: makes each company's ready-made flows the first time
     * (switched off), then opens the first company's flows (?company= another one).
     */
    public function flows(Request $request)
    {
        if (! \App\Services\MailFlows\MailFlows::installed()) {
            return redirect()->route('sales-orders.index')->with('error', 'The email flows are not set up yet (their migration has not run).');
        }
        SalesFlows::prefill();
        $key = 'sales_'.preg_replace('/[^a-z]/', '', (string) $request->query('company', ''));
        $audience = SalesFlows::is($key) ? $key : SalesFlows::first();

        return redirect()->route(SalesFlows::audience($audience)['routes'].'-flows');
    }

    /** Read every business again now. */
    public function sync(Request $request)
    {
        $result = SalesLedger::sync(null, $request->boolean('full'));
        $failed = array_filter($result, fn ($r) => ! $r['ok']);
        $rows = array_sum(array_column($result, 'rows'));
        $message = $rows.' '.($rows === 1 ? 'sale' : 'sales').' read again.';
        if ($request->expectsJson()) {
            return response()->json(['success' => ! $failed, 'message' => $failed ? 'Some could not be read: '.implode(', ', array_keys($failed)).'.' : $message, 'data' => $result]);
        }
        $redirect = redirect()->to($this->backTo($request))->with('success', $message);

        return $failed ? $redirect->with('warning', 'Could not read: '.implode('; ', array_map(fn ($k, $r) => $k.' ('.$r['message'].')', array_keys($failed), $failed)).'.') : $redirect;
    }

    public function approve(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        return $this->decide($request, fn (SalesOrder $order) => SalesLedger::approve($order, Auth::user(), $request->input('note')));
    }

    public function reject(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ], [
            'reason.required' => 'Say why, in words the buyer will read.',
            'reason.min' => 'Say a little more about why.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        return $this->decide($request, fn (SalesOrder $order) => SalesLedger::reject($order, Auth::user(), (string) $request->input('reason')));
    }

    /** Puts one or many sales in the Ignored tab (ids[], or id), with an optional note. */
    public function ignore(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => ['required_without:id', 'array', 'max:500'],
            'ids.*' => ['integer'],
            'id' => ['required_without:ids', 'integer'],
            'note' => ['nullable', 'string', 'max:300'],
        ], [
            'ids.required_without' => 'Pick the sales to ignore.',
            'note.max' => 'Keep the note under 300 letters.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }
        if (! SalesLedger::canIgnore()) {
            return response()->json(['success' => false, 'message' => 'Ignoring sales is not set up yet (its migration has not run).'], 503);
        }
        $ids = $request->filled('ids') ? (array) $request->input('ids') : [(int) $request->input('id')];
        $done = SalesLedger::ignore($ids, Auth::user(), $request->input('note'));
        if ($done['ignored'] === 0) {
            return response()->json(['success' => false, 'message' => 'Nothing was ignored: a paid or refunded sale cannot be ignored, and the rest are in Ignored already.'], 409);
        }
        $message = $done['ignored'].' '.($done['ignored'] === 1 ? 'sale is' : 'sales are').' in Ignored now.'
            .($done['skipped'] ? ' '.$done['skipped'].' could not be (paid, refunded or ignored already).' : '');

        return response()->json(['success' => true, 'message' => $message, 'data' => $done]);
    }

    /** Brings one or many sales back from the Ignored tab. */
    public function unignore(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => ['required_without:id', 'array', 'max:500'],
            'ids.*' => ['integer'],
            'id' => ['required_without:ids', 'integer'],
        ], ['ids.required_without' => 'Pick the sales to bring back.']);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }
        $ids = $request->filled('ids') ? (array) $request->input('ids') : [(int) $request->input('id')];
        $n = SalesLedger::canIgnore() ? SalesLedger::unignore($ids) : 0;
        if ($n === 0) {
            return response()->json(['success' => false, 'message' => 'None of these is in Ignored.'], 409);
        }

        return response()->json(['success' => true, 'message' => $n.' '.($n === 1 ? 'sale is' : 'sales are').' back in the list.', 'data' => ['back' => $n]]);
    }

    private function decide(Request $request, callable $act)
    {
        $order = SalesLedger::installed() ? SalesOrder::active()->find((int) $request->input('id')) : null;
        if (! $order) {
            return response()->json(['success' => false, 'message' => 'That sale is not there any more.'], 404);
        }
        try {
            $done = $act($order);
        } catch (SalesActionException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->status());
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['success' => false, 'message' => 'That did not go through: '.$e->getMessage()], 500);
        }
        $order = $done['order'];

        return response()->json(['success' => true, 'message' => $done['message'], 'data' => [
            'status' => $order->status, 'statusLabel' => $order->statusLabel(),
        ]]);
    }

    /** CSV: every filtered sale (type=rows) or the report's table by period and company (type=summary). */
    public function export(Request $request): StreamedResponse
    {
        $f = SalesReport::filters($request);
        $summary = $request->query('type') === 'summary';
        $name = 'sales-'.($summary ? 'report' : 'orders').'-'.($f['from']?->format('Ymd') ?? 'start').'-'.($f['to']?->format('Ymd') ?? now()->format('Ymd')).'.csv';

        return response()->streamDownload(function () use ($f, $summary) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $write = fn (array $cells) => fputcsv($out, array_map([SalesReport::class, 'cell'], $cells));
            if (! SalesLedger::installed()) {
                $write(['Sales & Orders is not set up yet.']);
            } elseif ($summary) {
                SalesReport::exportSummary($f, $write);
            } else {
                SalesReport::exportRows($f, $write);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** The list's address with its filters (kept when opening a sale or reading again), never another site's. */
    private function backTo(Request $request): string
    {
        $back = (string) $request->input('back', '');
        $base = rtrim(url('/'), '/');
        if ($back !== '' && (str_starts_with($back, $base.'/sales-orders') || str_starts_with($back, $base.'/sales-report'))) {
            return $back;
        }

        return route('sales-orders.index');
    }
}
