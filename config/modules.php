<?php

/*
 * The parts of DS AXIS an account can be given (2027-01-02, the owner: "for the ds axis users, have a
 * sub account option or type that allows the superadmin to select only the modules that can be
 * accessed because i want some people to only have the access veterinary dentistry and everything
 * else is hidden or not shown and vice versa").
 *
 * An Admin account (users.accountType "admin", every account made before) opens everything and
 * manages the accounts. A Sub account (accountType "sub") opens only the modules ticked for it on
 * Admin Users (users.modules, a list of these keys): the sidebar and the top bar show nothing
 * else, and App\Http\Middleware\ModuleGate refuses every other page (deny by default: a page
 * whose address is in no module here is closed to sub accounts). See App\Support\ModuleAccess.
 *
 *   label     what Admin Users shows beside the tick box
 *   about     one line under it
 *   section   the sidebar's section it sits in
 *   paths     the page addresses it opens (request()->is() patterns, without the leading slash)
 *   except    addresses inside those patterns that belong to another module
 *   home      the route a sub account lands on when this is its first module
 *   parent    a part of a bigger module (Veterinary Dentistry's sub-modules): the parent's own
 *             pages (parents.*.paths) open when any of its parts is ticked
 *   brands    (Studio) the only Studio companies the account sees through this module, when it
 *             does not have the whole Studio (brandKeys)
 */
