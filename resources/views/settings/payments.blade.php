@extends('layouts.master')

@php
    use App\Models\PayAccount;
    use App\Services\Payments\PaySettings;
    $s = $settings;
    $kinds = [
        PayAccount::GCASH => ['title' => 'GCash accounts', 'icon' => 'bx-mobile-alt', 'add' => 'Add a GCash account', 'none' => 'No GCash account yet.'],
        PayAccount::BANK => ['title' => 'Bank accounts', 'icon' => 'bx-building-house', 'add' => 'Add a bank account', 'none' => 'No bank account yet: buyers cannot pay by bank transfer.'],
    ];
    $json = fn (PayAccount $a) => [
        'id' => $a->id, 'method' => $a->method, 'label' => (string) $a->label, 'bankName' => (string) $a->bankName,
        'accountName' => (string) $a->accountName, 'accountNumber' => (string) $a->accountNumber, 'nameOnReceipt' => (string) $a->nameOnReceipt,
        'branch' => (string) $a->branch, 'note' => (string) $a->note, 'isEnabled' => (bool) $a->isEnabled, 'qrUrl' => PaySettings::qrUrl($a->qrPath),
    ];
    $reopen = session('openAccount');
@endphp

@section('title') Payments @endsection

@section('css')
@include('sales._styles')
@endsection

