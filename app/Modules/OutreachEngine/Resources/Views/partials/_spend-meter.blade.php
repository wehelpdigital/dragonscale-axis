{{--
    Live spend meter: this month's Google and AI spend in pesos (and dollars)
    against the two monthly limits from Settings > Spending. Polls
    outreach.spend every 10 seconds while the tab is visible.

    Plain JavaScript on purpose: it sits in the page content, which renders
    before the layout loads jQuery.
--}}
<style>
    .spend-meter .spend-side { border: 1px solid #eff2f7; border-radius: 6px; padding: 12px 14px; height: 100%; }
    .spend-meter .spend-side.is-blocked { border-color: #f46a6a; background: #fef4f4; }
    .spend-meter .spend-bar { height: 8px; background: #eff2f7; border-radius: 4px; overflow: hidden; }
    .spend-meter .spend-fill { height: 100%; width: 0; border-radius: 4px; background: #34c38f; transition: width .4s ease; }
    .spend-meter .spend-amount { font-size: 1.35rem; font-weight: 600; }
    .spend-meter .spend-live { display: inline-block; width: 8px; height: 8px; border-radius: 50%; background: #34c38f; margin-right: 4px; }
    .spend-meter .spend-live.is-stale { background: #f1b44c; }
</style>

<div class="card spend-meter" id="spendMeter">
    <div class="card-body py-3">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
            <h6 class="text-dark mb-0">
                <i class="bx bx-wallet me-1"></i>Spend this month
                <span class="text-secondary fw-normal" data-sm="month"></span>
            </h6>
            <small class="text-secondary">
                <span class="spend-live" data-sm="live"></span>Live &middot; updated <span data-sm="at">&hellip;</span>
                &middot; <span data-sm="rate"></span>
                &middot; <a href="{{ route('outreach.settings', ['tab' => 'spending']) }}" class="text-primary">Limits</a>
            </small>
        </div>
        <div class="row g-3">
            <div class="col-md-6">
                <div class="spend-side" data-sm-side="google">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="text-secondary small">Google API (Places, Custom Search)</div>
                            <div class="spend-amount text-dark"><span data-sm="google-php">&#8369;0.00</span>
                                <small class="text-secondary fw-normal" data-sm="google-usd"></small></div>
                        </div>
                        <span class="badge bg-danger d-none" data-sm="google-paused">Paused</span>
                    </div>
                    <div class="spend-bar my-2"><div class="spend-fill" data-sm="google-bar"></div></div>
                    <small class="text-secondary d-block" data-sm="google-limit">No limit set</small>
                    <small class="text-secondary d-block" data-sm="google-detail"></small>
                </div>
            </div>
            <div class="col-md-6">
                <div class="spend-side" data-sm-side="ai">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div>
                            <div class="text-secondary small">AI (Claude tokens and web searches)</div>
                            <div class="spend-amount text-dark"><span data-sm="ai-php">&#8369;0.00</span>
                                <small class="text-secondary fw-normal" data-sm="ai-usd"></small></div>
                        </div>
                        <span class="badge bg-danger d-none" data-sm="ai-paused">Paused</span>
                    </div>
                    <div class="spend-bar my-2"><div class="spend-fill" data-sm="ai-bar"></div></div>
                    <small class="text-secondary d-block" data-sm="ai-limit">No limit set</small>
                    <small class="text-secondary d-block" data-sm="ai-detail"></small>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var URL = @json(route('outreach.spend'));
    var POLL_MS = 10000;
    var root = document.getElementById('spendMeter');
    if (!root || root.getAttribute('data-booted')) {
        return;
    }
    root.setAttribute('data-booted', '1');

    function el(key) {
        return root.querySelector('[data-sm="' + key + '"]');
    }

    function peso(value) {
        return '₱' + Number(value || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function dollars(value) {
        var number = Number(value || 0);
        var places = (number > 0 && number < 0.01) ? 4 : 2;
        return '$' + number.toLocaleString('en-US', { minimumFractionDigits: places, maximumFractionDigits: places });
    }

    function compact(value) {
        var number = Number(value || 0);
        if (number >= 1000000) { return (Math.round(number / 100000) / 10) + 'M'; }
        if (number >= 1000) { return (Math.round(number / 100) / 10) + 'K'; }
        return String(number);
    }

    function side(name, data, detail) {
        el(name + '-php').textContent = peso(data.php);
        el(name + '-usd').textContent = '(' + dollars(data.usd) + ')';
        el(name + '-detail').textContent = detail;

        var bar = el(name + '-bar');
        var box = root.querySelector('[data-sm-side="' + name + '"]');
        var percent = data.percent === null || data.percent === undefined ? 0 : Number(data.percent);

        bar.style.width = (data.limitPhp ? percent : 0) + '%';
        bar.style.background = data.blocked ? '#f46a6a' : (percent >= 80 ? '#f1b44c' : '#34c38f');
        box.classList.toggle('is-blocked', !!data.blocked);
        el(name + '-paused').classList.toggle('d-none', !data.blocked);

        el(name + '-limit').textContent = data.limitPhp
            ? (data.blocked
                ? 'Limit of ' + peso(data.limitPhp) + ' reached - paused until you raise it or the month ends'
                : percent + '% of the ' + peso(data.limitPhp) + ' monthly limit')
            : 'No monthly limit set';
    }

    function render(data) {
        el('month').textContent = '(' + data.monthLabel + ')';
        el('at').textContent = data.checkedAt;
        el('rate').textContent = '₱' + Number(data.rate).toFixed(2) + ' per $1';
        el('live').classList.remove('is-stale');

        side('google', data.google, Number(data.google.placesCalls || 0).toLocaleString('en-PH') + ' Places searches'
            + (data.google.customSearchCalls ? ', ' + data.google.customSearchCalls + ' Custom Search' : '')
            + ' (first 1,000 Places searches a month are free)');

        side('ai', data.ai, 'Tokens: ' + compact(data.tokens.input) + ' in, ' + compact(data.tokens.output) + ' out'
            + ' · ' + Number(data.ai.calls || 0).toLocaleString('en-PH') + ' AI calls'
            + ' · ' + Number(data.ai.webSearches || 0).toLocaleString('en-PH') + ' web searches');
    }

    function poll() {
        if (document.hidden) {
            return;
        }
        fetch(URL, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (json) {
                if (json && json.success && json.data) {
                    render(json.data);
                } else {
                    el('live').classList.add('is-stale');
                }
            })
            .catch(function () { el('live').classList.add('is-stale'); });
    }

    poll();
    setInterval(poll, POLL_MS);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { poll(); }
    });
})();
</script>
