<?php

/*
 * Studio module: make, edit and schedule social videos and photos.
 * Credentials (platform apps, AI keys) are saved on Studio > Settings, in
 * studio_settings (encrypted); nothing here is secret.
 */
return [

    // Every size the recorder and the editor offer. maxSeconds is the
    // platform's own upper limit; ideal is what usually performs best.
    'presets' => [
        'tiktok' => ['label' => 'TikTok', 'icon' => 'bxl-tiktok', 'width' => 1080, 'height' => 1920, 'ratio' => '9:16', 'maxSeconds' => 600, 'ideal' => '21–60 s'],
        'reels' => ['label' => 'Instagram Reels', 'icon' => 'bxl-instagram', 'width' => 1080, 'height' => 1920, 'ratio' => '9:16', 'maxSeconds' => 180, 'ideal' => '15–90 s'],
        'shorts' => ['label' => 'YouTube Shorts', 'icon' => 'bxl-youtube', 'width' => 1080, 'height' => 1920, 'ratio' => '9:16', 'maxSeconds' => 180, 'ideal' => '15–60 s'],
        'fb_reels' => ['label' => 'Facebook Reels', 'icon' => 'bxl-facebook-circle', 'width' => 1080, 'height' => 1920, 'ratio' => '9:16', 'maxSeconds' => 90, 'ideal' => '15–60 s'],
        'story' => ['label' => 'Stories (IG / FB)', 'icon' => 'bx-mobile', 'width' => 1080, 'height' => 1920, 'ratio' => '9:16', 'maxSeconds' => 60, 'ideal' => '5–15 s'],
        'ig_feed' => ['label' => 'Instagram / Facebook Feed', 'icon' => 'bx-photo-album', 'width' => 1080, 'height' => 1350, 'ratio' => '4:5', 'maxSeconds' => 60, 'ideal' => '15–60 s'],
        'square' => ['label' => 'Square post', 'icon' => 'bx-square', 'width' => 1080, 'height' => 1080, 'ratio' => '1:1', 'maxSeconds' => 60, 'ideal' => '15–60 s'],
        'linkedin' => ['label' => 'LinkedIn', 'icon' => 'bxl-linkedin-square', 'width' => 1080, 'height' => 1350, 'ratio' => '4:5', 'maxSeconds' => 600, 'ideal' => '30–90 s'],
        'youtube' => ['label' => 'YouTube (landscape)', 'icon' => 'bx-tv', 'width' => 1920, 'height' => 1080, 'ratio' => '16:9', 'maxSeconds' => 3600, 'ideal' => '3–12 min'],
        'pinterest' => ['label' => 'Pinterest video pin', 'icon' => 'bxl-pinterest', 'width' => 1000, 'height' => 1500, 'ratio' => '2:3', 'maxSeconds' => 900, 'ideal' => '6–15 s'],
        // was "X (Twitter)" (X is off since 2026-12-09); the key stays for projects made with it
        'x' => ['label' => 'Landscape 720p', 'icon' => 'bx-rectangle', 'width' => 1280, 'height' => 720, 'ratio' => '16:9', 'maxSeconds' => 600, 'ideal' => '15–60 s'],
    ],

    // The Post designer's sizes (still images). Instagram feed photos must be
    // 4:5 to 1.91:1 and at most 1440 px wide; a story size is for stories.
    'design_sizes' => [
        'ig_square' => ['label' => 'Instagram / Facebook post', 'icon' => 'bxl-instagram', 'width' => 1080, 'height' => 1080, 'ratio' => '1:1'],
        'ig_portrait' => ['label' => 'Instagram portrait', 'icon' => 'bx-photo-album', 'width' => 1080, 'height' => 1350, 'ratio' => '4:5'],
        'story' => ['label' => 'Story (IG / FB / TikTok)', 'icon' => 'bx-mobile', 'width' => 1080, 'height' => 1920, 'ratio' => '9:16'],
        'link' => ['label' => 'Facebook / LinkedIn link image', 'icon' => 'bxl-facebook-circle', 'width' => 1200, 'height' => 628, 'ratio' => '1.91:1'],
        'li_square' => ['label' => 'LinkedIn post', 'icon' => 'bxl-linkedin-square', 'width' => 1200, 'height' => 1200, 'ratio' => '1:1'],
        'x' => ['label' => 'Landscape post', 'icon' => 'bx-rectangle', 'width' => 1600, 'height' => 900, 'ratio' => '16:9'], // was "X (Twitter) post"; the key stays for designs made with it
        'yt_thumb' => ['label' => 'YouTube thumbnail', 'icon' => 'bxl-youtube', 'width' => 1280, 'height' => 720, 'ratio' => '16:9'],
        'pin' => ['label' => 'Pinterest pin', 'icon' => 'bxl-pinterest', 'width' => 1000, 'height' => 1500, 'ratio' => '2:3'],
    ],

    // The social platforms a brand can connect, and what each one takes.
    // app: which developer app (Studio > Settings > Platform apps) signs it in;
    //   "extension" = no app: the DS AXIS Facebook Sharer Chrome extension posts
    //   it in the admin's own signed-in Chrome (no API exists for it).
    // off: true = turned off (2026-12-09: "remove X or twitter on all"): not
    //   offered anywhere, due posts are canceled; kept so it can come back.
    // oneForAll: true = one account posts for every company that uses the
    //   platform (2026-12-09, the LinkedIn profile: "it should be posted for
    //   linkedin in my own profile account regardless of the company"):
    //   connecting it on one company puts the same sign-in on all of them
    //   (StudioPlatforms::shareAccount; a row per company).
    // Instagram accounts connect through Meta (a Page's linked account) or,
    // since 2026-12-09, through Instagram's own login (Creator accounts with no
    // Page): that account's meta.app is "instagram" (StudioPlatforms::forAccount).
    // 2026-12-14: 'text' = takes a words-only post; 'images' = most photos in one post (0 = no photos;
    // more than 1 = a carousel / album / gallery). Video posts stay one video.
    // 'mixed' (2026-12-24, the user: "allow combination of image and video when creating a post"): takes photos and
    // videos together in one post, up to 'images' files (an Instagram carousel of both; the Facebook profile's post box,
    // through the Sharer extension 1.17.0). The others take photos or one video: the composer gives them their own
    // files of a mixed post (step 4), which they post alone. A Facebook Page cannot: its API attaches photos only.
    // 'mixVideoSeconds': the longest video in such a post (Instagram: carousel videos 3 to 60 s).
    // 'link' (2026-12-18): takes a link post (the link's preview card, no file): true, 'image' (Pinterest: a pin of
    // the link's preview picture, so the link needs one) or false (Instagram: links in captions do not open).
    'platforms' => [
        'facebook' => ['label' => 'Facebook Page', 'icon' => 'bxl-facebook-circle', 'color' => '#1877f2', 'app' => 'meta', 'video' => true, 'image' => true, 'captionMax' => 5000, 'maxSeconds' => 900, 'text' => true, 'link' => true, 'images' => 10],
        'fbprofile' => ['label' => 'Facebook profile', 'icon' => 'bxl-facebook-square', 'color' => '#1659c7', 'app' => 'extension', 'video' => true, 'image' => true, 'captionMax' => 5000, 'maxSeconds' => 900, 'text' => true, 'link' => true, 'images' => 10, 'mixed' => true],
        'instagram' => ['label' => 'Instagram', 'icon' => 'bxl-instagram', 'color' => '#e1306c', 'app' => 'meta', 'video' => true, 'image' => true, 'captionMax' => 2200, 'maxSeconds' => 900, 'text' => false, 'link' => false, 'images' => 20, 'mixed' => true, 'mixVideoSeconds' => 60], // carousels take up to 20 (developers.facebook.com/docs/instagram-platform/content-publishing)
        'youtube' => ['label' => 'YouTube', 'icon' => 'bxl-youtube', 'color' => '#ff0000', 'app' => 'google', 'video' => true, 'image' => false, 'captionMax' => 5000, 'titleMax' => 100, 'maxSeconds' => 43200, 'text' => false, 'link' => false, 'images' => 0],
        'tiktok' => ['label' => 'TikTok', 'icon' => 'bxl-tiktok', 'color' => '#111111', 'app' => 'tiktok', 'video' => true, 'image' => false, 'captionMax' => 2200, 'maxSeconds' => 600, 'text' => false, 'link' => false, 'images' => 0],
        'linkedin' => ['label' => 'LinkedIn profile', 'icon' => 'bxl-linkedin-square', 'color' => '#0a66c2', 'app' => 'linkedin', 'video' => true, 'image' => true, 'captionMax' => 3000, 'maxSeconds' => 1800, 'oneForAll' => true, 'text' => true, 'link' => true, 'images' => 20],
        'linkedin_page' => ['label' => 'LinkedIn Page', 'icon' => 'bxl-linkedin', 'color' => '#004182', 'app' => 'linkedin_pages', 'video' => true, 'image' => true, 'captionMax' => 3000, 'maxSeconds' => 1800, 'off' => true, 'text' => true, 'link' => true, 'images' => 20], // off 2026-12-09: LinkedIn posts go on the admin's own profile
        'pinterest' => ['label' => 'Pinterest', 'icon' => 'bxl-pinterest', 'color' => '#e60023', 'app' => 'pinterest', 'video' => true, 'image' => true, 'captionMax' => 500, 'titleMax' => 100, 'maxSeconds' => 900, 'text' => false, 'link' => 'image', 'images' => 5],
        // 2027-01-02: a Facebook group the company posts in (one account per group, its address in profileUrl), posted by
        // the Sharer extension 1.22.0 in the group's own post box (Veterinary Dentistry's Group Poster)
        'fbgroup' => ['label' => 'Facebook group', 'icon' => 'bx-group', 'color' => '#4267b2', 'app' => 'extension', 'video' => true, 'image' => true, 'captionMax' => 5000, 'maxSeconds' => 900, 'text' => true, 'link' => true, 'images' => 10, 'mixed' => true],
        'reddit' => ['label' => 'Reddit', 'icon' => 'bxl-reddit', 'color' => '#ff4500', 'app' => 'extension', 'video' => false, 'image' => true, 'captionMax' => 10000, 'titleMax' => 300, 'maxSeconds' => 0, 'text' => true, 'link' => true, 'images' => 20],
        'x' => ['label' => 'X (Twitter)', 'icon' => 'bx-x-logo', 'color' => '#000000', 'app' => 'x', 'video' => true, 'image' => true, 'captionMax' => 280, 'maxSeconds' => 140, 'off' => true, 'text' => true, 'link' => true, 'images' => 4],
    ],

    // 2026-12-09: which platforms a company posts to (studio_brands.platforms;
    // null = these defaults). A personal brand (John Tugare) posts on the
    // admin's own profiles; companies on their Pages, and on LinkedIn on the
    // admin's own profile too (2026-12-09: not the companies' LinkedIn Pages).
    'brand_platforms' => [
        'personal' => ['fbprofile', 'instagram', 'linkedin'],
        'company' => ['facebook', 'instagram', 'youtube', 'tiktok', 'linkedin', 'pinterest', 'reddit'],
        'personal_keys' => ['johntugare'],
    ],

    // The developer apps the Settings page asks for, with where to make them.
    'apps' => [
        'meta' => ['label' => 'Meta (Facebook + Instagram)', 'icon' => 'bxl-meta', 'idLabel' => 'App ID', 'secretLabel' => 'App Secret', 'console' => 'https://developers.facebook.com/apps'],
        'instagram' => ['label' => 'Instagram (Instagram login)', 'icon' => 'bxl-instagram', 'idLabel' => 'Instagram app ID', 'secretLabel' => 'Instagram app secret', 'console' => 'https://developers.facebook.com/apps'],
        'google' => ['label' => 'Google (YouTube)', 'icon' => 'bxl-google', 'idLabel' => 'OAuth Client ID', 'secretLabel' => 'Client Secret', 'console' => 'https://console.cloud.google.com/auth/clients'],
        'tiktok' => ['label' => 'TikTok', 'icon' => 'bxl-tiktok', 'idLabel' => 'Client Key', 'secretLabel' => 'Client Secret', 'console' => 'https://developers.tiktok.com/apps'],
        'linkedin' => ['label' => 'LinkedIn (your profile)', 'icon' => 'bxl-linkedin-square', 'idLabel' => 'Client ID', 'secretLabel' => 'Client Secret', 'console' => 'https://www.linkedin.com/developers/apps'],
        'linkedin_pages' => ['label' => 'LinkedIn Pages (companies)', 'icon' => 'bxl-linkedin', 'idLabel' => 'Client ID', 'secretLabel' => 'Client Secret', 'console' => 'https://www.linkedin.com/developers/apps', 'off' => true],
        'pinterest' => ['label' => 'Pinterest', 'icon' => 'bxl-pinterest', 'idLabel' => 'App ID', 'secretLabel' => 'App secret key', 'console' => 'https://developers.pinterest.com/apps/'],
        'x' => ['label' => 'X (Twitter)', 'icon' => 'bx-x-logo', 'idLabel' => 'OAuth 2.0 Client ID', 'secretLabel' => 'Client Secret', 'console' => 'https://console.x.com', 'off' => true],
    ],

    // Google Fonts the editor loads (canvas text needs them loaded first).
    'fonts' => [
        'Poppins', 'Inter', 'Montserrat', 'Oswald', 'Bebas Neue', 'Anton', 'Russo One', 'Black Ops One',
        'Bangers', 'Playfair Display', 'Nunito', 'Lato', 'Merriweather', 'Permanent Marker',
        // anee.io's own: headings and body text on the site
        'Instrument Sans', 'Nunito Sans',
        // dragonscalegames.digital's own: display and body text
        'Lilita One', 'Fredoka',
        // John Tugare's site: headings and text
        'Raleway',
        // touristguide.ph's own headings (2027-01-02)
        'Plus Jakarta Sans',
    ],

    'upload' => [
        // S3 multipart parts must be at least 5 MiB (all but the last, and
        // R2 wants them all the same size), and a chunk has to fit under
        // PHP's post_max_size. 5 MiB does both.
        'chunk_bytes' => 5 * 1024 * 1024,
        'max_bytes' => [
            'video' => 2 * 1024 * 1024 * 1024,
            'image' => 40 * 1024 * 1024,
            'audio' => 200 * 1024 * 1024,
        ],
        // An upload nobody finished is thrown away after this many hours.
        'expire_hours' => 24,
    ],

    // Checked 2026-11-29. OpenAI's Sora (Videos API) shut down 2026-09-24 and
    // Google's Veo models on the Gemini API by 2026-10-22; Gemini Omni Flash
    // (Interactions API) is the video model an API key can still reach.
    // The model box on the AI form is free text, so a newer id can be typed.
    'ai' => [
        'image_models' => [
            'openai' => ['gpt-image-2.6-flare' => 'GPT Image 2.6 Flare (fast)', 'gpt-image-2.6-sunburst' => 'GPT Image 2.6 Sunburst (precise)', 'gpt-image-2' => 'GPT Image 2'],
            'gemini' => ['gemini-nano-banana-2.1' => 'Nano Banana 2.1', 'gemini-3.1-flash-image' => 'Gemini 3.1 Flash Image', 'gemini-3-pro-image' => 'Gemini 3 Pro Image'],
        ],
        'video_models' => [
            'gemini' => ['gemini-omni-1.2-flash' => 'Gemini Omni 1.2 Flash'],
        ],
        // seconds a generated video may be, and the resolutions offered
        'video_seconds' => [3, 15],
        'video_resolutions' => ['720p' => '720p (about $0.07 a second)', '1080p' => '1080p (about $0.10 a second)', '360p' => '360p (draft, about $0.02 a second)'],
        'text_default_models' => ['claude' => 'claude-sonnet-5-5', 'openai' => 'gpt-4o-mini', 'gemini' => 'gemini-2.5-flash'],
    ],

    // Free music search (Openverse: Creative Commons audio from Jamendo,
    // Freesound, Wikimedia...). Only licences that allow commercial use are
    // asked for. 2026-12-10: Kevin MacLeod's catalogue (incompetech.com, about
    // 1,400 tracks, CC BY 4.0, published by him as JSON for apps), searched
    // here; and an optional Openverse app key (client credentials, from
    // POST /v1/auth_tokens/register/) for more searches a day than the
    // anonymous 1,000.
    'music' => [
        'openverse_url' => 'https://api.openverse.org/v1/audio/',
        'openverse_token_url' => 'https://api.openverse.org/v1/auth_tokens/token/',
        'openverse_client_id' => env('STUDIO_OPENVERSE_CLIENT_ID'),
        'openverse_client_secret' => env('STUDIO_OPENVERSE_CLIENT_SECRET'),
        'incompetech_catalog' => 'https://incompetech.com/music/royalty-free/pieces.json',
        'incompetech_files' => 'https://incompetech.com/music/royalty-free/mp3-royaltyfree/',
        'user_agent' => 'DS-AXIS-Studio/1.0 (social video editor)',
    ],

    // 2026-12-07: the Post library (/studio-posts). Each post has one file per
    // platform, in the design size that platform takes best (Facebook and
    // Instagram share the 4:5 portrait; TikTok and YouTube take no photos).
    // Ready-made posts: database/data/studio-library/<brandKey>/*.json; their
    // photos are free-licence (CC0, public domain, CC BY) and are copied into
    // the admin's library from these hosts only.
    'library' => [
        'files' => [
            'facebook' => 'ig_portrait',
            'instagram' => 'ig_portrait',
            'linkedin' => 'li_square',
            'pinterest' => 'pin',
            'reddit' => 'ig_portrait',
            'x' => 'x', // X is off (2026-12-09): its files are kept but not shown or made
        ],
        // 2026-12-09: a post's reel (its 9:16 video, made in the browser from the design) goes to these, in this order
        'reels' => ['facebook', 'instagram', 'youtube', 'tiktok'],
        'reel_size' => ['width' => 1080, 'height' => 1920],
        // account platforms that post a file made for another one (same picture and caption)
        'file_for' => [
            'fbprofile' => 'facebook',
            'fbgroup' => 'facebook',
            'linkedin_page' => 'linkedin',
        ],
        // the design template for each pillar (the Nth post takes the Nth, round)
        'templates' => [
            'educational' => ['libtop', 'libsplit', 'libfull'],
            'critical_opinion' => ['libbold', 'libtop', 'libfull'],
            'amazing_share' => ['libfull', 'libsplit', 'libtop'],
            'quotes' => ['libquote', 'libquote2'],
            'tips' => ['libtips'],
            'stories' => ['libfull', 'libsplit', 'libtop'],
            'questions' => ['libask'],
            'myth_fact' => ['libmyth'],
            'ph_celebrations' => ['libfull', 'libtop', 'libsplit'],
            // 2027-01-02: one surprising fact a post
            'trivia' => ['libtop', 'libfull', 'libsplit'],
            '*' => ['libtop', 'libsplit', 'libfull'],
        ],
        // a company's own templates per pillar, over the ones above (2026-12-24: John Tugare's
        // posts are words only, in his facets look, on the libw* templates of studio-design-library.js)
        'brand_templates' => [
            // 2027-01-02: TouristGuide.ph's trivia posts on its own trivia cards (studio-design-library.js)
            'touristguideph' => [
                'trivia' => ['libttri', 'libttri2'],
            ],
            'johntugare' => [
                'educational' => ['libwhead', 'libwpanel'],
                'critical_opinion' => ['libwbold', 'libwhead'],
                'amazing_share' => ['libwhead', 'libwpanel'],
                'quotes' => ['libwquote'],
                'tips' => ['libwtips'],
                'stories' => ['libwpanel', 'libwhead'],
                'questions' => ['libwask'],
                'myth_fact' => ['libwmyth'],
                'ph_celebrations' => ['libwbold', 'libwhead'],
                '*' => ['libwhead', 'libwpanel'],
            ],
        ],
        // the celebrations PH celebrations posts are for (studio_library_posts.occasion):
        // [name, when, tone, span (days), approx]; "when" is a studio-calendar.js rule (md, nth,
        // after, easter, lunar, hijri; null = any day), so the page shows when each next falls.
        // Same dates as the video editor's Occasions (studio-occasions.js).
        'occasions' => [
            'newyear' => ["New Year's Day", ['md' => [1, 1]], 'festive'],
            'threekings' => ['Three Kings', ['after' => [1, 2, 0]], 'festive'],
            'nazareno' => ['Feast of the Black Nazarene', ['md' => [1, 9]], 'quiet'],
            'sinulog' => ['Sinulog', ['nth' => [1, 0, 3]], 'festive'],
            'atiatihan' => ['Ati-Atihan', ['nth' => [1, 0, 3]], 'festive'],
            'dinagyang' => ['Dinagyang', ['nth' => [1, 0, 4]], 'festive'],
            'cny' => ['Chinese New Year', ['lunar' => [1, 1]], 'festive'],
            'panagbenga' => ['Panagbenga', ['md' => [2, 1]], 'festive', 28],
            'valentines' => ["Valentine's Day", ['md' => [2, 14]], 'festive'],
            'edsa' => ['EDSA People Power anniversary', ['md' => [2, 25]], 'proud'],
            'womens' => ["National Women's Month", ['md' => [3, 1]], 'festive', 31],
            'summer' => ['Summer', ['md' => [3, 15]], 'festive', 75, true],
            'graduation' => ['Graduation season', ['md' => [3, 20]], 'festive', 25, true],
            'ashwed' => ['Ash Wednesday', ['easter' => -46], 'quiet'],
            'palmsunday' => ['Palm Sunday', ['easter' => -7], 'quiet'],
            'holyweek' => ['Holy Week', ['easter' => -3], 'quiet', 4],
            'goodfriday' => ['Good Friday', ['easter' => -2], 'quiet'],
            'easter' => ['Easter Sunday', ['easter' => 0], 'festive'],
            'kagitingan' => ['Araw ng Kagitingan', ['md' => [4, 9]], 'proud'],
            'labor' => ['Labor Day', ['md' => [5, 1]], 'proud'],
            'farmers' => ["Farmers' and Fisherfolk Month", ['md' => [5, 1]], 'proud', 31],
            'flores' => ['Flores de Mayo', ['md' => [5, 1]], 'festive', 31],
            'mothers' => ["Mother's Day", ['nth' => [5, 0, 2]], 'festive'],
            'pahiyas' => ['Pahiyas', ['md' => [5, 15]], 'festive'],
            'independence' => ['Independence Day', ['md' => [6, 12]], 'proud'],
            'rainy' => ['Rainy season', ['md' => [6, 1]], 'quiet', 120, true],
            'school' => ['Back to school', ['md' => [6, 8]], 'festive', 10, true],
            'fathers' => ["Father's Day", ['nth' => [6, 0, 3]], 'festive'],
            'wika' => ['Buwan ng Wika', ['md' => [8, 1]], 'proud', 31],
            'kadayawan' => ['Kadayawan', ['nth' => [8, 0, 3]], 'festive'],
            'ninoy' => ['Ninoy Aquino Day', ['md' => [8, 21]], 'quiet'],
            'heroes' => ['National Heroes Day', ['nth' => [8, 1, -1]], 'proud'],
            'ber' => ['Ber months', ['md' => [9, 1]], 'festive', 30],
            'teachers' => ["Teachers' Day", ['md' => [10, 5]], 'festive'],
            'masskara' => ['MassKara', ['nth' => [10, 0, 4]], 'festive'],
            'halloween' => ['Halloween', ['md' => [10, 31]], 'festive'],
            'undas' => ['Undas', ['md' => [11, 1]], 'quiet', 2],
            'rice' => ['Rice Awareness Month', ['md' => [11, 1]], 'proud', 30],
            'bonifacio' => ['Bonifacio Day', ['md' => [11, 30]], 'proud'],
            'immaculate' => ['Immaculate Conception', ['md' => [12, 8]], 'quiet'],
            'simbang' => ['Simbang Gabi', ['md' => [12, 16]], 'festive', 9],
            'nochebuena' => ['Noche Buena', ['md' => [12, 24]], 'festive'],
            'christmas' => ['Christmas', ['md' => [12, 25]], 'festive'],
            'rizal' => ['Rizal Day', ['md' => [12, 30]], 'quiet'],
            'nye' => ["New Year's Eve", ['md' => [12, 31]], 'festive'],
            'ramadan' => ['Ramadan begins', ['hijri' => [9, 1]], 'quiet', 1, true],
            'qadr' => ['Lailatul Qadr', ['hijri' => [9, 27]], 'quiet', 1, true],
            'eidfitr' => ["Eid'l Fitr", ['hijri' => [10, 1]], 'festive', 1, true],
            'eidadha' => ["Eid'l Adha", ['hijri' => [12, 10]], 'festive', 1, true],
            'amunjadid' => ['Amun Jadid', ['hijri' => [1, 1]], 'quiet', 1, true],
            'maulid' => ['Maulid un-Nabi', ['hijri' => [3, 12]], 'quiet', 1, true],
            'isramiraj' => ["Isra' Mi'raj", ['hijri' => [7, 27]], 'quiet', 1, true],
            'fiesta' => ['Town fiesta', null, 'festive'],
            'harvest' => ['Harvest time', null, 'festive'],
        ],
        // fingerprints of earlier versions of the ready-made posts (StudioPostLibrary::refreshStarter)
        'history_dir' => null,
        // where ready-made posts' photos may be downloaded from (Openverse results point at these)
        'photo_hosts' => ['wikimedia.org', 'staticflickr.com', 'flickr.com', 'rawpixel.com', 'stocksnap.io', 'nappy.co', 'openverse.org', 'inaturalist-open-data.s3.amazonaws.com'],
        'photo_max_bytes' => 25 * 1024 * 1024,
        // photos copied per page call / per studio:run --ai minute, and the pause between two downloads
        // (Wikimedia answers 429 to quick bursts; a 429 pauses every copy, see StudioPostLibrary::fetchPhotos)
        'photo_batch' => 6,
        'photo_batch_cron' => 20,
        'photo_gap_ms' => 1500,
        'user_agent' => 'DS-Axis-Studio/1.0 (content library; free-licence photo search)',
    ],
];