@section('content')
    @component('components.breadcrumb')
        @slot('li_1') Settings @endslot
        @slot('title') Payments @endslot
    @endcomponent

    <div id="so">
        @include('sales._flash')

        @if ($s['paypalEnabled'] && $s['paypalSandbox'])
            <div class="alert alert-warning" role="alert">
                <i class="bx bx-test-tube me-1"></i><span class="text-dark">PayPal is in test mode: it takes fake money from PayPal's Sandbox only, and real buyers cannot pay with PayPal until you switch the test off below.</span>
            </div>
        @endif

        <div class="card">
            <div class="card-body">
                <h4 class="card-title text-dark mb-1">How buyers pay</h4>
                <p class="text-secondary small mb-0">
                    Shared by every business that sells on the web. LemonJuice.io's checkouts show every ready account below, with its QR code, and buyers send a screenshot of their payment (GCash or bank transfer) for the AI and a person to check.
                    The <b class="text-dark">main</b> account of each kind (the first one that is on and complete) is also copied to anee.io's and TouristGuide.ph's checkouts when they are switched on under <a href="#soWho">Who uses these</a>.
                    Salpakan Generals sells in its app through Google Play (its web store keeps Games &rsaquo; Website &rsaquo; Payments), and the e-commerce stores keep their own.
                    Every sale shows in <a href="{{ route('sales-orders.index') }}">Sales &amp; Orders</a>.
                </p>
            </div>
        </div>

        <div class="row g-3">
            @foreach ($kinds as $method => $kind)
                @php $list = $accounts[$method]; @endphp
                <div class="col-xl-6">
                    <div class="card h-100">
                        <div class="card-body">
                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                                <div>
                                    <h4 class="card-title text-dark mb-1"><i class="bx {{ $kind['icon'] }} me-1"></i>{{ $kind['title'] }}</h4>
                                    <p class="text-secondary small mb-0">
                                        @if ($method === PayAccount::GCASH)
                                            Buyers pick one, scan its QR or send to its number, then upload the GCash receipt.
                                        @else
                                            Buyers pick one, send by InstaPay, PESONet or over the counter, then upload the bank's confirmation.
                                        @endif
                                        {{ $list->count() }} of {{ $max }}.
                                    </p>
                                </div>
                                <button type="button" class="btn btn-primary btn-sm js-add" data-method="{{ $method }}" @disabled($list->count() >= $max)><i class="bx bx-plus me-1"></i>{{ $kind['add'] }}</button>
                            </div>

                            @if ($list->isEmpty())
                                <div class="empty">
                                    <i class="bx {{ $kind['icon'] }} text-secondary"></i>
                                    <p class="text-dark mb-1">{{ $kind['none'] }}</p>
                                    <small class="text-secondary">Add one, with its QR code if it has one.</small>
                                </div>
                            @else
                                <div class="accts">
                                    @foreach ($list as $i => $a)
                                        @php $qr = PaySettings::qrUrl($a->qrPath); $isMain = $main[$method] === $a->id; @endphp
                                        <div class="acct {{ $a->isEnabled ? '' : 'is-off' }}" id="acct{{ $a->id }}">
                                            @if ($qr)
                                                <img src="{{ $qr }}" alt="QR code of {{ $a->shortLabel() }}" class="qr-preview js-zoom" loading="lazy">
                                            @else
                                                <div class="qr-none">No QR</div>
                                            @endif
                                            <div class="who">
                                                <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
                                                    <b>{{ $method === PayAccount::BANK ? $a->bankName : 'GCash' }}</b>
                                                    @if ($a->label)<span class="text-secondary small">· {{ $a->label }}</span>@endif
                                                    @if ($isMain)<span class="badge bg-primary">Main</span>@endif
                                                    @if (! $a->isComplete())
                                                        <span class="badge bg-warning text-dark"><i class="bx bx-error me-1"></i>Not complete</span>
                                                    @elseif (! $a->isEnabled)
                                                        <span class="badge bg-light text-dark"><i class="bx bx-minus me-1"></i>Off</span>
                                                    @else
                                                        <span class="badge bg-success"><i class="bx bx-check me-1"></i>Buyers see it</span>
                                                    @endif
                                                </div>
                                                <div class="text-dark">{{ $a->accountName }}</div>
                                                <div class="mono text-dark">{{ PayAccount::spaced((string) $a->accountNumber, $method === PayAccount::GCASH) }}</div>
                                                @if ($a->branch || $a->note || $a->nameOnReceipt)
                                                    <div class="sub">{{ collect([$a->branch ? 'Branch: '.$a->branch : null, $a->nameOnReceipt ? 'On receipts: '.$a->nameOnReceipt : null, $a->note])->filter()->implode(' · ') }}</div>
                                                @endif
                                            </div>
                                            <div class="tools">
                                                <div class="form-check form-switch m-0" title="Buyers see it">
                                                    <input class="form-check-input js-toggle" type="checkbox" role="switch" id="on{{ $a->id }}" data-id="{{ $a->id }}" @checked($a->isEnabled) aria-label="Buyers see {{ $a->shortLabel() }}">
                                                </div>
                                                <form method="POST" action="{{ route('settings-payments.account-move') }}">
                                                    @csrf<input type="hidden" name="id" value="{{ $a->id }}"><input type="hidden" name="dir" value="up">
                                                    <button type="submit" class="btn btn-light btn-sm" title="Move up" aria-label="Move {{ $a->shortLabel() }} up" @disabled($i === 0)><i class="bx bx-chevron-up"></i></button>
                                                </form>
                                                <form method="POST" action="{{ route('settings-payments.account-move') }}">
                                                    @csrf<input type="hidden" name="id" value="{{ $a->id }}"><input type="hidden" name="dir" value="down">
                                                    <button type="submit" class="btn btn-light btn-sm" title="Move down" aria-label="Move {{ $a->shortLabel() }} down" @disabled($i === $list->count() - 1)><i class="bx bx-chevron-down"></i></button>
                                                </form>
                                                <button type="button" class="btn btn-outline-primary btn-sm js-edit" data-account='@json($json($a))'><i class="bx bx-edit-alt me-1"></i>Edit</button>
                                                <button type="button" class="btn btn-outline-danger btn-sm js-delete" data-id="{{ $a->id }}" data-name="{{ $a->shortLabel() }}" aria-label="Remove {{ $a->shortLabel() }}"><i class="bx bx-trash"></i></button>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                                <p class="sub mt-3 mb-0">Buyers see them in this order. The first one that is on and complete is the main one.</p>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <form method="POST" action="{{ route('settings-payments.save') }}">
            @csrf
            <div class="row g-3">
                <div class="col-xl-6">
                    <div class="card h-100">
                        <div class="card-body">
                            <h4 class="card-title text-dark mb-1"><i class="bx bx-scan me-1"></i>Receipt check</h4>
                            <p class="text-secondary small mb-3">Every GCash or bank screenshot is read by the AI set in anee.io &rsaquo; anee.io AI and judged against the account the buyer paid into: the amount, the name and number, the reference and the date.</p>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="aiCheck" name="aiCheck" value="1" @checked(old('aiCheck', $s['aiCheck']))>
                                <label class="form-check-label text-dark" for="aiCheck">The AI reads every receipt</label>
                            </div>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="aiAutoApprove" name="aiAutoApprove" value="1" @checked(old('aiAutoApprove', $s['aiAutoApprove']))>
                                <label class="form-check-label text-dark" for="aiAutoApprove">When every check passes, the AI marks it paid (otherwise a person approves every payment in Sales &amp; Orders)</label>
                            </div>
                            <div class="row g-2">
                                <div class="col-md-5">
                                    <label class="form-label text-dark" for="reviewHours">A person checks within (hours)</label>
                                    <input type="number" min="1" max="168" class="form-control @error('reviewHours') is-invalid @enderror" id="reviewHours" name="reviewHours" value="{{ old('reviewHours', $s['reviewHours']) }}" required>
                                    <div class="invalid-feedback">@error('reviewHours'){{ $message }}@enderror</div>
                                    <small class="text-body-secondary">Told to the buyer while they wait.</small>
                                </div>
                                <div class="col-12">
                                    <label class="form-label text-dark" for="receiptGuide">More for the AI to know about genuine receipts (optional)</label>
                                    <textarea class="form-control" id="receiptGuide" name="receiptGuide" rows="3" maxlength="4000">{{ old('receiptGuide', $s['receiptGuide']) }}</textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-xl-6">
                    <div class="card h-100">
                        <div class="card-body">
                            <h4 class="card-title text-dark mb-1"><i class="bx bxl-paypal me-1"></i>PayPal</h4>
                            <p class="text-secondary small mb-3">Paid and confirmed by PayPal at once: no receipt, no one to check. Charged in pesos (PHP).</p>
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" id="paypalEnabled" name="paypalEnabled" value="1" @checked(old('paypalEnabled', $s['paypalEnabled']))>
                                <label class="form-check-label text-dark" for="paypalEnabled">PayPal on
                                    @if ($paypal['ready'] && $s['paypalSandbox'])<span class="badge bg-warning text-dark ms-1">ready · Sandbox test</span>
                                    @elseif ($paypal['ready'])<span class="badge bg-success ms-1">ready · {{ $paypal['mode'] }}</span>
                                    @endif
                                </label>
                            </div>
                            <p class="text-secondary small mb-0">
                                @if ($paypal['source'] === 'env-sandbox') Account: MEETLY_PAYPAL_CLIENT_ID_SANDBOX / MEETLY_PAYPAL_SECRET_SANDBOX (PayPal's Sandbox).
                                @elseif ($paypal['source'] === 'env') Account: MEETLY_PAYPAL_CLIENT_ID / MEETLY_PAYPAL_SECRET ({{ $paypal['mode'] }}).
                                @elseif ($paypal['hasCredentials']) Account: the company PayPal saved in Games &rsaquo; Website &rsaquo; Payments ({{ $paypal['mode'] }}).
                                @elseif ($s['paypalSandbox']) <span class="text-danger">No Sandbox account:</span> set MEETLY_PAYPAL_CLIENT_ID_SANDBOX / MEETLY_PAYPAL_SECRET_SANDBOX (a Sandbox app's, from developer.paypal.com). The test never uses the live account.
                                @else <span class="text-danger">No PayPal account yet:</span> set MEETLY_PAYPAL_CLIENT_ID / MEETLY_PAYPAL_SECRET / MEETLY_PAYPAL_MODE, or save the company account in Games &rsaquo; Website &rsaquo; Payments.
                                @endif
                            </p>

                            <div class="form-check form-switch mt-3 mb-1">
                                <input class="form-check-input" type="checkbox" id="paypalSandbox" name="paypalSandbox" value="1" @checked(old('paypalSandbox', $s['paypalSandbox']))>
                                <label class="form-check-label text-dark" for="paypalSandbox">Test with PayPal's Sandbox (fake money)</label>
                            </div>
                            <p class="text-secondary small mb-0">
                                Pay with a Sandbox buyer account (developer.paypal.com &rsaquo; Testing Tools &rsaquo; Sandbox Accounts) or a test card.
                                A test payment gives what was bought like a real one, is marked <span class="badge bg-warning text-dark">Test</span>, never goes into /ecom-orders and is left out of every money total (Sales &amp; Orders shows it only with "Include tests").
                                @if (! $paypal['sandboxSet']) Needs MEETLY_PAYPAL_CLIENT_ID_SANDBOX / MEETLY_PAYPAL_SECRET_SANDBOX in the environment. @endif
                            </p>
                            <p class="sub mt-3 mb-0">PayPal is used by LemonJuice.io's checkouts. anee.io's and Salpakan Generals' web stores keep their own PayPal settings.</p>
                        </div>
                    </div>
                </div>

                <div class="col-12">
                    <div class="card" id="soWho">
                        <div class="card-body">
                            <h4 class="card-title text-dark mb-1"><i class="bx bx-share-alt me-1"></i>Who uses these</h4>
                            <p class="text-secondary small mb-3">LemonJuice.io always does. Switch a business on to give its checkout the main accounts too: they are copied there now and after every change here, and its own payment settings are no longer the ones to change.</p>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <div class="form-check form-switch mb-1">
                                        <input class="form-check-input" type="checkbox" id="useOnAnee" name="useOnAnee" value="1" @checked(old('useOnAnee', $s['useOnAnee']))>
                                        <label class="form-check-label text-dark" for="useOnAnee">anee.io's checkout (credits)</label>
                                    </div>
                                    <div class="sub">
                                        @forelse ($mirror['anee'] as $kind => $line)
                                            <div>{{ $kind }}: <span class="text-dark">{{ $line }}</span></div>
                                        @empty
                                            Nothing ready to copy yet.
                                        @endforelse
                                        Copied into anee.io &rsaquo; Orders &rsaquo; Payment settings (its one GCash and one bank account).
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-check form-switch mb-1">
                                        <input class="form-check-input" type="checkbox" id="useOnTouristGuide" name="useOnTouristGuide" value="1" @checked(old('useOnTouristGuide', $s['useOnTouristGuide']))>
                                        <label class="form-check-label text-dark" for="useOnTouristGuide">TouristGuide.ph's Gold Points top-ups</label>
                                    </div>
                                    <div class="sub">
                                        @forelse ($mirror['touristguide'] as $kind => $line)
                                            <div>{{ $kind }}: <span class="text-dark">{{ $line }}</span></div>
                                        @empty
                                            No GCash account ready to copy yet.
                                        @endforelse
                                        GCash only: the site takes top-ups by GCash.
                                    </div>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary mt-3"><i class="bx bx-save me-1"></i>Save payment settings</button>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>

    {{-- Add / edit one account --}}
    <div class="modal fade" id="acctModal" tabindex="-1" aria-labelledby="acctTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <form method="POST" action="{{ route('settings-payments.account') }}" enctype="multipart/form-data" class="modal-content" id="acctForm">
                @csrf
                <input type="hidden" name="id" id="aId" value="">
                <input type="hidden" name="method" id="aMethod" value="gcash">
                <div class="modal-header">
                    <h5 class="modal-title text-dark" id="acctTitle">Account</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2">
                        <div class="col-md-6 js-bank">
                            <label class="form-label text-dark" for="aBank">Bank <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('bankName') is-invalid @enderror" id="aBank" name="bankName" maxlength="80" placeholder="e.g. BDO, BPI, UnionBank, Maya Bank">
                            <div class="invalid-feedback">@error('bankName'){{ $message }}@enderror</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-dark" for="aLabel">Label (only for you, optional)</label>
                            <input type="text" class="form-control" id="aLabel" name="label" maxlength="80" placeholder="e.g. Company account">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-dark" for="aName">Account name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control @error('accountName') is-invalid @enderror" id="aName" name="accountName" maxlength="80" required>
                            <div class="invalid-feedback">@error('accountName'){{ $message }}@enderror</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-dark" for="aNumber"><span class="js-gcash">GCash number</span><span class="js-bank">Account number</span> <span class="text-danger">*</span></label>
                            <input type="text" class="form-control mono @error('accountNumber') is-invalid @enderror" id="aNumber" name="accountNumber" maxlength="40" required>
                            <div class="invalid-feedback">@error('accountNumber'){{ $message }}@enderror</div>
                        </div>
                        <div class="col-md-6 js-bank">
                            <label class="form-label text-dark" for="aBranch">Branch (optional)</label>
                            <input type="text" class="form-control" id="aBranch" name="branch" maxlength="80">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-dark" for="aReceipt">Name, as receipts print it (optional)</label>
                            <input type="text" class="form-control" id="aReceipt" name="nameOnReceipt" maxlength="80" placeholder="e.g. JU•••N D.">
                            <small class="text-body-secondary">Blank: the account name. The AI check uses it when a receipt hides part of the name.</small>
                        </div>
                        <div class="col-12">
                            <label class="form-label text-dark" for="aNote">Note for the buyer (optional)</label>
                            <input type="text" class="form-control" id="aNote" name="note" maxlength="500" placeholder="e.g. Send the exact amount. InstaPay is instant.">
                        </div>
                        <div class="col-12 d-flex align-items-center gap-3 mt-2">
                            <img src="" alt="Current QR code" class="qr-preview d-none" id="aQrNow">
                            <div class="flex-fill">
                                <label class="form-label text-dark" for="aQr">QR code (picture, optional)</label>
                                <input type="file" class="form-control @error('qrFile') is-invalid @enderror" id="aQr" name="qrFile" accept="image/png,image/jpeg,image/webp">
                                <div class="invalid-feedback">@error('qrFile'){{ $message }}@enderror</div>
                                <div class="form-check mt-1 d-none" id="aQrRemoveBox">
                                    <input class="form-check-input" type="checkbox" id="aQrRemove" name="qrRemove" value="1">
                                    <label class="form-check-label text-dark" for="aQrRemove">Remove the QR code</label>
                                </div>
                                <small class="text-body-secondary">Shown to the buyer beside the number, to scan with their GCash or bank app.</small>
                            </div>
                        </div>
                        <div class="col-12 mt-2">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="aOn" name="isEnabled" value="1" checked>
                                <label class="form-check-label text-dark" for="aOn">Buyers see it</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="aSave"><i class="bx bx-save me-1"></i>Save</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Remove one account --}}
    <div class="modal fade" id="deleteModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title text-dark"><i class="bx bx-trash text-danger me-2"></i>Remove this account?</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-dark mb-1">Remove <strong id="deleteItemName"></strong>?</p>
                    <small class="text-secondary">Buyers no longer see it. Payments already made into it still show it.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger" id="confirmDelete">Remove</button>
                </div>
            </div>
        </div>
    </div>

    <div class="so-zoom" id="soZoom" role="dialog" aria-label="QR code"><img src="" alt="QR code"></div>
