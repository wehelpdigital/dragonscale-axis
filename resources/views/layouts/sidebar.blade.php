<!-- ========== Left Sidebar Start ========== -->
<div class="vertical-menu">

    <div data-simplebar class="h-100">

        <!--- Sidemenu -->
        <div id="sidebar-menu">
            <!-- Left Menu Start -->
            <ul class="metismenu list-unstyled" id="side-menu">
                @php $ma = \App\Support\ModuleAccess::class; /* 2027-01-02: a sub account sees only its modules (config/modules.php) */ @endphp
                {{-- Sections (2026-12-17): Businesses, Marketing, Sales, Tools. Each module shows its own logo (public/images/ventures). --}}
                @if ($ma::canAny(['anisenso', 'touristguide', 'games', 'meetly', 'vetdentistry']))
                <li class="menu-title sb-section">Businesses</li>
                @endif

                {{-- Crypto Checker removed 2026-12-15: its tables are kept, nothing reads them. --}}

                @if ($ma::can('anisenso'))
                <!-- anee.io Navigation (the app was called Ani-Senso: its URLs and route names keep that name) -->
                <li class="{{ request()->is('anisenso*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('anisenso*') ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/anee.svg') }}" alt=""></i>
                        <span key="t-ani-senso">anee.io</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('anisenso*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('anisenso*') ? 'true' : 'false' }}">
                        {{-- Removed 2026-12-14: Course, Anee chat guide (How-to Guides covers it),
                             Tutorials, Email Layouts, AI Answers, Support, Member Media lists,
                             Knowledgebase and the old Website group. Their tables are kept. --}}
                        <li class="{{ request()->is('anisenso-schedule-manager*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-schedule-manager.index') }}" class="waves-effect {{ request()->is('anisenso-schedule-manager*') ? 'active' : '' }}">
                                <i class="bx bx-calendar-check"></i>
                                <span key="t-ani-senso-schedule">Schedule Manager</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-clients*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-clients.index') }}" class="waves-effect {{ request()->is('anisenso-clients*') ? 'active' : '' }}">
                                <i class="bx bx-group"></i>
                                <span key="t-anisenso-clients">Clients</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-ai-settings*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-ai-settings.index') }}" class="waves-effect {{ request()->is('anisenso-ai-settings*') ? 'active' : '' }}">
                                <i class="bx bx-brain"></i>
                                <span key="t-anisenso-ai-settings">anee.io AI</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-learned*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-learned.index') }}" class="waves-effect {{ request()->is('anisenso-learned*') ? 'active' : '' }}">
                                <i class="bx bx-book-bookmark"></i>
                                <span key="t-anisenso-learned">Learned by Anee</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-ads*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-ads.index') }}" class="waves-effect {{ request()->is('anisenso-ads*') ? 'active' : '' }}">
                                <i class="bx bx-purchase-tag-alt"></i>
                                <span key="t-anisenso-ads">Ads (free plan)</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-orders*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-orders.index') }}" class="waves-effect {{ request()->is('anisenso-orders*') ? 'active' : '' }}">
                                <i class="bx bx-receipt"></i>
                                <span key="t-anisenso-orders">Orders</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-landing*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-landing.index') }}" class="waves-effect {{ request()->is('anisenso-landing*') ? 'active' : '' }}">
                                <i class="bx bx-rocket"></i>
                                <span key="t-anisenso-landing">Landing page</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-site-pages*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-site-pages.index') }}" class="waves-effect {{ request()->is('anisenso-site-pages*') ? 'active' : '' }}">
                                <i class="bx bx-customize"></i>
                                <span key="t-anisenso-site-pages">Website pages</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-news-feeds*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-news-feeds.index') }}" class="waves-effect {{ request()->is('anisenso-news-feeds*') ? 'active' : '' }}">
                                <i class="bx bx-news"></i>
                                <span key="t-anisenso-news-feeds">Latest in Agriculture</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-newsletter*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-newsletter.index') }}" class="waves-effect {{ request()->is('anisenso-newsletter*') ? 'active' : '' }}">
                                <i class="bx bx-envelope"></i>
                                <span key="t-anisenso-newsletter">Newsletter</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-seo-keywords*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-seo-keywords.index') }}" class="waves-effect {{ request()->is('anisenso-seo-keywords*') ? 'active' : '' }}">
                                <i class="bx bx-purchase-tag-alt"></i>
                                <span key="t-anisenso-seo-keywords">SEO keywords</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-seo') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-seo.index') }}" class="waves-effect {{ request()->is('anisenso-seo') ? 'active' : '' }}">
                                <i class="bx bx-search-alt"></i>
                                <span key="t-anisenso-seo">Search indexing</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-phone-app*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-phone-app.index') }}" class="waves-effect {{ request()->is('anisenso-phone-app*') ? 'active' : '' }}">
                                <i class="bx bx-mobile-alt"></i>
                                <span key="t-anisenso-phone-app">Phone app keys</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-mail-settings*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-mail-settings.index') }}" class="waves-effect {{ request()->is('anisenso-mail-settings*') ? 'active' : '' }}">
                                <i class="bx bx-envelope"></i>
                                <span key="t-anisenso-mail-settings">Mail Settings</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-mail-log*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-mail-log.index') }}" class="waves-effect {{ request()->is('anisenso-mail-log*') ? 'active' : '' }}">
                                <i class="bx bx-mail-send"></i>
                                <span key="t-anisenso-mail-log">Mail Log</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-community*', 'anisenso-media-reels*') ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('anisenso-community*', 'anisenso-media-reels*') ? 'mm-active' : '' }}">
                                <i class="bx bx-conversation"></i>
                                <span key="t-anisenso-community">Community</span>
                            </a>
                            <ul class="sub-menu {{ request()->is('anisenso-community*', 'anisenso-media-reels*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('anisenso-community*', 'anisenso-media-reels*') ? 'true' : 'false' }}">
                                <li class="{{ request()->is('anisenso-community-plans*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-community.plans') }}" class="waves-effect {{ request()->is('anisenso-community-plans*') ? 'active' : '' }}">
                                        <i class="bx bx-spreadsheet"></i>
                                        <span key="t-anisenso-community-plans">Shared Plans</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-community-cofarmers*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-community.cofarmers') }}" class="waves-effect {{ request()->is('anisenso-community-cofarmers*') ? 'active' : '' }}">
                                        <i class="bx bx-link"></i>
                                        <span key="t-anisenso-community-cofarmers">Co-farmers</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-community-groups*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-community.groups') }}" class="waves-effect {{ request()->is('anisenso-community-groups*') ? 'active' : '' }}">
                                        <i class="bx bx-group"></i>
                                        <span key="t-anisenso-community-groups">Groups</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-community-reports*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-community.reports') }}" class="waves-effect {{ request()->is('anisenso-community-reports*') ? 'active' : '' }}">
                                        <i class="bx bx-flag"></i>
                                        <span key="t-anisenso-community-reports">Reports</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-community-members*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-community.members') }}" class="waves-effect {{ request()->is('anisenso-community-members*') ? 'active' : '' }}">
                                        <i class="bx bx-user"></i>
                                        <span key="t-anisenso-community-members">Members</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-community-announcements*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-community.announcements') }}" class="waves-effect {{ request()->is('anisenso-community-announcements*') ? 'active' : '' }}">
                                        <i class="bx bx-broadcast"></i>
                                        <span key="t-anisenso-community-announce">Announcements</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-blog*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-blog.index') }}" class="waves-effect {{ request()->is('anisenso-blog*') ? 'active' : '' }}">
                                        <i class="bx bx-news"></i>
                                        <span key="t-anisenso-blog">Technician's Blog</span>
                                    </a>
                                </li>
                                {{-- Public reels to moderate; was the last item left in Member Media (2026-12-14). --}}
                                <li class="{{ request()->is('anisenso-media-reels*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-media-reels') }}" class="waves-effect {{ request()->is('anisenso-media-reels*') ? 'active' : '' }}">
                                        <i class="bx bx-movie-play"></i>
                                        <span key="t-anisenso-media-reels">Reels &amp; Stories</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-help-guides*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-help-guides.index') }}" class="waves-effect {{ request()->is('anisenso-help-guides*') ? 'active' : '' }}">
                                        <i class="bx bx-help-circle"></i>
                                        <span key="t-anisenso-help-guides">How-to Guides</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-legal*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-legal.index') }}" class="waves-effect {{ request()->is('anisenso-legal*') ? 'active' : '' }}">
                                        <i class="bx bx-file"></i>
                                        <span key="t-anisenso-legal">Legal &amp; Info Pages</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                        <li class="{{ request()->is('anisenso-reviews*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-reviews.index') }}" class="waves-effect {{ request()->is('anisenso-reviews*') ? 'active' : '' }}">
                                <i class="bx bx-star"></i>
                                <span key="t-anisenso-reviews">App Reviews</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif

                @if ($ma::can('touristguide'))
                <!-- TouristGuidePh (Resort Guru) Navigation -->
                <li class="{{ request()->is('resort-guru*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('resort-guru*') ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/touristguideph.svg') }}" alt=""></i>
                        <span key="t-resort-guru">TouristGuidePh</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('resort-guru*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('resort-guru*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('resort-guru') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru.dashboard') }}" class="waves-effect {{ request()->is('resort-guru') ? 'active' : '' }}">
                                <i class="bx bx-tachometer"></i>
                                <span key="t-rg-dashboard">Dashboard</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-keywords*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-keywords.index') }}" class="waves-effect {{ request()->is('resort-guru-keywords*') ? 'active' : '' }}">
                                <i class="bx bx-key"></i>
                                <span key="t-rg-keywords">Keywords</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-trips*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-trips.index') }}" class="waves-effect {{ request()->is('resort-guru-trips*') ? 'active' : '' }}">
                                <i class="bx bx-map-alt"></i>
                                <span key="t-rg-trips">Trips &amp; Travelers</span>
                            </a>
                        </li>
                        @php
                            $rgNewInquiries = 0;
                            try {
                                if (\App\Support\RgDb::schema()->hasTable('rg_business_inquiries')) {
                                    $rgNewInquiries = \App\Support\RgDb::table('rg_business_inquiries')->where('status', 'new')->count();
                                }
                            } catch (\Throwable $e) {
                                $rgNewInquiries = 0;
                            }
                        @endphp
                        <li class="{{ request()->is('resort-guru-inquiries*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-inquiries.index') }}" class="waves-effect {{ request()->is('resort-guru-inquiries*') ? 'active' : '' }}">
                                <i class="bx bx-envelope"></i>
                                <span key="t-rg-inquiries">Business Inquiries</span>
                                @if($rgNewInquiries)<span class="badge rounded-pill bg-danger float-end">{{ $rgNewInquiries }}</span>@endif
                            </a>
                        </li>
                        @if (Route::has('resort-guru-email-flows'))
                        {{-- Email flows (2026-12-23): emails that go out by themselves to inquiries, travelers and business owners --}}
                        <li class="{{ request()->is('resort-guru-email*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-email-flows') }}" class="waves-effect {{ request()->is('resort-guru-email*') ? 'active' : '' }}">
                                <i class="bx bx-mail-send"></i>
                                <span key="t-rg-email-flows">Email flows</span>
                            </a>
                        </li>
                        @endif
                        <li class="{{ request()->is('resort-guru-owners*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-owners.index') }}" class="waves-effect {{ request()->is('resort-guru-owners*') ? 'active' : '' }}">
                                <i class="bx bx-user"></i>
                                <span key="t-rg-clients">Clients</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-store-traffic*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-store-traffic.index') }}" class="waves-effect {{ request()->is('resort-guru-store-traffic*') ? 'active' : '' }}">
                                <i class="bx bx-line-chart"></i>
                                <span key="t-rg-store-traffic">Store traffic</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-resorts*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-resorts.index') }}" class="waves-effect {{ request()->is('resort-guru-resorts*') ? 'active' : '' }}">
                                <i class="bx bx-building-house"></i>
                                <span key="t-rg-properties">Properties</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-listings*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-listings.index') }}" class="waves-effect {{ request()->is('resort-guru-listings*') ? 'active' : '' }}">
                                <i class="bx bx-trophy"></i>
                                <span key="t-rg-listings">Listings &amp; Bids</span>
                            </a>
                        </li>
                        @php
                            // Child add/edit/blocks pages of the merged modules should keep Spots highlighted.
                            $rgSpotsActive = request()->is('resort-guru-spots*', 'resort-guru-tourist-spots*', 'resort-guru-restaurants*', 'resort-guru-adventures*', 'resort-guru-fiestas*');
                        @endphp
                        <li class="{{ $rgSpotsActive ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-spots.index') }}" class="waves-effect {{ $rgSpotsActive ? 'active' : '' }}">
                                <i class="bx bx-map-pin"></i>
                                <span key="t-rg-spots">Spots</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-gp*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-gp.index') }}" class="waves-effect {{ request()->is('resort-guru-gp*') ? 'active' : '' }}">
                                <i class="bx bx-coin-stack"></i>
                                <span key="t-rg-gp">Gold Points</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-gcash*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-gcash.index') }}" class="waves-effect {{ request()->is('resort-guru-gcash*') ? 'active' : '' }}">
                                <i class="bx bx-wallet"></i>
                                <span key="t-rg-gcash">GCash Approvals</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-blog*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-blog.index') }}" class="waves-effect {{ request()->is('resort-guru-blog*') ? 'active' : '' }}">
                                <i class="bx bx-news"></i>
                                <span key="t-rg-blog">Blog</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-static*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-static.index') }}" class="waves-effect {{ request()->is('resort-guru-static*') ? 'active' : '' }}">
                                <i class="bx bx-detail"></i>
                                <span key="t-rg-site-pages">Site Pages</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-media*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-media.index') }}" class="waves-effect {{ request()->is('resort-guru-media*') ? 'active' : '' }}">
                                <i class="bx bx-image"></i>
                                <span key="t-rg-media">Media Library</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-authors*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-authors.index') }}" class="waves-effect {{ request()->is('resort-guru-authors*') ? 'active' : '' }}">
                                <i class="bx bx-user-pin"></i>
                                <span key="t-rg-authors">Authors</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-settings*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-settings.index') }}" class="waves-effect {{ request()->is('resort-guru-settings*') ? 'active' : '' }}">
                                <i class="bx bx-cog"></i>
                                <span key="t-rg-settings">Settings</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('resort-guru-test-guides*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-test-guides.index') }}" class="waves-effect {{ request()->is('resort-guru-test-guides*') ? 'active' : '' }}">
                                <i class="bx bx-test-tube"></i>
                                <span key="t-rg-test-guides">Test Guides</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif

                @if ($ma::can('games'))
                <!-- Games Navigation: one sub-menu per game (Salpakan Generals first; it was Salpakan Tactics! until 2026-12-23), then Tupad Run -->
                @php
                    // A player's own page belongs under Players.
                    $gsPlayersPage = request()->is('games-salpakan-players*');
                @endphp
                <li class="{{ request()->is('games-*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('games-*') ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/dragonscale-games.svg') }}" alt=""></i>
                        <span key="t-games">Games</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('games-*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('games-*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('games-salpakan*') ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('games-salpakan*') ? 'mm-active' : '' }}">
                                <i class="bx bx-crown"></i>
                                <span key="t-games-salpakan">Salpakan Generals</span>
                            </a>
                            <ul class="sub-menu {{ request()->is('games-salpakan*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('games-salpakan*') ? 'true' : 'false' }}">
                                <li class="{{ $gsPlayersPage ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-salpakan-players.index') }}" class="waves-effect {{ $gsPlayersPage ? 'active' : '' }}">
                                        <i class="bx bx-group"></i>
                                        <span key="t-games-salpakan-players">Players</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('games-salpakan-usage*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-salpakan-usage.index') }}" class="waves-effect {{ request()->is('games-salpakan-usage*') ? 'active' : '' }}">
                                        <i class="bx bx-history"></i>
                                        <span key="t-games-salpakan-usage">Usage History</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('games-salpakan-inactive*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-salpakan-inactive.index') }}" class="waves-effect {{ request()->is('games-salpakan-inactive*') ? 'active' : '' }}">
                                        <i class="bx bx-user-x"></i>
                                        <span key="t-games-salpakan-inactive">Inactive Players</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('games-salpakan-sales*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-salpakan-sales.index') }}" class="waves-effect {{ request()->is('games-salpakan-sales*') ? 'active' : '' }}">
                                        <i class="bx bx-cart"></i>
                                        <span key="t-games-salpakan-sales">Sales &amp; Orders</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('games-salpakan-reports*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-salpakan-reports.index') }}" class="waves-effect {{ request()->is('games-salpakan-reports*') ? 'active' : '' }}">
                                        <i class="bx bx-line-chart"></i>
                                        <span key="t-games-salpakan-reports">Reports</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('games-salpakan-support*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-salpakan-support.index') }}" class="waves-effect {{ request()->is('games-salpakan-support*') ? 'active' : '' }}">
                                        <i class="bx bx-support"></i>
                                        <span key="t-games-salpakan-support">Support</span>
                                    </a>
                                </li>
                                @if (Route::has('games-salpakan-email-flows'))
                                {{-- Email flows (2026-12-23): new players, players who stopped playing, buyers, newsletters --}}
                                <li class="{{ request()->is('games-salpakan-email*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-salpakan-email-flows') }}" class="waves-effect {{ request()->is('games-salpakan-email*') ? 'active' : '' }}">
                                        <i class="bx bx-mail-send"></i>
                                        <span key="t-games-salpakan-email">Email flows</span>
                                    </a>
                                </li>
                                @endif
                                <li class="{{ request()->is('games-salpakan-settings*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-salpakan-settings.index') }}" class="waves-effect {{ request()->is('games-salpakan-settings*') ? 'active' : '' }}">
                                        <i class="bx bx-cog"></i>
                                        <span key="t-games-salpakan-settings">Settings</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                        {{-- Tupad Run (2026-12-30): its app reports to AXIS itself; players, rankings, usage & runs, ads --}}
                        <li class="{{ request()->is('games-tupad*') ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('games-tupad*') ? 'mm-active' : '' }}">
                                <i class="bx bx-run"></i>
                                <span key="t-games-tupad">Tupad Run</span>
                            </a>
                            <ul class="sub-menu {{ request()->is('games-tupad*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('games-tupad*') ? 'true' : 'false' }}">
                                <li class="{{ request()->is('games-tupad-players*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-tupad-players.index') }}" class="waves-effect {{ request()->is('games-tupad-players*') ? 'active' : '' }}">
                                        <i class="bx bx-group"></i>
                                        <span key="t-games-tupad-players">Players</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('games-tupad-rankings*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-tupad-rankings.index') }}" class="waves-effect {{ request()->is('games-tupad-rankings*') ? 'active' : '' }}">
                                        <i class="bx bx-trophy"></i>
                                        <span key="t-games-tupad-rankings">Rankings</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('games-tupad-usage*', 'games-tupad-runs*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-tupad-usage.index') }}" class="waves-effect {{ request()->is('games-tupad-usage*', 'games-tupad-runs*') ? 'active' : '' }}">
                                        <i class="bx bx-line-chart"></i>
                                        <span key="t-games-tupad-usage">Usage &amp; Runs</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('games-tupad-settings*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-tupad-settings.index') }}" class="waves-effect {{ request()->is('games-tupad-settings*') ? 'active' : '' }}">
                                        <i class="bx bx-cog"></i>
                                        <span key="t-games-tupad-settings">Settings &amp; Ads</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                        <li class="{{ request()->is('games-site*', 'games-payments*') ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('games-site*', 'games-payments*') ? 'mm-active' : '' }}">
                                <i class="bx bx-globe"></i>
                                <span key="t-games-site">Website</span>
                            </a>
                            <ul class="sub-menu {{ request()->is('games-site*', 'games-payments*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('games-site*', 'games-payments*') ? 'true' : 'false' }}">
                                <li class="{{ request()->is('games-site*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-site.index') }}" class="waves-effect {{ request()->is('games-site*') ? 'active' : '' }}">
                                        <i class="bx bx-grid-alt"></i>
                                        <span key="t-games-site-games">Games &amp; Site</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('games-payments*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-payments.index') }}" class="waves-effect {{ request()->is('games-payments*') ? 'active' : '' }}">
                                        <i class="bx bx-wallet"></i>
                                        <span key="t-games-payments">Payments</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </li>
                @endif

                @if ($ma::can('meetly'))
                <!-- Meetly Navigation: the video-meeting SaaS (dashboard, clients, payments, support, settings). URLs start /saas-meetly (never /meetly: Meet's entry matches meet*) -->
                @php
                    $meetlyBadges = \App\Services\Meetly\MeetlyBadges::counts();
                @endphp
                <li class="{{ request()->is('saas-meetly*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('saas-meetly*') ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/lemonjuice.svg') }}" alt=""></i>
                        <span key="t-meetly">LemonJuice</span>
                        @if ($meetlyBadges['total'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto me-2">{{ $meetlyBadges['total'] }}</span>@endif
                    </a>
                    <ul class="sub-menu {{ request()->is('saas-meetly*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('saas-meetly*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('saas-meetly') ? 'mm-active' : '' }}">
                            <a href="{{ route('meetly.dashboard') }}" class="waves-effect {{ request()->is('saas-meetly') ? 'active' : '' }}">
                                <i class="bx bx-line-chart"></i>
                                <span key="t-meetly-dashboard">Dashboard</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('saas-meetly-client*') ? 'mm-active' : '' }}">
                            <a href="{{ route('meetly-clients.index') }}" class="waves-effect {{ request()->is('saas-meetly-client*') ? 'active' : '' }}">
                                <i class="bx bx-group"></i>
                                <span key="t-meetly-clients">Clients</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('saas-meetly-payment*') ? 'mm-active' : '' }}">
                            <a href="{{ route('meetly-payments.index') }}" class="waves-effect {{ request()->is('saas-meetly-payment*') ? 'active' : '' }}">
                                <i class="bx bx-receipt"></i>
                                <span key="t-meetly-payments">Payments</span>
                                @if ($meetlyBadges['reviews'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto">{{ $meetlyBadges['reviews'] }}</span>@endif
                            </a>
                        </li>
                        <li class="{{ request()->is('saas-meetly-subscriptions*') ? 'mm-active' : '' }}">
                            <a href="{{ route('meetly-subscriptions.index') }}" class="waves-effect {{ request()->is('saas-meetly-subscriptions*') ? 'active' : '' }}">
                                <i class="bx bx-refresh"></i>
                                <span key="t-meetly-subscriptions">Subscriptions</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('saas-meetly-sales*') ? 'mm-active' : '' }}">
                            <a href="{{ route('meetly-reports.sales') }}" class="waves-effect {{ request()->is('saas-meetly-sales*') ? 'active' : '' }}">
                                <i class="bx bx-line-chart"></i>
                                <span key="t-meetly-sales">Sales report</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('saas-meetly-support*', 'saas-meetly-ticket*') ? 'mm-active' : '' }}">
                            <a href="{{ route('meetly-support.index') }}" class="waves-effect {{ request()->is('saas-meetly-support*', 'saas-meetly-ticket*') ? 'active' : '' }}">
                                <i class="bx bx-help-circle"></i>
                                <span key="t-meetly-support">Support</span>
                                @if ($meetlyBadges['support'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto" title="Open support tickets">{{ $meetlyBadges['support'] }}</span>@endif
                            </a>
                        </li>
                        <li class="{{ request()->is('saas-meetly-settings*') ? 'mm-active' : '' }}">
                            <a href="{{ route('meetly-settings.index') }}" class="waves-effect {{ request()->is('saas-meetly-settings*') ? 'active' : '' }}">
                                <i class="bx bx-cog"></i>
                                <span key="t-meetly-settings">Settings</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif

                <!-- Veterinary Dentistry (2027-01-02, app/Modules/VetDentistry): its own sub-modules (Group Poster, SEO Manager, Email support,
                     AI Event Creator, ClassMarker) and its WordPress sites. URLs start /vd-. -->
                @if ($ma::can('vetdentistry') && view()->exists('vd::partials.sidebar'))
                    @include('vd::partials.sidebar')
                @endif

                @if ($ma::canAny(['studio', 'facebook', 'swipes', 'linkedin', 'outreach', 'crm', 'seo']))
                <li class="menu-title sb-section">Marketing</li>
                @endif

                @if ($ma::can('studio'))
                <!-- Studio Navigation: record / upload / AI, the video editor, and the multi-platform scheduler for every company -->
                @php
                    $studioBadges = \App\Services\Studio\StudioBadges::counts();
                    // Facebook (groups, group campaign) and the Swipe file have their own groups since 2026-12-17.
                    $studioOpen = request()->is('studio*') && ! request()->is('studio-group*', 'studio-swipes*');
                @endphp
                <li class="{{ $studioOpen ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ $studioOpen ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/studio.svg') }}" alt=""></i>
                        <span key="t-studio">Studio</span>
                        @if ($studioBadges['total'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto me-2">{{ $studioBadges['total'] }}</span>@endif
                    </a>
                    <ul class="sub-menu {{ $studioOpen ? 'mm-show' : '' }}" aria-expanded="{{ $studioOpen ? 'true' : 'false' }}">
                        <li class="{{ request()->is('studio', 'studio-create', 'studio-editor*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio.index') }}" class="waves-effect {{ request()->is('studio', 'studio-create', 'studio-editor*') ? 'active' : '' }}">
                                <i class="bx bx-film"></i>
                                <span key="t-studio-create">Create & edit</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('studio-record*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-record.index') }}" class="waves-effect {{ request()->is('studio-record*') ? 'active' : '' }}">
                                <i class="bx bx-video-recording"></i>
                                <span key="t-studio-record">Record</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('studio-design*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-design.index') }}" class="waves-effect {{ request()->is('studio-design*') ? 'active' : '' }}">
                                <i class="bx bx-palette"></i>
                                <span key="t-studio-design">Design a post</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('studio-make*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-make.index') }}" class="waves-effect {{ request()->is('studio-make*') ? 'active' : '' }}">
                                <i class="bx bxs-magic-wand"></i>
                                <span key="t-studio-make">AI post maker</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('studio-posts*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-posts.index') }}" class="waves-effect {{ request()->is('studio-posts*') ? 'active' : '' }}">
                                <i class="bx bx-collection"></i>
                                <span key="t-studio-posts">Post library</span>
                            </a>
                        </li>
                        @if (Route::has('studio-writing.index'))
                        <li class="{{ request()->is('studio-writing*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-writing.index') }}" class="waves-effect {{ request()->is('studio-writing*') ? 'active' : '' }}">
                                <i class="bx bx-pen"></i>
                                <span key="t-studio-writing">My writing</span>
                            </a>
                        </li>
                        @endif
                        @if (Route::has('studio-exports.index'))
                        <li class="{{ request()->is('studio-exports*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-exports.index') }}" class="waves-effect {{ request()->is('studio-exports*') ? 'active' : '' }}">
                                <i class="bx bx-export"></i>
                                <span key="t-studio-exports">Exports</span>
                            </a>
                        </li>
                        @endif
                        @if (Route::has('studio-media-library.index'))
                        <li class="{{ request()->is('studio-media-library*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-media-library.index') }}" class="waves-effect {{ request()->is('studio-media-library*') ? 'active' : '' }}">
                                <i class="bx bx-images"></i>
                                <span key="t-studio-media-library">Media library</span>
                            </a>
                        </li>
                        @endif
                        <li class="{{ request()->is('studio-scheduler*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-scheduler.index') }}" class="waves-effect {{ request()->is('studio-scheduler*') ? 'active' : '' }}">
                                <i class="bx bx-calendar-event"></i>
                                <span key="t-studio-scheduler">Scheduler</span>
                                @if ($studioBadges['failed'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto">{{ $studioBadges['failed'] }}</span>@endif
                            </a>
                        </li>
                        @if (Route::has('studio-drafts.index'))
                        <li class="{{ request()->is('studio-drafts*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-drafts.index') }}" class="waves-effect {{ request()->is('studio-drafts*') ? 'active' : '' }}">
                                <i class="bx bx-save"></i>
                                <span key="t-studio-drafts">Drafts</span>
                                @php
                                    try {
                                        $studioDrafts = \App\Http\Controllers\Studio\StudioDraftsController::count((int) auth()->id());
                                    } catch (\Throwable $e) {
                                        $studioDrafts = 0;
                                    }
                                @endphp
                                @if ($studioDrafts > 0)<span class="badge rounded-pill bg-light text-dark float-end ms-auto" title="Drafts to finish">{{ $studioDrafts }}</span>@endif
                            </a>
                        </li>
                        @endif
                        @if (Route::has('studio-logs.index'))
                        <li class="{{ request()->is('studio-logs*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-logs.index') }}" class="waves-effect {{ request()->is('studio-logs*') ? 'active' : '' }}">
                                <i class="bx bx-history"></i>
                                <span key="t-studio-logs">Logs</span>
                            </a>
                        </li>
                        @endif
                        @if (Route::has('studio-flows.index'))
                        <li class="{{ request()->is('studio-flows*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-flows.index') }}" class="waves-effect {{ request()->is('studio-flows*') ? 'active' : '' }}">
                                <i class="bx bx-git-branch"></i>
                                <span key="t-studio-flows">Flows</span>
                                @php
                                    // shares to the profile and into groups waiting for the admin: approved in Flows
                                    try {
                                        $shareReview = ($studioBadges['review'] ?? 0) + \App\Services\Studio\StudioGroupShares::reviewCount((int) auth()->id());
                                    } catch (\Throwable $e) {
                                        $shareReview = (int) ($studioBadges['review'] ?? 0);
                                    }
                                @endphp
                                @if ($shareReview > 0)<span class="badge rounded-pill bg-warning text-dark float-end ms-auto" title="Shares to your profile or groups waiting for your OK">{{ $shareReview }}</span>@endif
                            </a>
                        </li>
                        @endif
                        <li class="{{ request()->is('studio-analytics*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-analytics.index') }}" class="waves-effect {{ request()->is('studio-analytics*') ? 'active' : '' }}">
                                <i class="bx bx-bar-chart-alt-2"></i>
                                <span key="t-studio-analytics">Results</span>
                            </a>
                        </li>
                        @if (Route::has('studio-growth.index'))
                        <li class="{{ request()->is('studio-growth*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-growth.index') }}" class="waves-effect {{ request()->is('studio-growth*') ? 'active' : '' }}">
                                <i class="bx bx-line-chart"></i>
                                <span key="t-studio-growth">Page growth</span>
                            </a>
                        </li>
                        @endif
                        <li class="{{ request()->is('studio-settings*', 'studio-oauth*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-settings.index') }}" class="waves-effect {{ request()->is('studio-settings*', 'studio-oauth*') ? 'active' : '' }}">
                                <i class="bx bx-cog"></i>
                                <span key="t-studio-settings">Settings</span>
                                @if ($studioBadges['reconnect'] > 0)<span class="badge rounded-pill bg-warning text-dark float-end ms-auto">{{ $studioBadges['reconnect'] }}</span>@endif
                            </a>
                        </li>
                    </ul>
                </li>
                @endif

                @if ($ma::can('swipes'))
                <!-- Swipe file (its own module since 2026-12-17): posts saved from social sites with the "DS AXIS Swipe File" extension -->
                @if (Route::has('studio-swipes.index'))
                <li class="{{ request()->is('studio-swipes*') ? 'mm-active' : '' }}">
                    <a href="{{ route('studio-swipes.index') }}" class="waves-effect {{ request()->is('studio-swipes*') ? 'active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/swipe-file.svg') }}" alt=""></i>
                        <span key="t-swipe-file">Swipe file</span>
                    </a>
                </li>
                @endif
                @endif

                @if ($ma::can('facebook'))
                <!-- Facebook (2026-12-17): the signed-in admin's own Facebook growth (each admin their own, 2026-12-31), apart from Studio but run through it (the Sharer extension,
                     the Studio's companies and groups). 2026-12-23: in three parts: Group manager (the groups he is in, the group
                     campaign), Friend finder, and Marketplace manager (his Marketplace listings and its inbox, answered by flows).
                     2026-12-29: Comments manager (the comments on his posts answered by the AI's replies he approves, and Invite people) -->
                @php
                    $fbOpen = request()->is('fb-friends*', 'studio-group*', 'fb-marketplace*', 'fb-comments*', 'fb-invites*');
                    $fbCommentsOpen = request()->is('fb-comments*', 'fb-invites*');
                    // (2026-12-29) the replies the AI wrote that wait for your OK
                    $fbcToApprove = 0;
                    try {
                        $fbcToApprove = class_exists(\App\Services\FbComments\FbComments::class) && \App\Services\FbComments\FbComments::installed() ? \App\Services\FbComments\FbComments::toApproveCount((int) auth()->id()) : 0;
                    } catch (\Throwable $e) {
                        $fbcToApprove = 0;
                    }
                    $fbGroupsOpen = request()->is('studio-group*');
                    $fbFriendsOpen = request()->is('fb-friends*');
                    $fbMarketOpen = request()->is('fb-marketplace*');
                    // (2026-12-25) the Marketplace chats waiting for your answer (FbmWaiting; the top bar's icon keeps these up to date)
                    $fbMarketWaiting = 0;
                    try {
                        $fbMarketWaiting = class_exists(\App\Services\FbMarketplace\FbmWaiting::class) ? \App\Services\FbMarketplace\FbmWaiting::summary((int) auth()->id())['count'] : 0;
                    } catch (\Throwable $e) {
                        $fbMarketWaiting = 0;
                    }
                @endphp
                <li class="{{ $fbOpen ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ $fbOpen ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/facebook.svg') }}" alt=""></i>
                        <span key="t-facebook">Facebook</span>
                        <span class="badge rounded-pill bg-danger float-end{{ $fbMarketWaiting ? '' : ' d-none' }}" data-fbm-waiting-count title="Marketplace chats waiting for your answer">{{ $fbMarketWaiting > 99 ? '99+' : $fbMarketWaiting }}</span>
                    </a>
                    <ul class="sub-menu {{ $fbOpen ? 'mm-show' : '' }}" aria-expanded="{{ $fbOpen ? 'true' : 'false' }}">
                        @if (Route::has('studio-groups.index') || Route::has('studio-group-campaign.index'))
                        {{-- Group manager: the groups he is in, the Group finder (2026-12-27: batches per company that find and join groups),
                             and the group campaign (one company's Page posts shared more often into a few groups) --}}
                        <li class="{{ $fbGroupsOpen ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ $fbGroupsOpen ? 'mm-active' : '' }}">
                                <i class="bx bx-group"></i>
                                <span key="t-fb-group-manager">Group manager</span>
                            </a>
                            <ul class="sub-menu {{ $fbGroupsOpen ? 'mm-show' : '' }}" aria-expanded="{{ $fbGroupsOpen ? 'true' : 'false' }}">
                                @if (Route::has('studio-groups.index'))
                                <li class="{{ request()->is('studio-groups*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('studio-groups.index') }}" class="waves-effect {{ request()->is('studio-groups*') ? 'active' : '' }}">
                                        <i class="bx bx-list-ul"></i>
                                        <span key="t-studio-groups">Groups</span>
                                    </a>
                                </li>
                                @endif
                                @if (Route::has('studio-group-finder.index'))
                                <li class="{{ request()->is('studio-group-finder*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('studio-group-finder.index') }}" class="waves-effect {{ request()->is('studio-group-finder*') ? 'active' : '' }}">
                                        <i class="bx bx-search-alt"></i>
                                        <span key="t-studio-group-finder">Group finder</span>
                                    </a>
                                </li>
                                @endif
                                @if (Route::has('studio-group-campaign.index'))
                                <li class="{{ request()->is('studio-group-campaign*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('studio-group-campaign.index') }}" class="waves-effect {{ request()->is('studio-group-campaign*') ? 'active' : '' }}">
                                        <i class="bx bx-target-lock"></i>
                                        <span key="t-studio-group-campaign">Group campaign</span>
                                    </a>
                                </li>
                                @endif
                            </ul>
                        </li>
                        @endif
                        @if (Route::has('fb-friends.index'))
                        {{-- Friend finder (2026-12-17): John Tugare's profile befriends active, high-follower people, in batches --}}
                        <li class="{{ $fbFriendsOpen ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ $fbFriendsOpen ? 'mm-active' : '' }}">
                                <i class="bx bx-user-plus"></i>
                                <span key="t-fb-friend-finder">Friend finder</span>
                            </a>
                            <ul class="sub-menu {{ $fbFriendsOpen ? 'mm-show' : '' }}" aria-expanded="{{ $fbFriendsOpen ? 'true' : 'false' }}">
                                <li class="{{ request()->is('fb-friends') || request()->is('fb-friends-batch*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-friends.index') }}" class="waves-effect {{ request()->is('fb-friends') || request()->is('fb-friends-batch*') ? 'active' : '' }}">
                                        <i class="bx bx-layer"></i>
                                        <span key="t-fb-friends">Batches</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('fb-friends-people*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-friends.people') }}" class="waves-effect {{ request()->is('fb-friends-people*') ? 'active' : '' }}">
                                        <i class="bx bx-group"></i>
                                        <span key="t-fb-friends-people">People</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('fb-friends-reports*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-friends.reports') }}" class="waves-effect {{ request()->is('fb-friends-reports*') ? 'active' : '' }}">
                                        <i class="bx bx-bar-chart-alt-2"></i>
                                        <span key="t-fb-friends-reports">Reports</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('fb-friends-settings*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-friends.settings') }}" class="waves-effect {{ request()->is('fb-friends-settings*') ? 'active' : '' }}">
                                        <i class="bx bx-cog"></i>
                                        <span key="t-fb-friends-settings">Settings</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                        @endif
                        @if (Route::has('fb-marketplace.index'))
                        {{-- Marketplace manager (2026-12-23): his Marketplace listings, and its inbox answered by flows with the AI --}}
                        <li class="{{ $fbMarketOpen ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ $fbMarketOpen ? 'mm-active' : '' }}">
                                <i class="bx bx-store"></i>
                                <span key="t-fb-marketplace">Marketplace manager</span>
                                <span class="badge rounded-pill bg-danger float-end ms-auto me-2{{ $fbMarketWaiting ? '' : ' d-none' }}" data-fbm-waiting-count title="Marketplace chats waiting for your answer">{{ $fbMarketWaiting > 99 ? '99+' : $fbMarketWaiting }}</span>
                            </a>
                            <ul class="sub-menu {{ $fbMarketOpen ? 'mm-show' : '' }}" aria-expanded="{{ $fbMarketOpen ? 'true' : 'false' }}">
                                <li class="{{ request()->is('fb-marketplace') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-marketplace.index') }}" class="waves-effect {{ request()->is('fb-marketplace') ? 'active' : '' }}">
                                        <i class="bx bx-home-alt"></i>
                                        <span key="t-fb-marketplace-home">Overview</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('fb-marketplace-listing*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-marketplace.listings') }}" class="waves-effect {{ request()->is('fb-marketplace-listing*') ? 'active' : '' }}">
                                        <i class="bx bx-purchase-tag-alt"></i>
                                        <span key="t-fb-marketplace-listings">Listings</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('fb-marketplace-inbox*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-marketplace.inbox') }}" class="waves-effect {{ request()->is('fb-marketplace-inbox*') ? 'active' : '' }}">
                                        <i class="bx bx-chat"></i>
                                        <span key="t-fb-marketplace-inbox">Inbox</span>
                                        <span class="badge rounded-pill bg-danger float-end ms-auto{{ $fbMarketWaiting ? '' : ' d-none' }}" data-fbm-waiting-count title="Marketplace chats waiting for your answer">{{ $fbMarketWaiting > 99 ? '99+' : $fbMarketWaiting }}</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('fb-marketplace-flow*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-marketplace.flows') }}" class="waves-effect {{ request()->is('fb-marketplace-flow*') ? 'active' : '' }}">
                                        <i class="bx bx-git-branch"></i>
                                        <span key="t-fb-marketplace-flows">Reply flows</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('fb-marketplace-settings*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-marketplace.settings') }}" class="waves-effect {{ request()->is('fb-marketplace-settings*') ? 'active' : '' }}">
                                        <i class="bx bx-cog"></i>
                                        <span key="t-fb-marketplace-settings">Settings</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                        @endif
                        @if (Route::has('fb-comments.index'))
                        {{-- Comments manager (2026-12-29): the comments on his posts, read from Facebook's professional dashboard, each with the AI's
                             Taglish reply for his OK; Invite people (the dashboard's invites and friend requests, at the AI's pace) --}}
                        <li class="{{ $fbCommentsOpen ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ $fbCommentsOpen ? 'mm-active' : '' }}">
                                <i class="bx bx-message-square-dots"></i>
                                <span key="t-fb-comments-manager">Comments manager</span>
                                @if ($fbcToApprove)<span class="badge rounded-pill bg-warning text-dark float-end ms-auto me-2" title="Replies waiting for your OK">{{ $fbcToApprove > 99 ? '99+' : $fbcToApprove }}</span>@endif
                            </a>
                            <ul class="sub-menu {{ $fbCommentsOpen ? 'mm-show' : '' }}" aria-expanded="{{ $fbCommentsOpen ? 'true' : 'false' }}">
                                <li class="{{ request()->is('fb-comments') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-comments.index') }}" class="waves-effect {{ request()->is('fb-comments') ? 'active' : '' }}">
                                        <i class="bx bx-comment-check"></i>
                                        <span key="t-fb-comments">Comments</span>
                                        @if ($fbcToApprove)<span class="badge rounded-pill bg-warning text-dark float-end ms-auto" title="Replies waiting for your OK">{{ $fbcToApprove > 99 ? '99+' : $fbcToApprove }}</span>@endif
                                    </a>
                                </li>
                                <li class="{{ request()->is('fb-invites*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-comments.invites') }}" class="waves-effect {{ request()->is('fb-invites*') ? 'active' : '' }}">
                                        <i class="bx bx-user-plus"></i>
                                        <span key="t-fb-invites">Invite people</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('fb-comments-settings*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('fb-comments.settings') }}" class="waves-effect {{ request()->is('fb-comments-settings*') ? 'active' : '' }}">
                                        <i class="bx bx-cog"></i>
                                        <span key="t-fb-comments-settings">Settings</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                        @endif
                    </ul>
                </li>
                @endif

                @if ($ma::can('linkedin'))
                <!-- LinkedIn Navigation: the admin's own LinkedIn marketing (outreach, posts, comment replies, reports) -->
                @php
                    $linkedinBadges = \App\Services\Linkedin\LinkedinBadges::counts();
                @endphp
                <li class="{{ request()->is('linkedin*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('linkedin*') ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/linkedin.svg') }}" alt=""></i>
                        <span key="t-linkedin">LinkedIn</span>
                        @if ($linkedinBadges['review'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto me-2">{{ $linkedinBadges['review'] }}</span>@endif
                    </a>
                    <ul class="sub-menu {{ request()->is('linkedin*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('linkedin*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('linkedin', 'linkedin-data') ? 'mm-active' : '' }}">
                            <a href="{{ route('linkedin.index') }}" class="waves-effect {{ request()->is('linkedin', 'linkedin-data') ? 'active' : '' }}">
                                <i class="bx bx-line-chart"></i>
                                <span key="t-linkedin-dashboard">Dashboard</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('linkedin-flow*') ? 'mm-active' : '' }}">
                            <a href="{{ route('linkedin-flows.index') }}" class="waves-effect {{ request()->is('linkedin-flow*') ? 'active' : '' }}">
                                <i class="bx bx-git-branch"></i>
                                <span key="t-linkedin-flows">Flows</span>
                                @if (($linkedinBadges['flows'] ?? 0) > 0)<span class="badge rounded-pill bg-danger float-end ms-auto">{{ $linkedinBadges['flows'] }}</span>@endif
                            </a>
                        </li>
                        <li class="{{ request()->is('linkedin-prospects*') ? 'mm-active' : '' }}">
                            <a href="{{ route('linkedin-prospects.index') }}" class="waves-effect {{ request()->is('linkedin-prospects*') ? 'active' : '' }}">
                                <i class="bx bx-group"></i>
                                <span key="t-linkedin-prospects">Prospects</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('linkedin-messages*') ? 'mm-active' : '' }}">
                            <a href="{{ route('linkedin-messages.index') }}" class="waves-effect {{ request()->is('linkedin-messages*') ? 'active' : '' }}">
                                <i class="bx bx-message-square-detail"></i>
                                <span key="t-linkedin-messages">Messages</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('linkedin-comments*') ? 'mm-active' : '' }}">
                            <a href="{{ route('linkedin-comments.index') }}" class="waves-effect {{ request()->is('linkedin-comments*') ? 'active' : '' }}">
                                <i class="bx bx-comment-dots"></i>
                                <span key="t-linkedin-comments">Comments</span>
                                @if ($linkedinBadges['replies'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto">{{ $linkedinBadges['replies'] }}</span>@endif
                            </a>
                        </li>
                        <li class="{{ request()->is('linkedin-settings*') ? 'mm-active' : '' }}">
                            <a href="{{ route('linkedin-settings.index') }}" class="waves-effect {{ request()->is('linkedin-settings*') ? 'active' : '' }}">
                                <i class="bx bx-cog"></i>
                                <span key="t-linkedin-settings">Settings</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif

                @if ($ma::can('outreach'))
                <!-- Lead Finder Navigation (its Inbox and mailboxes are the Mailbox entry, in Sales, since 2026-12-23) -->
                <li class="{{ request()->is('outreach*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('outreach*') ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/lead-finder.svg') }}" alt=""></i>
                        <span key="t-lead-finder">Lead Finder</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('outreach*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('outreach*') ? 'true' : 'false' }}">
                        <li class="{{ request()->routeIs('outreach.dashboard') ? 'mm-active' : '' }}">
                            <a href="{{ route('outreach.dashboard') }}" class="waves-effect {{ request()->routeIs('outreach.dashboard') ? 'active' : '' }}">
                                <i class="bx bx-bar-chart-alt-2"></i>
                                <span key="t-outreach-dashboard">Dashboard</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('outreach.aiflows*') ? 'mm-active' : '' }}">
                            <a href="{{ route('outreach.aiflows') }}" class="waves-effect {{ request()->routeIs('outreach.aiflows*') ? 'active' : '' }}">
                                <i class="bx bx-git-branch"></i>
                                <span key="t-outreach-aiflows">Flows</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('outreach.scraper') ? 'mm-active' : '' }}">
                            <a href="{{ route('outreach.scraper') }}" class="waves-effect {{ request()->routeIs('outreach.scraper') ? 'active' : '' }}">
                                <i class="bx bx-map-alt"></i>
                                <span key="t-outreach-scraper">Find Leads</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('outreach.leads') ? 'mm-active' : '' }}">
                            <a href="{{ route('outreach.leads') }}" class="waves-effect {{ request()->routeIs('outreach.leads') ? 'active' : '' }}">
                                <i class="bx bx-user-plus"></i>
                                <span key="t-outreach-leads">Leads</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('outreach.batches') ? 'mm-active' : '' }}">
                            <a href="{{ route('outreach.batches') }}" class="waves-effect {{ request()->routeIs('outreach.batches') ? 'active' : '' }}">
                                <i class="bx bx-layer"></i>
                                <span key="t-outreach-batches">Batch Search</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('outreach.templates') ? 'mm-active' : '' }}">
                            <a href="{{ route('outreach.templates') }}" class="waves-effect {{ request()->routeIs('outreach.templates') ? 'active' : '' }}">
                                <i class="bx bx-envelope"></i>
                                <span key="t-outreach-templates">Templates</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('outreach.settings') ? 'mm-active' : '' }}">
                            <a href="{{ route('outreach.settings') }}" class="waves-effect {{ request()->routeIs('outreach.settings') ? 'active' : '' }}">
                                <i class="bx bx-cog"></i>
                                <span key="t-outreach-settings">Settings</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif

                @if ($ma::can('crm') && Route::has('crm.contacts'))
                <!-- CRM (2027-01-02): the people we can email again, by company; Lead Finder's live emails come in by themselves -->
                @php $crmOpen = request()->is('crm', 'crm-*'); @endphp
                <li class="{{ $crmOpen ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ $crmOpen ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/crm.svg') }}" alt=""></i>
                        <span key="t-crm">CRM</span>
                    </a>
                    <ul class="sub-menu {{ $crmOpen ? 'mm-show' : '' }}" aria-expanded="{{ $crmOpen ? 'true' : 'false' }}">
                        <li class="{{ request()->is('crm-contact*') ? 'mm-active' : '' }}">
                            <a href="{{ route('crm.contacts') }}" class="waves-effect {{ request()->is('crm-contact*') ? 'active' : '' }}">
                                <i class="bx bx-group"></i>
                                <span key="t-crm-contacts">Contacts</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('crm-email-*', 'crm-flows') ? 'mm-active' : '' }}">
                            <a href="{{ route('crm.flows') }}" class="waves-effect {{ request()->is('crm-email-*', 'crm-flows') ? 'active' : '' }}">
                                <i class="bx bx-envelope"></i>
                                <span key="t-crm-flows">Email flows</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('crm-field*', 'crm-tag*') ? 'mm-active' : '' }}">
                            <a href="{{ route('crm.fields') }}" class="waves-effect {{ request()->is('crm-field*', 'crm-tag*') ? 'active' : '' }}">
                                <i class="bx bx-purchase-tag-alt"></i>
                                <span key="t-crm-fields">Fields &amp; tags</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('crm-settings') ? 'mm-active' : '' }}">
                            <a href="{{ route('crm.settings') }}" class="waves-effect {{ request()->is('crm-settings') ? 'active' : '' }}">
                                <i class="bx bx-cog"></i>
                                <span key="t-crm-settings">Settings</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif

                @if ($ma::can('seo'))
                <!-- SEO Manager (2026-12-17): each company's websites with Search Console, GA4, tracked keywords and Ubersuggest
                     (its official connection), AI analysis, and an action plan per company: everything to do in batches (what
                     the checks find goes in by itself), with Approve to fix, each thing marked done looked at again on the website -->
                @if (Route::has('seo.dashboard'))
                @php
                    $seoOpen = request()->is('seo-*');
                    $seoTodo = \App\Modules\SeoManager\Support\SeoBadge::count((int) Auth::id());
                    $seoNotSeen = \App\Modules\SeoManager\Services\Plans\Plans::attention((int) Auth::id());
                @endphp
                <li class="{{ $seoOpen ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ $seoOpen ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/seo-manager.svg') }}" alt=""></i>
                        <span key="t-seo-manager">SEO Manager</span>
                        @if ($seoTodo > 0)<span class="badge rounded-pill bg-warning text-dark float-end ms-auto me-2" title="To do in the action plan">{{ $seoTodo > 99 ? '99+' : $seoTodo }}</span>@endif
                    </a>
                    <ul class="sub-menu {{ $seoOpen ? 'mm-show' : '' }}" aria-expanded="{{ $seoOpen ? 'true' : 'false' }}">
                        <li class="{{ request()->is('seo-manager') ? 'mm-active' : '' }}">
                            <a href="{{ route('seo.dashboard') }}" class="waves-effect {{ request()->is('seo-manager') ? 'active' : '' }}">
                                <i class="bx bx-tachometer"></i>
                                <span key="t-seo-dashboard">Dashboard</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('seo-sites*', 'seo-site') ? 'mm-active' : '' }}">
                            <a href="{{ route('seo.sites') }}" class="waves-effect {{ request()->is('seo-sites*', 'seo-site') ? 'active' : '' }}">
                                <i class="bx bx-globe"></i>
                                <span key="t-seo-sites">Sites</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('seo-plans*') ? 'mm-active' : '' }}">
                            <a href="{{ route('seo.plans') }}" class="waves-effect {{ request()->is('seo-plans*') ? 'active' : '' }}">
                                <i class="bx bx-task"></i>
                                <span key="t-seo-plans">Action plan</span>
                                <span class="float-end ms-auto">
                                    @if ($seoNotSeen > 0)<span class="badge rounded-pill bg-danger" title="Marked done, but not seen on the website">{{ $seoNotSeen > 99 ? '99+' : $seoNotSeen }}</span>@endif
                                    @if ($seoTodo > 0)<span class="badge rounded-pill bg-warning text-dark" title="To do">{{ $seoTodo > 99 ? '99+' : $seoTodo }}</span>@endif
                                </span>
                            </a>
                        </li>
                        <li class="{{ request()->is('seo-keywords*') ? 'mm-active' : '' }}">
                            <a href="{{ route('seo.keywords') }}" class="waves-effect {{ request()->is('seo-keywords*') ? 'active' : '' }}">
                                <i class="bx bx-key"></i>
                                <span key="t-seo-keywords">Keywords</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('seo-research*') ? 'mm-active' : '' }}">
                            <a href="{{ route('seo.research') }}" class="waves-effect {{ request()->is('seo-research*') ? 'active' : '' }}">
                                <i class="bx bx-bulb"></i>
                                <span key="t-seo-research">Ubersuggest</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('seo-growth*') ? 'mm-active' : '' }}">
                            <a href="{{ route('seo.growth') }}" class="waves-effect {{ request()->is('seo-growth*') ? 'active' : '' }}">
                                <i class="bx bx-trending-up"></i>
                                <span key="t-seo-growth">Content growth</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('seo-reports*') ? 'mm-active' : '' }}">
                            <a href="{{ route('seo.reports') }}" class="waves-effect {{ request()->is('seo-reports*') ? 'active' : '' }}">
                                <i class="bx bx-bar-chart-alt-2"></i>
                                <span key="t-seo-reports">Reports</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('seo-goals*') ? 'mm-active' : '' }}">
                            <a href="{{ route('seo.goals') }}" class="waves-effect {{ request()->is('seo-goals*') ? 'active' : '' }}">
                                <i class="bx bx-target-lock"></i>
                                <span key="t-seo-goals">Goals</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('seo-behavior*') ? 'mm-active' : '' }}">
                            <a href="{{ route('seo.behavior') }}" class="waves-effect {{ request()->is('seo-behavior*') ? 'active' : '' }}">
                                <i class="bx bx-mouse"></i>
                                <span key="t-seo-behavior">Visitor behavior</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('seo-settings*') ? 'mm-active' : '' }}">
                            <a href="{{ route('seo.settings') }}" class="waves-effect {{ request()->is('seo-settings*') ? 'active' : '' }}">
                                <i class="bx bx-cog"></i>
                                <span key="t-seo-settings">Settings</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif
                @endif

                @if ($ma::canAny(['sales', 'mailbox', 'ecommerce']))
                <li class="menu-title sb-section">Sales</li>
                @endif

                @if ($ma::can('sales'))
                <!-- Sales & Orders (2026-12-29): every business's sales in one list (SalesLedger), its report with charts,
                     exports, and approve / reject for the GCash and bank receipts a person checks. URLs start /sales-. -->
                @if (\Illuminate\Support\Facades\Route::has('sales-orders.index'))
                @php
                    $soWaiting = \App\Services\Sales\SalesLedger::waitingCount();
                    // the red number opens what it counts: every sale that needs a person, of every date
                    // (2026-12-31: the Orders list shows the last 30 days, so older ones were missed)
                    $soNeedsUrl = route('sales-orders.index', ['status' => [\App\Models\SalesOrder::REVIEW], 'range' => 'all']);
                    $soNeedsOn = request()->is('sales-orders') && request()->query('range') === 'all'
                        && in_array(\App\Models\SalesOrder::REVIEW, (array) request()->query('status', []), true);
                    $soFlows = request()->is('sales-flows') || request()->is('sales-email-*');
                    $soOn = request()->is('sales-order*') || request()->is('sales-report*') || $soFlows;
                @endphp
                <li class="{{ $soOn ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ $soOn ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/sales-orders.svg') }}" alt=""></i>
                        <span key="t-sales-orders">Sales &amp; Orders</span>
                        @if ($soWaiting)<span class="badge rounded-pill bg-danger float-end ms-auto me-2" title="Sales waiting for a person to check">{{ $soWaiting > 99 ? '99+' : $soWaiting }}</span>@endif
                    </a>
                    <ul class="sub-menu {{ $soOn ? 'mm-show' : '' }}" aria-expanded="{{ $soOn ? 'true' : 'false' }}">
                        <li class="{{ request()->is('sales-order*') && ! $soNeedsOn ? 'mm-active' : '' }}">
                            <a href="{{ route('sales-orders.index') }}" class="waves-effect {{ request()->is('sales-order*') && ! $soNeedsOn ? 'active' : '' }}">
                                <i class="bx bx-receipt"></i>
                                <span key="t-sales-orders-list">Orders</span>
                            </a>
                        </li>
                        @if ($soWaiting || $soNeedsOn)
                        <li class="{{ $soNeedsOn ? 'mm-active' : '' }}">
                            <a href="{{ $soNeedsUrl }}" class="waves-effect {{ $soNeedsOn ? 'active' : '' }}" data-so-needs>
                                <i class="bx bx-user-check"></i>
                                <span key="t-sales-orders-needs">Needs a person</span>
                                @if ($soWaiting)<span class="badge rounded-pill bg-danger float-end ms-auto" title="Sales waiting for a person to check, of every date">{{ $soWaiting > 99 ? '99+' : $soWaiting }}</span>@endif
                            </a>
                        </li>
                        @endif
                        <li class="{{ request()->is('sales-report*') ? 'mm-active' : '' }}">
                            <a href="{{ route('sales-orders.report') }}" class="waves-effect {{ request()->is('sales-report*') ? 'active' : '' }}">
                                <i class="bx bx-bar-chart-alt-2"></i>
                                <span key="t-sales-orders-report">Report</span>
                            </a>
                        </li>
                        @if (\Illuminate\Support\Facades\Route::has('sales-flows'))
                        <li class="{{ $soFlows ? 'mm-active' : '' }}">
                            <a href="{{ route('sales-flows') }}" class="waves-effect {{ $soFlows ? 'active' : '' }}">
                                <i class="bx bx-envelope"></i>
                                <span key="t-sales-orders-flows">Email flows</span>
                            </a>
                        </li>
                        @endif
                    </ul>
                </li>
                @endif
                @endif

                @if ($ma::can('mailbox'))
                <!-- Mailbox (2026-12-23, out of Lead Finder): the one Inbox every module hands its conversations to
                     (Services/Inbox/MailboxInbox; Lead Finder's flows today), and its Settings: the main mailbox, the
                     company mailboxes, DNS & DMARC, the webhook. URLs start /mailbox. -->
                @if (\Illuminate\Support\Facades\Route::has('mailbox.index'))
                @php
                    // emails waiting for an answer that are not read yet (the top bar's envelope keeps these up to date;
                    // read ones still wait in its list, with no red number: the user, 2026-12-31)
                    $lfWaitingCount = \App\Modules\OutreachEngine\Services\Inbox\Waiting::summary((int) Auth::id())['unread'];
                @endphp
                <li class="{{ request()->is('mailbox*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('mailbox*') ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/mailbox.svg') }}" alt=""></i>
                        <span key="t-mailbox">Mailbox</span>
                        <span class="badge rounded-pill bg-danger float-end ms-auto me-2{{ $lfWaitingCount ? '' : ' d-none' }}" data-lf-waiting-count title="New emails waiting for your answer">{{ $lfWaitingCount > 99 ? '99+' : $lfWaitingCount }}</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('mailbox*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('mailbox*') ? 'true' : 'false' }}">
                        <li class="{{ request()->routeIs('mailbox.index') ? 'mm-active' : '' }}">
                            <a href="{{ route('mailbox.index') }}" class="waves-effect {{ request()->routeIs('mailbox.index') ? 'active' : '' }}">
                                <i class="bx bx-envelope-open"></i>
                                <span key="t-mailbox-inbox">Inbox</span>
                                <span class="badge rounded-pill bg-danger float-end ms-auto{{ $lfWaitingCount ? '' : ' d-none' }}" data-lf-waiting-count title="New emails waiting for your answer">{{ $lfWaitingCount > 99 ? '99+' : $lfWaitingCount }}</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('mailbox.settings') ? 'mm-active' : '' }}">
                            <a href="{{ route('mailbox.settings') }}" class="waves-effect {{ request()->routeIs('mailbox.settings') ? 'active' : '' }}">
                                <i class="bx bx-cog"></i>
                                <span key="t-mailbox-settings">Settings</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif
                @endif

                @if ($ma::can('ecommerce'))
                <!-- E-commerce Navigation -->
                <li class="{{ request()->is('ecom-*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('ecom-*') ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/ecommerce.svg') }}" alt=""></i>
                        <span key="t-ecommerce">E-commerce</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('ecom-*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('ecom-*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('ecom-stores*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-stores') }}" class="waves-effect {{ request()->is('ecom-stores*') ? 'active' : '' }}">
                                <i class="bx bx-store"></i>
                                <span key="t-stores">Stores</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-clients') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-clients') }}" class="waves-effect {{ request()->is('ecom-clients') ? 'active' : '' }}">
                                <i class="bx bx-user-circle"></i>
                                <span key="t-clients">All Clients</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-client-subscriptions*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-client-subscriptions') }}" class="waves-effect {{ request()->is('ecom-client-subscriptions*') ? 'active' : '' }}">
                                <i class="bx bx-id-card"></i>
                                <span key="t-client-subscriptions">Client Subscriptions</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-client-shippings*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-client-shippings') }}" class="waves-effect {{ request()->is('ecom-client-shippings*') ? 'active' : '' }}">
                                <i class="bx bx-map-pin"></i>
                                <span key="t-client-shippings">Client Shippings</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-refunds*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-refunds') }}" class="waves-effect {{ request()->is('ecom-refunds*') ? 'active' : '' }}">
                                <i class="bx bx-undo"></i>
                                <span key="t-refunds">Refunds</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-products*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-products') }}" class="waves-effect {{ request()->is('ecom-products*') ? 'active' : '' }}">
                                <i class="bx bx-package"></i>
                                <span key="t-products">Products</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-packages*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-packages') }}" class="waves-effect {{ request()->is('ecom-packages*') ? 'active' : '' }}">
                                <i class="bx bx-box"></i>
                                <span key="t-packages">Packages</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-orders*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-orders') }}" class="waves-effect {{ request()->is('ecom-orders*') ? 'active' : '' }}">
                                <i class="bx bx-cart"></i>
                                <span key="t-orders">Orders</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-shipping*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-shipping') }}" class="waves-effect {{ request()->is('ecom-shipping*') ? 'active' : '' }}">
                                <i class="bx bx-car"></i>
                                <span key="t-shipping">Shipping</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-discounts*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-discounts') }}" class="waves-effect {{ request()->is('ecom-discounts*') ? 'active' : '' }}">
                                <i class="bx bx-tag"></i>
                                <span key="t-discounts">Discounts</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-affiliates*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-affiliates') }}" class="waves-effect {{ request()->is('ecom-affiliates*') ? 'active' : '' }}">
                                <i class="bx bx-group"></i>
                                <span key="t-affiliates">Affiliates</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-triggers*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-triggers') }}" class="waves-effect {{ request()->is('ecom-triggers*') ? 'active' : '' }}">
                                <i class="bx bx-key"></i>
                                <span key="t-triggers">Trigger Flows</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-trigger-tasks*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-trigger-tasks') }}" class="waves-effect {{ request()->is('ecom-trigger-tasks*') ? 'active' : '' }}">
                                <i class="bx bx-task"></i>
                                <span key="t-trigger-tasks">Trigger Tasks</span>
                            </a>
                        </li>
                        {{-- Sales report and Heatmap: under E-commerce since 2026-12-17 (they had their own Reports group) --}}
                        <li class="{{ request()->is('ecom-reports-sales*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-reports.sales') }}" class="waves-effect {{ request()->is('ecom-reports-sales*') ? 'active' : '' }}">
                                <i class="bx bx-receipt"></i>
                                <span key="t-sales-report">Sales report</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('ecom-reports-heatmap*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-reports.heatmap') }}" class="waves-effect {{ request()->is('ecom-reports-heatmap*') ? 'active' : '' }}">
                                <i class="bx bx-map-alt"></i>
                                <span key="t-heatmap">Heatmap</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif

                @if (! $ma::isSub() || $ma::canAny(['rss', 'settings']))
                <li class="menu-title sb-section">Tools</li>
                @endif

                @if ($ma::can('rss'))
                <!-- RSS Feeds Navigation -->
                @php
                    // A source's preview belongs under Sources; everything else on these pages under Feeds.
                    $rssSourcesPage = request()->routeIs('rss-feeds.sources') || (request()->routeIs('rss-feeds.preview') && request()->filled('source'));
                    $rssFeedsPage = request()->is('rss-feeds*') && ! $rssSourcesPage;
                @endphp
                <li class="{{ request()->is('rss-feeds*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('rss-feeds*') ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/rss-feeds.svg') }}" alt=""></i>
                        <span key="t-rss-feeds">RSS Feeds</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('rss-feeds*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('rss-feeds*') ? 'true' : 'false' }}">
                        <li class="{{ $rssFeedsPage ? 'mm-active' : '' }}">
                            <a href="{{ route('rss-feeds') }}" class="waves-effect {{ $rssFeedsPage ? 'active' : '' }}">
                                <i class="bx bx-collection"></i>
                                <span key="t-rss-feeds-feeds">Feeds</span>
                            </a>
                        </li>
                        <li class="{{ $rssSourcesPage ? 'mm-active' : '' }}">
                            <a href="{{ route('rss-feeds.sources') }}" class="waves-effect {{ $rssSourcesPage ? 'active' : '' }}">
                                <i class="bx bx-news"></i>
                                <span key="t-rss-feeds-sources">Sources</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif

                @if ($ma::can('settings'))
                <!-- Settings (2026-12-29): what every business shares. Payments: the GCash and bank accounts, the AI receipt
                     check and PayPal for every web sale (out of LemonJuice > Settings). URLs start /settings-. -->
                @if (\Illuminate\Support\Facades\Route::has('settings-payments.index'))
                <li class="{{ request()->is('settings-*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('settings-*') ? 'mm-active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/settings.svg') }}" alt=""></i>
                        <span key="t-settings">Settings</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('settings-*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('settings-*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('settings-payments*') ? 'mm-active' : '' }}">
                            <a href="{{ route('settings-payments.index') }}" class="waves-effect {{ request()->is('settings-payments*') ? 'active' : '' }}">
                                <i class="bx bx-wallet"></i>
                                <span key="t-settings-payments">Payments</span>
                            </a>
                        </li>
                    </ul>
                </li>
                @endif
                @endif

                @if (! $ma::isSub())
                <!-- Admin Users Navigation -->
                <li class="{{ request()->is('users*') ? 'mm-active' : '' }}">
                    <a href="{{ route('users.index') }}" class="waves-effect {{ request()->is('users*') ? 'active' : '' }}">
                        <i class="sb-brand-icon"><img src="{{ URL::asset('images/ventures/admin-users.svg') }}" alt=""></i>
                        <span key="t-users">Admin Users</span>
                    </a>
                </li>
                @endif

            </ul>
        </div>
        <!-- Sidebar -->
    </div>
</div>
<!-- Left Sidebar End -->
