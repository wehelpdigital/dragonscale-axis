<!-- ========== Left Sidebar Start ========== -->
<div class="vertical-menu">

    <div data-simplebar class="h-100">

        <!--- Sidemenu -->
        <div id="sidebar-menu">
            <!-- Left Menu Start -->
            <ul class="metismenu list-unstyled" id="side-menu">
                <li class="menu-title" key="t-menu">@lang('translation.Menu')</li>

                <!-- Crypto Checker Navigation -->
                <li class="{{ request()->is('crypto-*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('crypto-*') ? 'mm-active' : '' }}">
                        <i class="bx bx-bitcoin"></i>
                        <span key="t-crypto-checker">Crypto Checker</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('crypto-*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('crypto-*') ? 'true' : 'false' }}">
                        <li class="{{ request()->routeIs('crypto-set') ? 'mm-active' : '' }}">
                            <a href="{{ route('crypto-set') }}" class="waves-effect {{ request()->routeIs('crypto-set') ? 'active' : '' }}">
                                <i class="bx bx-cog"></i>
                                <span key="t-crypto-set">Set</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('crypto-notification-history') ? 'mm-active' : '' }}">
                            <a href="{{ route('crypto-notification-history') }}" class="waves-effect {{ request()->routeIs('crypto-notification-history') ? 'active' : '' }}">
                                <i class="bx bx-bell"></i>
                                <span key="t-crypto-notification-history">Notification History</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('crypto-history') ? 'mm-active' : '' }}">
                            <a href="{{ route('crypto-history') }}" class="waves-effect {{ request()->routeIs('crypto-history') ? 'active' : '' }}">
                                <i class="bx bx-history"></i>
                                <span key="t-crypto-history">Coin Price History</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('crypto-pricing-history') ? 'mm-active' : '' }}">
                            <a href="{{ route('crypto-pricing-history') }}" class="waves-effect {{ request()->routeIs('crypto-pricing-history') ? 'active' : '' }}">
                                <i class="bx bx-trending-up"></i>
                                <span key="t-crypto-pricing-history">Ladder History</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('crypto-difference-history*') ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('crypto-difference-history*') ? 'mm-active' : '' }}">
                                <i class="bx bx-line-chart"></i>
                                <span key="t-crypto-difference-history">Difference History</span>
                            </a>
                            <ul class="sub-menu {{ request()->is('crypto-difference-history*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('crypto-difference-history*') ? 'true' : 'false' }}">
                                <li class="{{ request()->routeIs('crypto-difference-history-to-buy') ? 'mm-active' : '' }}">
                                    <a href="{{ route('crypto-difference-history-to-buy') }}" class="waves-effect {{ request()->routeIs('crypto-difference-history-to-buy') ? 'active' : '' }}">
                                        <i class="bx bx-up-arrow-circle"></i>
                                        <span key="t-crypto-difference-history-to-buy">To Buy</span>
                                    </a>
                                </li>
                                <li class="{{ request()->routeIs('crypto-difference-history-to-sell') ? 'mm-active' : '' }}">
                                    <a href="{{ route('crypto-difference-history-to-sell') }}" class="waves-effect {{ request()->routeIs('crypto-difference-history-to-sell') ? 'active' : '' }}">
                                        <i class="bx bx-down-arrow-circle"></i>
                                        <span key="t-crypto-difference-history-to-sell">To Sell</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                        <li class="{{ request()->routeIs('crypto-difference-analysis') ? 'mm-active' : '' }}">
                            <a href="{{ route('crypto-difference-analysis') }}" class="waves-effect {{ request()->routeIs('crypto-difference-analysis') ? 'active' : '' }}">
                                <i class="bx bx-bar-chart-alt-2"></i>
                                <span key="t-crypto-difference-analysis">Difference Analysis</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('crypto-income-logger') ? 'mm-active' : '' }}">
                            <a href="{{ route('crypto-income-logger') }}" class="waves-effect {{ request()->routeIs('crypto-income-logger') ? 'active' : '' }}">
                                <i class="bx bx-dollar-circle"></i>
                                <span key="t-crypto-income-logger">Income Logger</span>
                            </a>
                        </li>

                        <li class="{{ request()->routeIs('crypto-tutorials') ? 'mm-active' : '' }}">
                            <a href="{{ route('crypto-tutorials') }}" class="waves-effect {{ request()->routeIs('crypto-tutorials') ? 'active' : '' }}">
                                <i class="bx bx-book-reader"></i>
                                <span key="t-crypto-tutorials">Tutorials</span>
                            </a>
                        </li>
                    </ul>
                </li>

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- Ani-Senso Navigation -->
                <li class="{{ request()->is('anisenso*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('anisenso*') ? 'mm-active' : '' }}">
                        <i class="bx bx-play-circle"></i>
                        <span key="t-ani-senso">Ani-Senso</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('anisenso*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('anisenso*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('anisenso-courses*') || request()->is('anisenso-chapters*') || request()->is('anisenso-topics*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-courses') }}" class="waves-effect {{ request()->is('anisenso-courses*') || request()->is('anisenso-chapters*') || request()->is('anisenso-topics*') ? 'active' : '' }}">
                                <i class="bx bx-book-open"></i>
                                <span key="t-ani-senso-course">Course</span>
                            </a>
                        </li>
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
                                <span key="t-anisenso-ai-settings">AniSystem AI</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-learned*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-learned.index') }}" class="waves-effect {{ request()->is('anisenso-learned*') ? 'active' : '' }}">
                                <i class="bx bx-book-bookmark"></i>
                                <span key="t-anisenso-learned">Learned by Anee</span>
                            </a>
                        </li>
                        {{-- The guide behind "Check this for a complete guide" in
                             Anee's chats: a How-to Guide page, opened straight
                             in the block builder. --}}
                        <li class="{{ request()->is('anisenso-help-guides*') && request('module') === 'anee-chat' ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-help-guides.index', ['module' => 'anee-chat', 'device' => 'mobile']) }}" class="waves-effect {{ request()->is('anisenso-help-guides*') && request('module') === 'anee-chat' ? 'active' : '' }}">
                                <i class="bx bx-book-reader"></i>
                                <span key="t-anisenso-chat-guide">Anee chat guide</span>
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
                        <li class="{{ request()->is('anisenso-community*') ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('anisenso-community*') ? 'mm-active' : '' }}">
                                <i class="bx bx-conversation"></i>
                                <span key="t-anisenso-community">Community</span>
                            </a>
                            <ul class="sub-menu {{ request()->is('anisenso-community*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('anisenso-community*') ? 'true' : 'false' }}">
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
                                <li class="{{ request()->is('anisenso-community-ai-answers*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-community.ai-answers') }}" class="waves-effect {{ request()->is('anisenso-community-ai-answers*') ? 'active' : '' }}">
                                        <i class="bx bx-bot"></i>
                                        <span key="t-anisenso-community-ai-answers">AI Answers</span>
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
                                <li class="{{ request()->is('anisenso-tutorials*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-tutorials.index') }}" class="waves-effect {{ request()->is('anisenso-tutorials*') ? 'active' : '' }}">
                                        <i class="bx bx-video"></i>
                                        <span key="t-anisenso-tutorials">Tutorials</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-email-builder*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-email-builder.index') }}" class="waves-effect {{ request()->is('anisenso-email-builder*') ? 'active' : '' }}">
                                        <i class="bx bx-envelope"></i>
                                        <span key="t-anisenso-email-builder">Email Layouts</span>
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
                        <li class="{{ request()->is('anisenso-media-*') ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('anisenso-media-*') ? 'mm-active' : '' }}">
                                <i class="bx bx-images"></i>
                                <span key="t-anisenso-media">Member Media</span>
                            </a>
                            <ul class="sub-menu {{ request()->is('anisenso-media-*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('anisenso-media-*') ? 'true' : 'false' }}">
                                <li class="{{ request()->is('anisenso-media-gallery*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-media-gallery') }}" class="waves-effect {{ request()->is('anisenso-media-gallery*') ? 'active' : '' }}">
                                        <i class="bx bx-photo-album"></i>
                                        <span key="t-anisenso-media-gallery">Gallery</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-media-drawings*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-media-drawings') }}" class="waves-effect {{ request()->is('anisenso-media-drawings*') ? 'active' : '' }}">
                                        <i class="bx bx-pencil"></i>
                                        <span key="t-anisenso-media-drawings">Drawings</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-media-notes*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-media-notes') }}" class="waves-effect {{ request()->is('anisenso-media-notes*') ? 'active' : '' }}">
                                        <i class="bx bx-note"></i>
                                        <span key="t-anisenso-media-notes">Notes</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-media-reels*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-media-reels') }}" class="waves-effect {{ request()->is('anisenso-media-reels*') ? 'active' : '' }}">
                                        <i class="bx bx-movie-play"></i>
                                        <span key="t-anisenso-media-reels">Reels &amp; Stories</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-media-maps*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-media-maps') }}" class="waves-effect {{ request()->is('anisenso-media-maps*') ? 'active' : '' }}">
                                        <i class="bx bx-map-alt"></i>
                                        <span key="t-anisenso-media-maps">Maps</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-media-rooms*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-media-rooms') }}" class="waves-effect {{ request()->is('anisenso-media-rooms*') ? 'active' : '' }}">
                                        <i class="bx bx-group"></i>
                                        <span key="t-anisenso-media-rooms">Collab Rooms</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                        <li class="{{ request()->is('anisenso-support*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-support.index') }}" class="waves-effect {{ request()->is('anisenso-support*') ? 'active' : '' }}">
                                <i class="bx bx-help-circle"></i>
                                <span key="t-anisenso-support">Support</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('anisenso-reviews*') ? 'mm-active' : '' }}">
                            <a href="{{ route('anisenso-reviews.index') }}" class="waves-effect {{ request()->is('anisenso-reviews*') ? 'active' : '' }}">
                                <i class="bx bx-star"></i>
                                <span key="t-anisenso-reviews">App Reviews</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('knowledgebase*') ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('knowledgebase*') ? 'mm-active' : '' }}">
                                <i class="bx bx-book-content"></i>
                                <span key="t-knowledgebase">Knowledgebase</span>
                            </a>
                            <ul class="sub-menu {{ request()->is('knowledgebase*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('knowledgebase*') ? 'true' : 'false' }}">
                                <li class="{{ request()->is('knowledgebase-crop-breeds*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('knowledgebase.crop-breeds') }}" class="waves-effect {{ request()->is('knowledgebase-crop-breeds*') ? 'active' : '' }}">
                                        <i class="bx bx-leaf"></i>
                                        <span key="t-kb-crop-breeds">Crop Breeds</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                        <li class="{{ request()->is('anisenso-website*') || request()->is('anisenso-blogs*') ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('anisenso-website*') || request()->is('anisenso-blogs*') ? 'mm-active' : '' }}">
                                <i class="bx bx-globe"></i>
                                <span key="t-anisenso-website">Website</span>
                            </a>
                            <ul class="sub-menu {{ request()->is('anisenso-website*') || request()->is('anisenso-blogs*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('anisenso-website*') || request()->is('anisenso-blogs*') ? 'true' : 'false' }}">
                                <li class="{{ request()->is('anisenso-website-pages*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-website-pages') }}" class="waves-effect {{ request()->is('anisenso-website-pages*') ? 'active' : '' }}">
                                        <span key="t-anisenso-website-pages">Pages</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-blogs*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-blogs') }}" class="waves-effect {{ request()->is('anisenso-blogs*') ? 'active' : '' }}">
                                        <span key="t-anisenso-blogs">Blog</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-website-testimonials*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-website-testimonials') }}" class="waves-effect {{ request()->is('anisenso-website-testimonials*') ? 'active' : '' }}">
                                        <span key="t-anisenso-testimonials">Testimonials</span>
                                    </a>
                                </li>
                                <li class="{{ request()->is('anisenso-website-chat-support*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('anisenso-website-chat-support') }}" class="waves-effect {{ request()->is('anisenso-website-chat-support*') ? 'active' : '' }}">
                                        <span key="t-anisenso-chat-support">Chat Support</span>
                                    </a>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </li>

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- TouristGuidePh (Resort Guru) Navigation -->
                <li class="{{ request()->is('resort-guru*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('resort-guru*') ? 'mm-active' : '' }}">
                        <i class="bx bx-buildings"></i>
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
                        <li class="{{ request()->is('resort-guru-owners*') ? 'mm-active' : '' }}">
                            <a href="{{ route('resort-guru-owners.index') }}" class="waves-effect {{ request()->is('resort-guru-owners*') ? 'active' : '' }}">
                                <i class="bx bx-user"></i>
                                <span key="t-rg-clients">Clients</span>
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

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- Games Navigation: one sub-menu per game (Salpakan Tactics! first) -->
                @php
                    // A player's own page belongs under Players.
                    $gsPlayersPage = request()->is('games-salpakan-players*');
                @endphp
                <li class="{{ request()->is('games-*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('games-*') ? 'mm-active' : '' }}">
                        <i class="bx bx-joystick"></i>
                        <span key="t-games">Games</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('games-*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('games-*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('games-salpakan*') ? 'mm-active' : '' }}">
                            <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('games-salpakan*') ? 'mm-active' : '' }}">
                                <i class="bx bx-crown"></i>
                                <span key="t-games-salpakan">Salpakan Tactics!</span>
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
                                <li class="{{ request()->is('games-salpakan-settings*') ? 'mm-active' : '' }}">
                                    <a href="{{ route('games-salpakan-settings.index') }}" class="waves-effect {{ request()->is('games-salpakan-settings*') ? 'active' : '' }}">
                                        <i class="bx bx-cog"></i>
                                        <span key="t-games-salpakan-settings">Settings</span>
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

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- Streamr Navigation: the livestream-selling SaaS (sales, clients, payment reviews, support, link) -->
                @php
                    $streamrBadges = \App\Services\Streamr\StreamrBadges::counts();
                @endphp
                <li class="{{ request()->is('streamr*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('streamr*') ? 'mm-active' : '' }}">
                        <i class="bx bx-video-recording"></i>
                        <span key="t-streamr">Streamr</span>
                        @if ($streamrBadges['total'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto me-2">{{ $streamrBadges['total'] }}</span>@endif
                    </a>
                    <ul class="sub-menu {{ request()->is('streamr*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('streamr*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('streamr-sales*') ? 'mm-active' : '' }}">
                            <a href="{{ route('streamr-sales.index') }}" class="waves-effect {{ request()->is('streamr-sales*') ? 'active' : '' }}">
                                <i class="bx bx-line-chart"></i>
                                <span key="t-streamr-sales">Sales dashboard</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('streamr-clients*') ? 'mm-active' : '' }}">
                            <a href="{{ route('streamr-clients.index') }}" class="waves-effect {{ request()->is('streamr-clients*') ? 'active' : '' }}">
                                <i class="bx bx-group"></i>
                                <span key="t-streamr-clients">Clients</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('streamr-payments*', 'streamr-proofs*') ? 'mm-active' : '' }}">
                            <a href="{{ route('streamr-payments.index') }}" class="waves-effect {{ request()->is('streamr-payments*', 'streamr-proofs*') ? 'active' : '' }}">
                                <i class="bx bx-receipt"></i>
                                <span key="t-streamr-payments">Payment reviews</span>
                                @if ($streamrBadges['reviews'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto">{{ $streamrBadges['reviews'] }}</span>@endif
                            </a>
                        </li>
                        <li class="{{ request()->is('streamr-support*') ? 'mm-active' : '' }}">
                            <a href="{{ route('streamr-support.index') }}" class="waves-effect {{ request()->is('streamr-support*') ? 'active' : '' }}">
                                <i class="bx bx-help-circle"></i>
                                <span key="t-streamr-support">Support</span>
                                @if ($streamrBadges['support'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto">{{ $streamrBadges['support'] }}</span>@endif
                            </a>
                        </li>
                        <li class="{{ request()->is('streamr-health*') ? 'mm-active' : '' }}">
                            <a href="{{ route('streamr-health.index') }}" class="waves-effect {{ request()->is('streamr-health*') ? 'active' : '' }}">
                                <i class="bx bx-pulse"></i>
                                <span key="t-streamr-health">Link status</span>
                            </a>
                        </li>
                    </ul>
                </li>

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- Meetly Navigation: the video-meeting SaaS (dashboard, clients, payments, support, settings). URLs start /saas-meetly (never /meetly: Meet's entry matches meet*) -->
                @php
                    $meetlyBadges = \App\Services\Meetly\MeetlyBadges::counts();
                @endphp
                <li class="{{ request()->is('saas-meetly*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('saas-meetly*') ? 'mm-active' : '' }}">
                        <i class="bx bx-video"></i>
                        <span key="t-meetly">Meetly</span>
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
                                @if ($meetlyBadges['support'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto">{{ $meetlyBadges['support'] }}</span>@endif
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

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- LinkedIn Navigation: the admin's own LinkedIn marketing (outreach, posts, comment replies, reports) -->
                @php
                    $linkedinBadges = \App\Services\Linkedin\LinkedinBadges::counts();
                @endphp
                <li class="{{ request()->is('linkedin*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('linkedin*') ? 'mm-active' : '' }}">
                        <i class="bx bxl-linkedin-square"></i>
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
                        <li class="{{ request()->is('linkedin-campaigns*') ? 'mm-active' : '' }}">
                            <a href="{{ route('linkedin-campaigns.index') }}" class="waves-effect {{ request()->is('linkedin-campaigns*') ? 'active' : '' }}">
                                <i class="bx bx-target-lock"></i>
                                <span key="t-linkedin-campaigns">Campaigns</span>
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
                        <li class="{{ request()->is('linkedin-engage*') ? 'mm-active' : '' }}">
                            <a href="{{ route('linkedin-engage.index') }}" class="waves-effect {{ request()->is('linkedin-engage*') ? 'active' : '' }}">
                                <i class="bx bx-conversation"></i>
                                <span key="t-linkedin-engage">Engage</span>
                                @if ($linkedinBadges['engage'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto">{{ $linkedinBadges['engage'] }}</span>@endif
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

                <!-- Studio Navigation: record / upload / AI, the video editor, and the multi-platform scheduler for every company -->
                @php
                    $studioBadges = \App\Services\Studio\StudioBadges::counts();
                @endphp
                <li class="{{ request()->is('studio*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('studio*') ? 'mm-active' : '' }}">
                        <i class="bx bx-movie-play"></i>
                        <span key="t-studio">Studio</span>
                        @if ($studioBadges['total'] > 0)<span class="badge rounded-pill bg-danger float-end ms-auto me-2">{{ $studioBadges['total'] }}</span>@endif
                    </a>
                    <ul class="sub-menu {{ request()->is('studio*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('studio*') ? 'true' : 'false' }}">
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
                        @if (Route::has('studio-logs.index'))
                        <li class="{{ request()->is('studio-logs*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-logs.index') }}" class="waves-effect {{ request()->is('studio-logs*') ? 'active' : '' }}">
                                <i class="bx bx-history"></i>
                                <span key="t-studio-logs">Logs</span>
                            </a>
                        </li>
                        @endif
                        @if (Route::has('studio-groups.index'))
                        <li class="{{ request()->is('studio-groups*') ? 'mm-active' : '' }}">
                            <a href="{{ route('studio-groups.index') }}" class="waves-effect {{ request()->is('studio-groups*') ? 'active' : '' }}">
                                <i class="bx bx-group"></i>
                                <span key="t-studio-groups">FB Groups</span>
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

                <!-- Meet Navigation: video meetings by link, recorded as episodes, AI clips for reels -->
                <li class="{{ request()->is('meet*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('meet*') ? 'mm-active' : '' }}">
                        <i class="bx bx-video-recording"></i>
                        <span key="t-meet">Meet</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('meet*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('meet*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('meet', 'meet-rooms*') ? 'mm-active' : '' }}">
                            <a href="{{ route('meet.index') }}" class="waves-effect {{ request()->is('meet', 'meet-rooms*') ? 'active' : '' }}">
                                <i class="bx bx-video"></i>
                                <span key="t-meet-rooms">Meetings</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('meet-recording*') ? 'mm-active' : '' }}">
                            <a href="{{ route('meet-recordings.index') }}" class="waves-effect {{ request()->is('meet-recording*') ? 'active' : '' }}">
                                <i class="bx bx-movie-play"></i>
                                <span key="t-meet-recordings">Recordings & clips</span>
                            </a>
                        </li>
                    </ul>
                </li>

                <!-- Lead Finder Navigation -->
                <li class="{{ request()->is('outreach*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('outreach*') ? 'mm-active' : '' }}">
                        <i class="bx bx-target-lock"></i>
                        <span key="t-lead-finder">Lead Finder</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('outreach*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('outreach*') ? 'true' : 'false' }}">
                        <li class="{{ request()->routeIs('outreach.dashboard') ? 'mm-active' : '' }}">
                            <a href="{{ route('outreach.dashboard') }}" class="waves-effect {{ request()->routeIs('outreach.dashboard') ? 'active' : '' }}">
                                <i class="bx bx-bar-chart-alt-2"></i>
                                <span key="t-outreach-dashboard">Dashboard</span>
                            </a>
                        </li>
                        <li class="{{ request()->routeIs('outreach.flow') ? 'mm-active' : '' }}">
                            <a href="{{ route('outreach.flow') }}" class="waves-effect {{ request()->routeIs('outreach.flow') ? 'active' : '' }}">
                                <i class="bx bx-git-merge"></i>
                                <span key="t-outreach-flow">Email Flow</span>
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
                        <li class="{{ request()->routeIs('outreach.inbox') ? 'mm-active' : '' }}">
                            <a href="{{ route('outreach.inbox') }}" class="waves-effect {{ request()->routeIs('outreach.inbox') ? 'active' : '' }}">
                                <i class="bx bx-envelope-open"></i>
                                <span key="t-outreach-inbox">Inbox</span>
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

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- E-commerce Navigation -->
                <li class="{{ request()->is('ecom-*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('ecom-*') ? 'mm-active' : '' }}">
                        <i class="bx bx-shopping-bag"></i>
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
                    </ul>
                </li>

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- CRM Navigation -->
                <li class="{{ request()->is('crm-*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('crm-*') ? 'mm-active' : '' }}">
                        <i class="bx bx-briefcase"></i>
                        <span key="t-crm">CRM</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('crm-*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('crm-*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('crm-leads*') ? 'mm-active' : '' }}">
                            <a href="{{ route('crm-leads') }}" class="waves-effect {{ request()->is('crm-leads*') ? 'active' : '' }}">
                                <i class="bx bx-user-plus"></i>
                                <span key="t-crm-leads">Leads</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('crm-business-contacts*') ? 'mm-active' : '' }}">
                            <a href="{{ route('crm-business-contacts') }}" class="waves-effect {{ request()->is('crm-business-contacts*') ? 'active' : '' }}">
                                <i class="bx bx-id-card"></i>
                                <span key="t-crm-business-contacts">Business Contacts</span>
                            </a>
                        </li>
                        <li class="{{ request()->is('crm-forms*') ? 'mm-active' : '' }}">
                            <a href="{{ route('crm-forms') }}" class="waves-effect {{ request()->is('crm-forms*') ? 'active' : '' }}">
                                <i class="bx bx-list-ul"></i>
                                <span key="t-crm-forms">Forms</span>
                            </a>
                        </li>
                    </ul>
                </li>

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- Reports Navigation -->
                <li class="{{ request()->is('ecom-reports*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('ecom-reports*') ? 'mm-active' : '' }}">
                        <i class="bx bx-line-chart"></i>
                        <span key="t-reports">Reports</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('ecom-reports*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('ecom-reports*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('ecom-reports-sales*') ? 'mm-active' : '' }}">
                            <a href="{{ route('ecom-reports.sales') }}" class="waves-effect {{ request()->is('ecom-reports-sales*') ? 'active' : '' }}">
                                <i class="bx bx-receipt"></i>
                                <span key="t-sales-report">Sales Report</span>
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

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- RSS Feeds Navigation -->
                @php
                    // A source's preview belongs under Sources; everything else on these pages under Feeds.
                    $rssSourcesPage = request()->routeIs('rss-feeds.sources') || (request()->routeIs('rss-feeds.preview') && request()->filled('source'));
                    $rssFeedsPage = request()->is('rss-feeds*') && ! $rssSourcesPage;
                @endphp
                <li class="{{ request()->is('rss-feeds*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('rss-feeds*') ? 'mm-active' : '' }}">
                        <i class="bx bx-rss"></i>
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

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- APIs Navigation -->
                <li class="{{ request()->is('api-docs*') ? 'mm-active' : '' }}">
                    <a href="javascript: void(0);" class="has-arrow waves-effect {{ request()->is('api-docs*') ? 'mm-active' : '' }}">
                        <i class="bx bx-code-alt"></i>
                        <span key="t-apis">APIs</span>
                    </a>
                    <ul class="sub-menu {{ request()->is('api-docs*') ? 'mm-show' : '' }}" aria-expanded="{{ request()->is('api-docs*') ? 'true' : 'false' }}">
                        <li class="{{ request()->is('api-docs-leads*') ? 'mm-active' : '' }}">
                            <a href="{{ route('api-docs.leads') }}" class="waves-effect {{ request()->is('api-docs-leads*') ? 'active' : '' }}">
                                <i class="bx bx-user-plus"></i>
                                <span key="t-api-leads">Leads</span>
                            </a>
                        </li>
                    </ul>
                </li>

                <!-- Divider -->
                <li class="menu-title">─</li>

                <!-- Admin Users Navigation -->
                <li class="{{ request()->is('users*') ? 'mm-active' : '' }}">
                    <a href="{{ route('users.index') }}" class="waves-effect {{ request()->is('users*') ? 'active' : '' }}">
                        <i class="bx bx-user"></i>
                        <span key="t-users">Admin Users</span>
                    </a>
                </li>

            </ul>
        </div>
        <!-- Sidebar -->
    </div>
</div>
<!-- Left Sidebar End -->