@endsection

@section('script')
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(function () {
    toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4500, escapeHtml: true };
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': @json(csrf_token()) } });
    const fail = (xhr, fallback) => toastr.error((xhr && xhr.responseJSON && xhr.responseJSON.message) || fallback, 'Error!');

    const $m = $('#acctModal');
    const modal = new bootstrap.Modal($m[0]);
    const titles = { gcash: ['Add a GCash account', 'Edit a GCash account'], bank: ['Add a bank account', 'Edit a bank account'] };

    function open(a) {
        const method = a.method || 'gcash';
        $('#aId').val(a.id || '');
        $('#aMethod').val(method);
        $('#acctTitle').text(titles[method][a.id ? 1 : 0]);
        $m.find('.js-bank').toggleClass('d-none', method !== 'bank');
        $m.find('.js-gcash').toggleClass('d-none', method === 'bank');
        $('#aBank').prop('required', method === 'bank').val(a.bankName || '');
        $('#aLabel').val(a.label || '');
        $('#aName').val(a.accountName || '');
        $('#aNumber').val(a.accountNumber || '').attr('placeholder', method === 'bank' ? 'e.g. 0012 3456 7890' : '09XXXXXXXXX')
            .attr('inputmode', method === 'bank' ? 'numeric' : 'tel');
        $('#aBranch').val(a.branch || '');
        $('#aReceipt').val(a.nameOnReceipt || '');
        $('#aNote').val(a.note || '');
        $('#aOn').prop('checked', a.isEnabled !== false);
        $('#aQr').val('');
        $('#aQrRemove').prop('checked', false);
        $('#aQrNow').toggleClass('d-none', !a.qrUrl).attr('src', a.qrUrl || '');
        $('#aQrRemoveBox').toggleClass('d-none', !a.qrUrl);
        modal.show();
    }

    $('.js-add').on('click', function () { $m.find('.is-invalid').removeClass('is-invalid'); open({ method: $(this).data('method') }); });
    $('.js-edit').on('click', function () { $m.find('.is-invalid').removeClass('is-invalid'); open($(this).data('account')); });
    $('#acctForm').on('submit', function () { $('#aSave').prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Saving…'); });

    @if ($reopen)
        {{-- The form came back with a problem: open it again as it was typed. --}}
        @php
            $reopenAccount = collect($accounts['gcash'])->concat($accounts['bank'])->first(fn ($a) => $a->id === $reopen);
            $base = $reopenAccount ? $json($reopenAccount) : ['method' => str_replace('new-', '', (string) $reopen), 'isEnabled' => true];
            $typed = array_filter(['label' => old('label'), 'bankName' => old('bankName'), 'accountName' => old('accountName'), 'accountNumber' => old('accountNumber'),
                'nameOnReceipt' => old('nameOnReceipt'), 'branch' => old('branch'), 'note' => old('note')], fn ($v) => $v !== null);
        @endphp
        open(Object.assign(@json($base), @json($typed), { isEnabled: @json((bool) old('isEnabled')) }));
        $m.find('[name="{{ $errors->keys()[0] ?? 'accountName' }}"]').addClass('is-invalid');
    @endif

    $('.js-toggle').on('change', function () {
        const $t = $(this);
        const on = $t.is(':checked');
        $t.prop('disabled', true);
        $.post(@json(route('settings-payments.account-toggle')), { id: $t.data('id'), on: on ? 1 : 0 })
            .done(function (r) {
                toastr.success(r.message, 'Saved');
                setTimeout(() => location.reload(), 700);
            })
            .fail(function (xhr) { $t.prop('checked', !on); fail(xhr, 'Could not change it.'); })
            .always(() => $t.prop('disabled', false));
    });

    let toDelete = null;
    const delModal = new bootstrap.Modal($('#deleteModal')[0]);
    $('.js-delete').on('click', function () {
        toDelete = { id: $(this).data('id'), row: $('#acct' + $(this).data('id')) };
        $('#deleteItemName').text($(this).data('name'));
        delModal.show();
    });
    $('#confirmDelete').on('click', function () {
        if (!toDelete) { return; }
        const $b = $(this).prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Removing…');
        $.post(@json(route('settings-payments.account-delete')), { id: toDelete.id })
            .done(function (r) {
                delModal.hide();
                toastr.success(r.message, 'Removed');
                setTimeout(() => location.reload(), 700);
            })
            .fail((xhr) => fail(xhr, 'Could not remove it.'))
            .always(function () { $b.prop('disabled', false).html('Remove'); toDelete = null; });
    });

    const $zoom = $('#soZoom');
    $('.js-zoom').on('click', function () { $zoom.find('img').attr('src', this.src); $zoom.addClass('is-on'); });
    $zoom.on('click', () => $zoom.removeClass('is-on'));
    $(document).on('keydown', (e) => { if (e.key === 'Escape') { $zoom.removeClass('is-on'); } });
});
</script>
@endsection