return [
    'parents' => [
        'vetdentistry' => [
            'label' => 'Veterinary Dentistry',
            'section' => 'Businesses',
            'paths' => ['vd-home', 'vd-wordpress', 'vd-wordpress-*'],
            'home' => 'vd.home',
        ],
    ],

    'modules' => [
        'dashboard' => [
            'label' => 'Home dashboard', 'about' => 'The first page: every business at a glance (its Reports tab).',
            'section' => 'General', 'paths' => ['/', 'dashboard', 'dashboard/data', 'dashboard-reports-data', 'welcome'], 'home' => 'root',
        ],

        // Businesses
        'anisenso' => [
            'label' => 'anee.io', 'about' => 'The farm app\'s back office: Schedule Manager, clients, orders, website, community.',
            'section' => 'Businesses', 'paths' => ['anisenso', 'anisenso-*'], 'home' => 'anisenso-schedule-manager.index',
        ],
        'touristguide' => [
            'label' => 'TouristGuidePh', 'about' => 'The tourism site\'s back office: keywords, inquiries, clients, listings, blog.',
            'section' => 'Businesses', 'paths' => ['resort-guru', 'resort-guru-*'], 'home' => 'resort-guru.dashboard',
        ],
        'games' => [
            'label' => 'Games', 'about' => 'Salpakan Generals, Tupad Run and the games website.',
            'section' => 'Businesses', 'paths' => ['games-*'], 'home' => 'games-salpakan-players.index',
        ],
        'meetly' => [
            'label' => 'LemonJuice', 'about' => 'The video-meeting SaaS: clients, payments, support.',
            'section' => 'Businesses', 'paths' => ['saas-meetly', 'saas-meetly-*'], 'home' => 'meetly.dashboard',
        ],
        'vd.poster' => [
            'label' => 'Studio & Group Poster', 'about' => 'Design, schedule and post to Facebook groups, for Veterinary Dentistry only.',
            'section' => 'Businesses', 'parent' => 'vetdentistry',
            // The Facebook groups it posts to are its company's Studio destinations (Studio > Settings), so the
            // Facebook module's own group pages (Groups, Group campaign, Group finder) stay out, as does the Swipe file.
            'paths' => ['studio', 'studio-*', 'vd-poster', 'vd-poster-*'], 'except' => ['studio-swipes*', 'studio-group*'],
            'home' => 'vd.poster', 'brands' => ['vetdentistry'],
        ],
        'vd.seo' => [
            'label' => 'SEO Manager', 'about' => 'The WordPress website\'s SEO: scan, batches of fixes you approve, results.',
            'section' => 'Businesses', 'parent' => 'vetdentistry', 'paths' => ['seo-*', 'vd-seo', 'vd-seo-*'], 'home' => 'seo.dashboard',
        ],
        'vd.support' => [
            'label' => 'Email support', 'about' => 'Tickets from the support mailbox, the AI writer, Keap and course access.',
            'section' => 'Businesses', 'parent' => 'vetdentistry', 'paths' => ['vd-support', 'vd-support-*'], 'home' => 'vd-support.index',
        ],
        'vd.events' => [
            'label' => 'AI Event Creator', 'about' => 'Events: the page, the Zoom meeting, the Keap flow, the replay.',
            'section' => 'Businesses', 'parent' => 'vetdentistry', 'paths' => ['vd-events', 'vd-events-*'], 'home' => 'vd-events.index',
        ],
        'vd.classmarker' => [
            'label' => 'ClassMarker', 'about' => 'The monthly RACE CE rosters from ClassMarker results.',
            'section' => 'Businesses', 'parent' => 'vetdentistry', 'paths' => ['vd-classmarker', 'vd-classmarker-*'], 'home' => 'vd-classmarker.index',
        ],

        // Marketing
        'studio' => [
            'label' => 'Studio', 'about' => 'Every company\'s posts: record, design, the Post library, the Scheduler, results.',
            'section' => 'Marketing', 'paths' => ['studio', 'studio-*'], 'except' => ['studio-group*', 'studio-swipes*'], 'home' => 'studio.index',
        ],
        'facebook' => [
            'label' => 'Facebook', 'about' => 'Group manager, Friend finder, Marketplace manager, Comments manager.',
            'section' => 'Marketing', 'paths' => ['fb-*', 'studio-group*'], 'home' => 'studio-groups.index',
        ],
        'swipes' => [
            'label' => 'Swipe file', 'about' => 'Posts saved from the social sites.',
            'section' => 'Marketing', 'paths' => ['studio-swipes*'], 'home' => 'studio-swipes.index',
        ],
        'linkedin' => [
            'label' => 'LinkedIn', 'about' => 'Flows, prospects, messages, comments.',
            'section' => 'Marketing', 'paths' => ['linkedin', 'linkedin-*'], 'home' => 'linkedin.index',
        ],
        'outreach' => [
            'label' => 'Lead Finder', 'about' => 'Google Maps leads and the email flows.',
            'section' => 'Marketing', 'paths' => ['outreach', 'outreach-*'], 'home' => 'outreach.dashboard',
        ],
        'crm' => [
            'label' => 'CRM', 'about' => 'Contacts by company (Lead Finder\'s live emails come in by themselves), emails, flows, fields and tags.',
            'section' => 'Marketing', 'paths' => ['crm', 'crm-*'], 'home' => 'crm.contacts',
        ],
        'seo' => [
            'label' => 'SEO Manager', 'about' => 'Every website\'s SEO (the account\'s own sites and settings).',
            'section' => 'Marketing', 'paths' => ['seo-*'], 'home' => 'seo.dashboard',
        ],

        // Sales
        'sales' => [
            'label' => 'Sales & Orders', 'about' => 'Every business\'s sales, the report and the sales email flows.',
            'section' => 'Sales', 'paths' => ['sales-*'], 'home' => 'sales-orders.index',
        ],
        'mailbox' => [
            'label' => 'Mailbox', 'about' => 'The Inbox and the mailboxes every module uses.',
            'section' => 'Sales', 'paths' => ['mailbox', 'mailbox-*'], 'home' => 'mailbox.index',
        ],
        'ecommerce' => [
            'label' => 'E-commerce', 'about' => 'Stores, products, orders, shipping, affiliates.',
            'section' => 'Sales', 'paths' => ['ecom-*', 'customers'], 'home' => 'ecom-orders',
        ],

        // Tools
        'rss' => [
            'label' => 'RSS Feeds', 'about' => 'The news feeds and their sources.',
            'section' => 'Tools', 'paths' => ['rss-*'], 'home' => 'rss-feeds',
        ],
        'settings' => [
            'label' => 'Settings > Payments', 'about' => 'The GCash and bank accounts, the receipt AI and PayPal every business uses.',
            'section' => 'Tools', 'paths' => ['settings-*'], 'home' => 'settings-payments.index',
        ],
    ],

    // Open to every signed-in account: signing in and out, the password reset, the session heartbeat,
    // files and tracked links, and the page a sub account with nothing ticked sees. (Not the template's
    // update-profile/{id} and update-password/{id}: they change whichever account the id names.)
    'always' => [
        'login', 'logout', 'password/*', 'email/*', 'admin-heartbeat',
        'csrf-token', 'sanctum/*', 'storage/*', 'go', 'mail-click', 'mail-open', 'mail-unsubscribe', 'invoice/*',
        'index/*', 'no-access',
    ],

    // Never a sub account's, whatever is ticked: the accounts themselves.
    'admin_only' => ['users', 'users-*', 'users/*'],
];
