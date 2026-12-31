{{--
    Sales & Orders' filters (the Orders list and the Report share them): $f (SalesReport::filters),
    $options (SalesReport::options), $action (where the form goes), $narrowed (how many beyond the range).
--}}
@php
    use App\Models\SalesOrder;
    use App\Services\Sales\SalesLedger;
    use App\Services\Sales\SalesReport;
    $openMore = $narrowed > 0;
@endphp
<form method="GET" action="{{ $action }}" class="filters mb-3" id="soFilters">
    @if (! empty($f['ignored']) && ! empty($withSort))
        <input type="hidden" name="ignored" value="1">
    @endif
    <div class="row g-2 align-items-end">
        <div class="col-md-4 col-xl-3">
            <label class="form-label" for="fQ">Search</label>
            <input type="search" class="form-control" id="fQ" name="q" value="{{ $f['q'] }}" placeholder="Order no., buyer, email, reference, item">
        </div>
        <div class="col-6 col-md-3 col-xl-2">
            <label class="form-label" for="fRange">When</label>
            <select class="form-select" id="fRange" name="range">
                @foreach (SalesReport::RANGES as $key => $label)
                    <option value="{{ $key }}" @selected($f['range'] === (string) $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-md-2 col-xl-2 js-custom {{ $f['range'] === 'custom' ? '' : 'd-none' }}">
            <label class="form-label" for="fFrom">From</label>
            <input type="date" class="form-control" id="fFrom" name="from" value="{{ $f['range'] === 'custom' ? $f['from']?->format('Y-m-d') : '' }}">
        </div>
        <div class="col-6 col-md-2 col-xl-2 js-custom {{ $f['range'] === 'custom' ? '' : 'd-none' }}">
            <label class="form-label" for="fTo">To</label>
            <input type="date" class="form-control" id="fTo" name="to" value="{{ $f['range'] === 'custom' ? $f['to']?->format('Y-m-d') : '' }}">
        </div>
        <div class="col-6 col-md-3 col-xl-2">
            <label class="form-label" for="fBy">Dates by</label>
            <select class="form-select" id="fBy" name="by">
                <option value="ordered" @selected($f['by'] === 'ordered')>When ordered</option>
                <option value="paid" @selected($f['by'] === 'paid')>When paid</option>
            </select>
        </div>
        @if (! empty($withSort))
            <div class="col-6 col-md-3 col-xl-2">
                <label class="form-label" for="fSort">Order</label>
                <select class="form-select" id="fSort" name="sort">
                    @foreach (SalesReport::SORTS as $key => $label)
                        <option value="{{ $key }}" @selected($f['sort'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        <div class="col-12 col-md-auto d-flex gap-2">
            <button type="submit" class="btn btn-primary"><i class="bx bx-filter-alt me-1"></i>Filter</button>
            <button type="button" class="btn btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#soMore" aria-expanded="{{ $openMore ? 'true' : 'false' }}" aria-controls="soMore">
                <i class="bx bx-slider-alt me-1"></i>More filters @if ($narrowed)<span class="badge bg-primary ms-1">{{ $narrowed }}</span>@endif
            </button>
            @if ($narrowed || $f['range'] !== '30' || $f['by'] !== 'ordered' || $f['q'] !== '')
                <a href="{{ $action }}" class="btn btn-light" title="Clear every filter"><i class="bx bx-x me-1"></i>Clear</a>
            @endif
        </div>
    </div>

    <div class="collapse {{ $openMore ? 'show' : '' }}" id="soMore">
        <div class="more-filters mt-2">
            <div class="row g-3">
                <div class="col-lg-6">
                    <div class="form-label">Company</div>
                    <div class="pick">
                        @foreach (SalesLedger::BUSINESSES as $key => $label)
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="business[]" value="{{ $key }}" id="fb-{{ $key }}" @checked(in_array($key, $f['business'], true))>
                                <label class="form-check-label text-dark" for="fb-{{ $key }}">{{ $label }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="form-label">Status</div>
                    <div class="pick">
                        @foreach (SalesOrder::STATUSES as $key => $label)
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="status[]" value="{{ $key }}" id="fs-{{ $key }}" @checked(in_array($key, $f['status'], true))>
                                <label class="form-check-label text-dark" for="fs-{{ $key }}">{{ $label }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="col-lg-6">
                    <div class="form-label">Paid with</div>
                    <div class="pick">
                        @foreach (SalesOrder::METHODS as $key => $label)
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="method[]" value="{{ $key }}" id="fm-{{ $key }}" @checked(in_array($key, $f['method'], true))>
                                <label class="form-check-label text-dark" for="fm-{{ $key }}">{{ $label }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <label class="form-label" for="fProduct">Product</label>
                    <select class="form-select" id="fProduct" name="product">
                        <option value="">Any</option>
                        @foreach ($options['products'] as $p)
                            <option value="{{ $p['value'] }}" @selected($f['product'] === $p['value'])>{{ $p['value'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-6 col-lg-3">
                    <label class="form-label" for="fChannel">Sold through</label>
                    <select class="form-select" id="fChannel" name="channel">
                        <option value="">Any</option>
                        @foreach (SalesOrder::CHANNELS as $key => $label)
                            <option value="{{ $key }}" @selected($f['channel'] === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-sm-6 col-lg-4">
                    <label class="form-label" for="fAccount">Paid into (Settings &rsaquo; Payments)</label>
                    <select class="form-select" id="fAccount" name="account">
                        <option value="">Any</option>
                        @foreach ($options['accounts'] as $a)
                            <option value="{{ $a['id'] }}" @selected($f['account'] === $a['id'])>{{ $a['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-sm-3 col-lg-2">
                    <label class="form-label" for="fMin">At least (₱)</label>
                    <input type="number" min="0" step="0.01" class="form-control" id="fMin" name="min" value="{{ $f['min'] }}">
                </div>
                <div class="col-6 col-sm-3 col-lg-2">
                    <label class="form-label" for="fMax">At most (₱)</label>
                    <input type="number" min="0" step="0.01" class="form-control" id="fMax" name="max" value="{{ $f['max'] }}">
                </div>
                <div class="col-sm-6 col-lg-4 d-flex align-items-end">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="fTests" name="tests" value="1" @checked($f['tests'])>
                        <label class="form-check-label text-dark" for="fTests">Include tests (PayPal Sandbox, test purchases)</label>
                    </div>
                </div>
                <div class="col-sm-6 col-lg-4 d-flex align-items-end">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="fRefunds" name="refunds" value="1" @checked(! empty($f['refunds']))>
                        <label class="form-check-label text-dark" for="fRefunds">Only refunded sales (in full or in part)</label>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>
