{{-- Facebook > Marketplace manager (2026-12-25, the user: "create me a notification number if i have unanswered inbox message in the
     marketplace manager. also, check regularly even if i am not in the marketplace manager"): the chats waiting for your answer
     (FbmWaiting), in the top bar of every page. It asks for the number every minute (sooner just after "Check now"), puts it on the
     sidebar's and the manager's own badges ([data-fbm-waiting-count]) and says when a new chat starts waiting. Shown once the
     manager was opened. --}}
@if (\Illuminate\Support\Facades\Route::has('fb-marketplace.waiting') && class_exists(\App\Services\FbMarketplace\FbmWaiting::class))
    @php $fbmW = \App\Services\FbMarketplace\FbmWaiting::summary((int) Auth::id()); @endphp
    @if ($fbmW['used'])
        <div class="dropdown d-inline-block" id="fbmWaiting">
            <button type="button" class="btn header-item noti-icon waves-effect" id="fbmWaitingBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside"
                aria-haspopup="true" aria-expanded="false" title="Marketplace chats waiting for your answer" aria-label="Marketplace chats waiting for your answer">
                <i class="bx bx-store"></i>
                <span class="badge bg-danger rounded-pill{{ $fbmW['count'] ? '' : ' d-none' }}" data-fbm-waiting-count>{{ $fbmW['count'] > 99 ? '99+' : $fbmW['count'] }}</span>
            </button>
            <div class="dropdown-menu dropdown-menu-lg dropdown-menu-end p-0" aria-labelledby="fbmWaitingBtn">
                <div class="p-3 border-bottom">
                    <div class="d-flex align-items-center justify-content-between gap-2">
                        <h6 class="m-0 text-dark">Marketplace chats waiting</h6>
                        <button type="button" class="btn btn-sm btn-light text-nowrap" id="fbmWaitingCheck" title="The extension reads your Marketplace inbox at its next step (about a minute), then the chats with something new">
                            <i class="bx bx-refresh me-1" aria-hidden="true"></i>Check now
                        </button>
                    </div>
                    <small class="text-secondary d-block mt-1" id="fbmWaitingSub"></small>
                    <small class="d-block mt-1" id="fbmWaitingReads" aria-live="polite"></small>
                </div>
                <div id="fbmWaitingList" style="max-height: 340px; overflow-y: auto;"></div>
                <div class="p-2 border-top d-grid">
                    <a class="btn btn-sm btn-link font-size-14 text-center" href="{{ route('fb-marketplace.inbox', ['waiting' => 1]) }}"><i class="mdi mdi-arrow-right-circle me-1"></i>Open the Marketplace inbox</a>
                </div>
            </div>
        </div>
        <script>
        (function () {
            var URL = @json(route('fb-marketplace.waiting'));
            var CHECK = @json(route('fb-marketplace.inbox-check'));
            var data = @json($fbmW);
            // the Inbox page shows a new chat itself: no "new message" note there
            var onInbox = /^\/fb-marketplace-inbox$/.test(location.pathname);
            var busy = false;
            var seen = null;
            var count = null;
            var soonUntil = 0;

            function esc(s) {
                return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                    return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
                });
            }

            function item(it) {
                return '<a href="' + esc(it.url) + '" class="text-reset notification-item d-block">' +
                    '<div class="d-flex">' +
                        '<div class="avatar-xs me-3 flex-shrink-0"><span class="avatar-title rounded-circle font-size-14 text-white ' + (it.unread ? 'bg-primary' : 'bg-secondary') + '">' +
                            esc((it.name || '?').charAt(0).toUpperCase()) + '</span></div>' +
                        '<div class="flex-grow-1 overflow-hidden">' +
                            '<h6 class="mb-1 text-dark text-truncate">' + esc(it.name) + (it.unread ? ' <span class="badge bg-danger ms-1">new</span>' : '') +
                                (it.why ? ' <span class="badge bg-warning text-dark ms-1">' + esc(it.why) + '</span>' : '') + '</h6>' +
                            '<div class="font-size-12 text-secondary">' +
                                (it.about ? '<p class="mb-1 text-dark text-truncate">' + esc(it.about) + '</p>' : '') +
                                '<p class="mb-1 text-truncate">' + esc(it.line) + '</p>' +
                                (it.at ? '<p class="mb-0"><i class="mdi mdi-clock-outline"></i> ' + esc(it.at) + '</p>' : '') +
                            '</div>' +
                        '</div>' +
                    '</div></a>';
            }

            function render(d, quiet) {
                if (!d) return;
                data = d;
                var n = data.count || 0, items = data.items || [];
                // a chat that started waiting since the last look
                if (!quiet && !onInbox && seen && count !== null && n > count && window.toastr) {
                    var fresh = items.filter(function (it) { return !seen[it.id]; })[0];
                    if (fresh) {
                        toastr.info(esc(fresh.line || 'A new message'), 'Marketplace: ' + esc(fresh.name) + (fresh.about ? ' · ' + esc(fresh.about) : ''),
                            { timeOut: 10000, closeButton: true, onclick: function () { location.href = fresh.url; } });
                    }
                }
                seen = {};
                items.forEach(function (it) { seen[it.id] = true; });
                count = n;
                document.querySelectorAll('[data-fbm-waiting-count]').forEach(function (el) {
                    el.textContent = n > 99 ? '99+' : String(n);
                    el.classList.toggle('d-none', !n);
                });
                var sub = document.getElementById('fbmWaitingSub');
                if (sub) sub.textContent = n ? n + (n === 1 ? ' chat waits' : ' chats wait') + ' for your answer' + (data.unread ? ', ' + data.unread + ' not opened yet' : '') + '.' : '';
                var reads = document.getElementById('fbmWaitingReads');
                if (reads && data.reads) {
                    reads.textContent = data.reads.note || '';
                    reads.className = 'd-block mt-1 ' + (data.reads.ok ? 'text-secondary' : 'text-danger');
                }
                var list = document.getElementById('fbmWaitingList');
                if (list) {
                    list.innerHTML = items.length
                        ? items.map(item).join('') + (n > items.length ? '<div class="px-3 py-2 small text-secondary">and ' + (n - items.length) + ' more in the Marketplace inbox</div>' : '')
                        : '<div class="text-center py-4 px-3"><i class="bx bx-check-circle text-success" style="font-size: 2rem;"></i>' +
                          '<p class="text-dark mt-1 mb-1">No chat is waiting for an answer.</p><small class="text-secondary">A new message shows here within a minute of the extension reading your inbox.</small></div>';
                }
            }

            function refresh() {
                if (busy) return;
                busy = true;
                fetch(URL, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (res) { if (res && res.success) render(res.data); })
                    .catch(function () { /* signed out or offline: keep what shows */ })
                    .then(function () { busy = false; });
            }

            function check(btn) {
                var meta = document.querySelector('meta[name="csrf-token"]');
                btn.disabled = true;
                fetch(CHECK, { method: 'POST', credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': meta ? meta.getAttribute('content') : '' } })
                    .then(function (r) { return r.json().catch(function () { return null; }); })
                    .then(function (res) {
                        var reads = document.getElementById('fbmWaitingReads');
                        if (reads) {
                            reads.textContent = (res && res.message) || 'Could not ask for it.';
                            reads.className = 'd-block mt-1 ' + (res && res.success ? 'text-dark' : 'text-danger');
                        }
                        // for the next few minutes the number is asked for every 15 seconds
                        if (res && res.success) soonUntil = Date.now() + 4 * 60000;
                    })
                    .catch(function () {})
                    .then(function () { btn.disabled = false; });
            }

            window.FbmWaiting = { refresh: refresh, render: render };
            document.addEventListener('DOMContentLoaded', function () {
                render(data, true);
                var btn = document.getElementById('fbmWaitingCheck');
                if (btn) btn.addEventListener('click', function (e) { e.preventDefault(); check(btn); });
            });
            var tick = 0;
            setInterval(function () {
                tick++;
                if (document.hidden) return;
                if (Date.now() < soonUntil || tick % 4 === 0) refresh();
            }, 15000);
            document.addEventListener('visibilitychange', function () { if (!document.hidden) refresh(); });
        })();
        </script>
    @endif
@endif
