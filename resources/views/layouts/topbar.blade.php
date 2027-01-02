<header id="page-topbar">
    <div class="navbar-header">
        <div class="d-flex">
            <!-- LOGO -->
            <div class="navbar-brand-box">
                <a href="{{ route('root') }}" class="logo logo-dark">
                    <span class="logo-sm">
                        <img src="{{ URL::asset('build/images/axis-mark.svg') }}" alt="DS AXIS" height="30">
                    </span>
                    <span class="logo-lg">
                        <img src="{{ URL::asset('build/images/axis-logo-dark.svg') }}" alt="DS AXIS" height="30">
                    </span>
                </a>

                <a href="{{ route('root') }}" class="logo logo-light">
                    <span class="logo-sm">
                        <img src="{{ URL::asset('build/images/axis-mark.svg') }}" alt="DS AXIS" height="30">
                    </span>
                    <span class="logo-lg">
                        <img src="{{ URL::asset('build/images/axis-logo-light.svg') }}" alt="DS AXIS" height="30">
                    </span>
                </a>
            </div>

            <button type="button" class="btn btn-sm px-3 font-size-16 header-item waves-effect" id="vertical-menu-btn">
                <i class="fa fa-fw fa-bars"></i>
            </button>

           <!-- App Search-->

    </div>

    <div class="d-flex">

        <div class="dropdown d-inline-block d-lg-none ms-2">
            <button type="button" class="btn header-item noti-icon waves-effect" id="page-header-search-dropdown"
                data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                <i class="mdi mdi-magnify"></i>
            </button>
            <div class="dropdown-menu dropdown-menu-lg dropdown-menu-end p-0"
                aria-labelledby="page-header-search-dropdown">

                <form class="p-3">
                    <div class="form-group m-0">
                        <div class="input-group">
                            <input type="text" class="form-control" placeholder="@lang('translation.Search')" aria-label="Search input">

                            <button class="btn btn-primary" type="submit"><i class="mdi mdi-magnify"></i></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

        <div class="dropdown d-inline-block">


        </div>




        <!-- Mailbox: the emails waiting for an answer (Services/Inbox/Waiting), on every page; the red number
             counts the ones not read yet, the list shows the read ones too (2026-12-31) -->
        @if (\Illuminate\Support\Facades\Route::has('mailbox.waiting') && \App\Support\ModuleAccess::can('mailbox'))
            @php $lfWaiting = \App\Modules\OutreachEngine\Services\Inbox\Waiting::summary((int) Auth::id()); @endphp
            <div class="dropdown d-inline-block" id="lfWaiting">
                <button type="button" class="btn header-item noti-icon waves-effect" id="lfWaitingBtn"
                    data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="Emails waiting for your answer">
                    <i class="bx bx-envelope"></i>
                    <span class="badge bg-danger rounded-pill{{ $lfWaiting['unread'] ? '' : ' d-none' }}" data-lf-waiting-count title="New emails waiting for your answer">{{ $lfWaiting['unread'] > 99 ? '99+' : $lfWaiting['unread'] }}</span>
                </button>
                <div class="dropdown-menu dropdown-menu-lg dropdown-menu-end p-0" aria-labelledby="lfWaitingBtn">
                    <div class="p-3 border-bottom">
                        <h6 class="m-0 text-dark">Waiting for your answer</h6>
                        <small class="text-secondary" id="lfWaitingSub"></small>
                    </div>
                    <div id="lfWaitingList" style="max-height: 340px; overflow-y: auto;"></div>
                    <div class="p-2 border-top d-grid">
                        <a class="btn btn-sm btn-link font-size-14 text-center" href="{{ route('mailbox.index') }}"><i class="mdi mdi-arrow-right-circle me-1"></i>Open the Inbox</a>
                    </div>
                </div>
            </div>
            <script>
            (function () {
                var URL = @json(route('mailbox.waiting'));
                var data = @json($lfWaiting);
                var busy = false;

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
                                '<h6 class="mb-1 text-dark text-truncate">' + esc(it.name) + (it.unread ? ' <span class="badge bg-danger ms-1">new</span>' : '') + '</h6>' +
                                '<div class="font-size-12 text-secondary">' +
                                    '<p class="mb-1 text-truncate">' + esc(it.subject || it.snippet) + '</p>' +
                                    '<p class="mb-0"><i class="mdi mdi-clock-outline"></i> ' + esc(it.at) + '</p>' +
                                '</div>' +
                            '</div>' +
                        '</div></a>';
                }

                function render(d) {
                    data = d || { count: 0, unread: 0, items: [] };
                    var n = data.count || 0, unread = data.unread || 0, items = data.items || [];
                    // the red numbers count only what is not read yet: a read email still waits in the list
                    document.querySelectorAll('[data-lf-waiting-count]').forEach(function (el) {
                        el.textContent = unread > 99 ? '99+' : String(unread);
                        el.classList.toggle('d-none', !unread);
                    });
                    var sub = document.getElementById('lfWaitingSub');
                    if (sub) sub.textContent = n ? n + (n === 1 ? ' conversation' : ' conversations') + (unread ? ', ' + unread + ' not read yet' : ', all read') : '';
                    var list = document.getElementById('lfWaitingList');
                    if (list) {
                        list.innerHTML = items.length
                            ? items.map(item).join('') + (n > items.length ? '<div class="px-3 py-2 small text-secondary">and ' + (n - items.length) + ' more in the Inbox</div>' : '')
                            : '<div class="text-center py-4 px-3"><i class="bx bx-check-circle text-success" style="font-size: 2rem;"></i>' +
                              '<p class="text-dark mt-1 mb-1">Nothing is waiting for an answer.</p><small class="text-secondary">New emails show here within a minute.</small></div>';
                    }
                    // the Inbox page also puts the number in its tab's title
                    if (window.LF_WAITING_TITLE) document.title = (unread ? '(' + unread + ') ' : '') + document.title.replace(/^\(\d+\+?\)\s*/, '');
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

                window.LfWaiting = { refresh: refresh };
                document.addEventListener('DOMContentLoaded', function () { render(data); });
                setInterval(function () { if (!document.hidden) refresh(); }, 60000);
                document.addEventListener('visibilitychange', function () { if (!document.hidden) refresh(); });
            })();
            </script>
        @endif

        <!-- Facebook > Marketplace manager: the chats waiting for an answer (FbmWaiting), on every page -->
        @if (\App\Support\ModuleAccess::can('facebook'))
            @include('facebook.marketplace._waiting-topbar')
        @endif

        <div class="dropdown d-inline-block">
            <button type="button" class="btn header-item waves-effect" id="page-header-user-dropdown"
                data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">

                <span class="d-none d-xl-inline-block ms-1" key="t-henry">{{ucfirst(Auth::user()->name)}}</span>
                <i class="mdi mdi-chevron-down d-none d-xl-inline-block"></i>
            </button>
            <div class="dropdown-menu dropdown-menu-end">
                <!-- item-->

                <a class="dropdown-item text-danger" href="javascript:void();" onclick="event.preventDefault(); document.getElementById('logout-form').submit();"><i class="bx bx-power-off font-size-16 align-middle me-1 text-danger"></i> <span key="t-logout">@lang('translation.Logout')</span></a>
                <form id="logout-form" action="{{ route('logout') }}" method="POST" style="display: none;">
                    @csrf
                </form>
            </div>
        </div>
        <div class="dropdown d-inline-block">
            <button type="button" class="btn header-item noti-icon right-bar-toggle waves-effect">
                <i class="bx bx-cog bx-spin"></i>
            </button>
        </div>
    </div>
</div>
</header>
