# Logic Architect - DS AXIS Logic & Data Flow Map

> **Purpose**: This skill provides a comprehensive map of all logic flows, data flows, processing workflows, and external integrations in the DS AXIS (Dragon Scale Axis) application. It synthesizes information from `codebase-architect.md` (system structure) and `database-architect.md` (data schema) to document how data moves through the system and how business logic is executed.
>
> **System Context**: DS AXIS is the centralized admin dashboard for Dragon Scale Web Company. As the parent system managing multiple sub-ventures, the logic flows documented here represent administrative operations across all business modules.

---

## 1. System Architecture & Skill Harmony

### 1.1 DS AXIS Purpose

DS AXIS serves as the **centralized admin backend** for Dragon Scale Web Company, managing:
- ~~Crypto Investment~~ (Dragon Scale Crypto: the Crypto Checker, removed 2026-12-15; its tables kept with their data, nothing reads them)
- **E-commerce** (Dragon Scale Store(s))
- **Courses & Memberships** (Ani-Senso Academy)
- ~~CRM~~ (leads, business contacts, forms: removed 2026-12-17; the crm_ tables kept, nothing reads them; Joy, George and Herbert moved to anee.io's old-list onboarding, not started)
- **Client Management** (Cross-Venture: clients, access tags)
- **Access Control & Triggers** (Cross-Venture)
- **Affiliates** (Cross-Venture, expanding)
- **Games** (Salpakan Tactics!: players, play, sales and analytics codes synced from the game server; Section 8b)
- **Streamr** (the livestream-selling SaaS: its purchases in /ecom-orders, client registry, payment reviews, support desk; a signed API both ways; Section 8c)
- **Future Ventures** (Designed for growth)

### 1.2 Skill System Architecture

This skill works in conjunction with companion skills:

```
┌─────────────────────────────────────────────────────────────────────────┐
│                         ARCHITECT SKILL SYSTEM                          │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  ┌─────────────────────┐                     ┌─────────────────────┐   │
│  │  CODEBASE-ARCHITECT │◄───────────────────►│ DATABASE-ARCHITECT  │   │
│  │  (System Structure) │                     │   (Data Schema)     │   │
│  │                     │                     │                     │   │
│  │  • Directory layout │                     │  • Table schemas    │   │
│  │  • MVC patterns     │                     │  • Relationships    │   │
│  │  • View templates   │                     │  • Data types       │   │
│  │  • JS patterns      │                     │  • Indexes          │   │
│  │  • Route conventions│                     │  • Soft deletes     │   │
│  └──────────┬──────────┘                     └──────────┬──────────┘   │
│             │                                           │               │
│             └────────────────┬──────────────────────────┘               │
│                              │                                          │
│                              ▼                                          │
│                 ┌─────────────────────────┐                            │
│                 │    LOGIC-ARCHITECT      │                            │
│                 │   (Data & Logic Flow)   │                            │
│                 │                         │                            │
│                 │  • Business logic       │                            │
│                 │  • Data transformations │                            │
│                 │  • External APIs        │                            │
│                 │  • Processing workflows │                            │
│                 │  • Authentication flows │                            │
│                 │  • Notification systems │                            │
│                 └─────────────────────────┘                            │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

---

## 2. Authentication & Authorization Flows

### 2.1 Web Authentication Flow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                        WEB AUTHENTICATION FLOW                          │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  User                                                                   │
│    │                                                                    │
│    ▼                                                                    │
│  [Login Form] ──► [POST /login]                                        │
│                         │                                               │
│                         ▼                                               │
│              ┌─────────────────────┐                                   │
│              │   LoginController   │                                   │
│              │   attemptLogin()    │                                   │
│              └──────────┬──────────┘                                   │
│                         │                                               │
│                         ▼                                               │
│              ┌─────────────────────────────────────────┐               │
│              │  Query: SELECT * FROM users             │               │
│              │  WHERE email = ?                        │               │
│              │  AND (delete_status = 'active'          │               │
│              │       OR delete_status IS NULL)         │               │
│              └──────────┬──────────────────────────────┘               │
│                         │                                               │
│                         ▼                                               │
│              ┌─────────────────────┐                                   │
│              │  Hash::check()      │                                   │
│              │  Verify password    │                                   │
│              └──────────┬──────────┘                                   │
│                         │                                               │
│           ┌─────────────┴─────────────┐                                │
│           ▼                           ▼                                 │
│     [Success]                    [Failure]                             │
│           │                           │                                 │
│           ▼                           ▼                                 │
│  session()->regenerate()     ValidationException                       │
│           │                   "auth.failed"                            │
│           ▼                                                            │
│  redirect('/welcome')                                                  │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

**Key Files**:
- `app/Http/Controllers/Auth/LoginController.php`
- `app/Http/Middleware/Authenticate.php`

**Authorization Pattern**: All protected routes use `->middleware('auth')` which redirects to `/login` if unauthenticated.

### 2.2 API Token Authentication Flow (removed 2026-12-15)

This was the Crypto Checker's `GET /api/check-process?token=xxx` (`Api\CheckProcessController`, token looked up in the legacy `access-token` table). It was removed with the crypto feature on 2026-12-15 and now answers 404; the `access-token` table was kept with its data and nothing reads it. Machine callers now use per-module bearer tokens (Streamr, Meetly, games-site, LinkedIn and Studio extensions: see routes/api.php).

---

## 3. Crypto Module Logic Flows (removed)

The Crypto Checker was removed on 2026-12-15 (DS AXIS no longer does crypto): the `/api/check-process` price checker (an outside cron called it every 5 minutes; it read BTC prices from CoinGecko, emailed buy / sell alerts through each user's own SMTP row, and wrote price, ladder and difference history), the `/crypto-*` pages and the sidebar group, the `Crypto*` controllers and the models `Task`, `ThresholdTask`, `HistoricalPrice`, `HistoricalLadder`, `DifferenceHistory`, `IncomeLogger`, `NotificationHistory`, `NotificationEmail`, `NotificationReceiver`, `AccessToken`. Its tables (`task`, `threshold_task`, `historical_price`, `historical_ladder`, `difference_history`, `income_logger`, `notification_history`, `notification_email`, `notification_receiver`, `access-token`) were kept with their data; nothing reads them.

---

## 4. External API Integrations

### 4.1 CoinGecko API Integration (removed)

The BTC price lookup and the 0.5% CoinsPH fee maths (old §4.2) were part of the Crypto Checker, removed on 2026-12-15. Nothing calls CoinGecko any more.

---

### 4.3 Salpakan Tactics! Game Server API (Games module)

```
┌─────────────────────────────────────────────────────────────────────────┐
│               SALPAKAN GAME SERVER — /api/axis/v1 (SalpakanApiClient)   │
├─────────────────────────────────────────────────────────────────────────┤
│  Base: SALPAKAN_API_URL (default games-of-the-generals-web-production-  │
│        6zraos.laravel.cloud)                                            │
│  Every call: Authorization: Bearer {SALPAKAN_SYNC_TOKEN},               │
│              Accept: application/json; times ISO 8601 UTC               │
│                                                                         │
│  GET /players?updated_since=&page=&per_page=(≤500)                      │
│  GET /orders?updated_since=&page=&per_page=                             │
│      sorted updated_at, id; {"data": [...], "meta": {page, per_page,    │
│      total, last_page}}                                                 │
│  GET /activity?since=Y-m-d&page=&per_page=   one row per player per day │
│  GET /analytics   PUT /analytics (any of enabled, meta_pixel_id,        │
│      ga4_measurement_id, gtm_container_id, tiktok_pixel_id,             │
│      google_ads_id, google_ads_label, ga4_api_secret, meta_access_token │
│      — secrets write-only: value sets, "" clears, omitted keeps)        │
│                                                                         │
│  Errors → SalpakanApiException(status): 401 wrong/missing token (stops  │
│  the other game-server steps of the run), 422 field errors (shown on    │
│  Settings), 0 = unreachable (connection retried once).                  │
└─────────────────────────────────────────────────────────────────────────┘
```

### 4.4 Acumbamail API (email marketing)

```
┌─────────────────────────────────────────────────────────────────────────┐
│                  ACUMBAMAIL — AcumbamailClient                          │
├─────────────────────────────────────────────────────────────────────────┤
│  POST https://acumbamail.com/api/1/{function}/  form data, with         │
│       auth_token = ACUMBAMAIL_API_KEY (config services.acumbamail.key)  │
│                                                                         │
│  addSubscriber: list_id, merge_fields[email], double_optin              │
│                 (ACUMBAMAIL_DOUBLE_OPTIN, default 0), update_subscriber │
│                 = 1, complete_json = 1  → {"email", "id"}               │
│  unsubscribeSubscriber: list_id, email                                  │
│                                                                         │
│  200/201 ok · 400 bad argument (that subscriber: counted, retried up to │
│  max_attempts) · 401 wrong key (stop, report) · 429 too many calls      │
│  (stop, next sync carries on) · per_run 100, pause_ms 250 between calls │
│  Key not set → step "skipped", players stay pending, Settings says so.  │
└─────────────────────────────────────────────────────────────────────────┘
```

---

## 5. Notification System Flow (removed)

This was the Crypto Checker's buy / sell email alerts (per-user SMTP in `notification_email`, recipient in `notification_receiver`, log in `notification_history`, one alert per threshold level per day via `threshold_task`). Removed with the crypto feature on 2026-12-15; the four tables were kept with their data and nothing reads them. Each module now sends its own mail (Lead Finder, AniSystem mail, e-commerce store SMTP, Meetly / Streamr events).

---

## 6. E-commerce Module Logic Flows

### 6.1 Product Management CRUD Flow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    E-COMMERCE PRODUCT CRUD                              │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  LIST PRODUCTS                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Route: GET /ecom-products                                      │   │
│  │  Controller: ProductsController@index                           │   │
│  │                                                                   │   │
│  │  Query: EcomProduct::with('variants')                           │   │
│  │         ->where('deleteStatus', 1)                              │   │
│  │         ->orderBy('created_at', 'desc')                         │   │
│  │         ->get()                                                  │   │
│  │                                                                   │   │
│  │  View: ecommerce/products/index.blade.php                       │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  CREATE PRODUCT                                                        │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Route: POST /ecom-products-add                                 │   │
│  │  Controller: ProductsController@store                           │   │
│  │                                                                   │   │
│  │  Validation:                                                     │   │
│  │  • productName: required|string|max:255                         │   │
│  │  • productDescription: required|string                          │   │
│  │  • productStore: required|string                                │   │
│  │  • productType: required|in:ship,digital                        │   │
│  │                                                                   │   │
│  │  Insert: EcomProduct::create([                                  │   │
│  │      ...fields,                                                  │   │
│  │      'isActive' => 1,                                           │   │
│  │      'deleteStatus' => 1                                        │   │
│  │  ])                                                              │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  SOFT DELETE                                                           │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Route: DELETE /ecom-products/{id}                              │   │
│  │                                                                   │   │
│  │  Update: $product->update(['deleteStatus' => 0])                │   │
│  │                                                                   │   │
│  │  NOTE: Uses deleteStatus=0 (integer) NOT delete_status='deleted'│   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### 6.2 Product Variant Hierarchy

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    PRODUCT VARIANT HIERARCHY                            │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Product (ecom_products)                                               │
│    │                                                                    │
│    ├──► Variants (ecom_products_variants)                              │
│    │       │                                                            │
│    │       ├──► Images (ecom_products_variants_images)                 │
│    │       │       └─ imageOrder for sorting                           │
│    │       │                                                            │
│    │       ├──► Videos (ecom_products_variants_videos)                 │
│    │       │       └─ videoOrder for sorting                           │
│    │       │                                                            │
│    │       ├──► Shipping Assignments (ecom_products_variants_shipping) │
│    │       │       └─ Junction to shipping methods                     │
│    │       │                                                            │
│    │       └──► Tags (ecom_products_variants_tags)                     │
│    │               └─ Junction to axis_tags (triggers)                 │
│    │                                                                    │
│    └──► Relationships in Model:                                        │
│        • hasMany('variants', 'ecomProductsId')                         │
│        • variants->hasMany('images', 'ecomVariantsId')                 │
│        • variants->belongsToMany('shipping')                           │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### 6.3 Order Creation Flow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    ORDER CREATION FLOW                                  │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Route: POST /ecom-orders-custom-add                                   │
│  Controller: OrdersCustomAddController@store                           │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  STEP 1: Product Selection                                      │   │
│  │  • getProducts() ──► List available products                    │   │
│  │  • getProductVariants() ──► Get variants for selected product   │   │
│  │  • getVariantDetails() ──► Get pricing, stock info              │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  STEP 2: Client Information                                     │   │
│  │  • checkClientPhone() ──► Check if existing client              │   │
│  │  • saveClient() ──► Create new client if needed                 │   │
│  │  • getClients() ──► List existing clients for selection         │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  STEP 3: Shipping Configuration                                 │   │
│  │  • getPhilippineProvinces() ──► Province list                   │   │
│  │  • getPhilippineMunicipalities() ──► Cities/towns               │   │
│  │  • calculateShipping() ──► Calculate shipping fee               │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  STEP 4: Order Finalization                                     │   │
│  │                                                                   │   │
│  │  Transaction Block:                                              │   │
│  │  1. Generate unique orderNumber                                  │   │
│  │  2. INSERT INTO ecom_orders (main order record)                 │   │
│  │  3. INSERT INTO ecom_orders_client (customer snapshot)          │   │
│  │  4. INSERT INTO ecom_orders_products (product snapshots)        │   │
│  │  5. INSERT INTO ecom_orders_shipping (address snapshot)         │   │
│  │  6. UPDATE variant stocksAvailable (decrement)                  │   │
│  │                                                                   │   │
│  │  Note: Product/variant data is SNAPSHOT, not referenced         │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### 6.4 Shipping Price Calculation

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    SHIPPING CALCULATION LOGIC                           │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Input: variant, province, quantity                                    │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  1. Get shipping methods assigned to variant                    │   │
│  │     via ecom_products_variants_shipping                         │   │
│  │                                                                   │   │
│  │  2. For each shipping method:                                   │   │
│  │     a. Check ecom_products_shipping_options                     │   │
│  │        WHERE provinceTarget = selected_province                 │   │
│  │                                                                   │   │
│  │     b. If province option exists:                               │   │
│  │        - Use shippingPrice from option                          │   │
│  │        - Check maxQuantity against order quantity               │   │
│  │                                                                   │   │
│  │     c. If no province option:                                   │   │
│  │        - Use defaultPrice from shipping method                  │   │
│  │        - Check defaultMaxQuantity                               │   │
│  │                                                                   │   │
│  │  3. Return available shipping options with prices               │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

---

## 7. anee.io Course Module Logic Flows (Ani-Senso code)

> **2026-12-14:** the Course admin pages were removed (with `/upload-image` and the old website, Tutorials, Email Layouts, AI Answers, Support copy, Member Media lists and Crop Breeds pages; see codebase-architect §10.3). §7.2 and §7.3 describe the removed `AniSensoCourseController` and are kept as history. The course tables and models stay: e-commerce products, trigger flows (enrolment) and `Api/AniSensoApiController` still use them. The old blog's posts were copied into anee.io's blog as drafts (database-architect §2.4).

### 7.1 Course Content Hierarchy

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    COURSE CONTENT HIERARCHY                             │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Course (as_courses)                                                   │
│    │                                                                    │
│    ├──► Chapters (as_courses_chapters)                                 │
│    │       │   └─ chapterOrder for drag-drop sorting                   │
│    │       │                                                            │
│    │       └──► Topics (as_courses_topics)                             │
│    │               │   └─ topicsOrder for sorting                      │
│    │               │                                                    │
│    │               └──► Resources (as_topics_resources)                │
│    │                       └─ resourcesOrder for sorting               │
│    │                                                                    │
│    └──► Access Tags (via axis_tags)                                    │
│            └─ For access control                                       │
│                                                                         │
│  Ordering Flow:                                                        │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  updateChapterOrder(Request $request)                           │   │
│  │  • Receives: chapters[{id, order}, ...]                         │   │
│  │  • Updates: chapterOrder for each chapter ID                    │   │
│  │  • Uses: Dragula.js on frontend for drag-drop                   │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### 7.2 Content CRUD Operations

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    ANI-SENSO CRUD PATTERNS                              │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  CREATE COURSE                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Route: POST /anisenso-courses                                  │   │
│  │                                                                   │   │
│  │  Validation:                                                     │   │
│  │  • courseName: required|string|max:255                          │   │
│  │  • courseSmallDescription: required|string|max:500              │   │
│  │  • courseBigDescription: required|string                        │   │
│  │  • courseImage: required|image|mimes:jpeg,png,jpg,gif|max:5120  │   │
│  │                                                                   │   │
│  │  Image Upload:                                                   │   │
│  │  • Move to: public/images/courses/                              │   │
│  │  • Filename: time()_uniqid().extension                          │   │
│  │                                                                   │   │
│  │  Insert with:                                                    │   │
│  │  • isActive = true                                              │   │
│  │  • deleteStatus = true                                          │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  ADD CHAPTER                                                           │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Route: POST /anisenso-courses-chapters                         │   │
│  │                                                                   │   │
│  │  Order Assignment:                                               │   │
│  │  $maxOrder = AsCourseChapter::where('asCoursesId', $courseId)   │   │
│  │              ->where('deleteStatus', 1)                         │   │
│  │              ->max('chapterOrder') ?? 0;                        │   │
│  │  $chapter->chapterOrder = $maxOrder + 1;                        │   │
│  │                                                                   │   │
│  │  Insert with: deleteStatus = 1 (integer!)                       │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  SOFT DELETE DIFFERENCES                                               │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Courses:                                                        │   │
│  │  • deleteStatus = false (boolean as string in some cases)       │   │
│  │                                                                   │   │
│  │  Chapters/Topics:                                               │   │
│  │  • deleteStatus = 0 (integer)                                   │   │
│  │                                                                   │   │
│  │  INCONSISTENCY WARNING: Active checks vary:                     │   │
│  │  • Courses: ->where('deleteStatus', true)                       │   │
│  │  • Chapters: ->where('deleteStatus', 1)                         │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### 7.3 File Upload Flows

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    FILE UPLOAD HANDLING                                 │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  COURSE/CHAPTER IMAGES                                                 │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Storage: public/images/courses/ or public/images/chapters/     │   │
│  │  Naming: time() . '_' . uniqid() . '.' . extension             │   │
│  │  Max Size: 5120KB (5MB)                                         │   │
│  │  Types: jpeg, png, jpg, gif                                     │   │
│  │                                                                   │   │
│  │  On Update:                                                      │   │
│  │  • Check if old file exists                                     │   │
│  │  • unlink(public_path($oldPath))                                │   │
│  │  • Upload new file                                              │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  TOPIC RESOURCES                                                       │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Route: POST /anisenso-courses-topics-resources-upload          │   │
│  │  Storage: public/uploads/resources/                             │   │
│  │  Max Size: 51200KB (50MB)                                       │   │
│  │  Types: pdf, doc, docx, xls, xlsx, ppt, pptx, zip, rar         │   │
│  │                                                                   │   │
│  │  Database: as_topics_resources                                  │   │
│  │  • asTopicsId (FK)                                              │   │
│  │  • fileName (original name)                                     │   │
│  │  • fileUrl (storage path)                                       │   │
│  │  • resourcesOrder (for sorting)                                 │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  TINYMCE IMAGE UPLOADS                                                 │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Route: POST /upload-image                                      │   │
│  │  Storage: public/images/topics/                                 │   │
│  │  Max Size: 10240KB (10MB)                                       │   │
│  │  Types: jpeg, png, jpg, gif                                     │   │
│  │                                                                   │   │
│  │  Response Format (for TinyMCE):                                 │   │
│  │  { "location": "https://domain.com/images/topics/xxx.jpg" }    │   │
│  │                                                                   │   │
│  │  Also saves to: as_image_library table                          │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

---

## 8. Income Logger Flow (removed)

The crypto Income Logger (`/crypto-income-logger`, `CryptoIncomeLoggerController`, `IncomeLogger` model) was removed with the Crypto Checker on 2026-12-15; the `income_logger` table was kept with its data and nothing reads it.

---

## 8b. Games Module Flow (Salpakan Tactics!)

```
┌─────────────────────────────────────────────────────────────────────────┐
│     games:sync salpakan  (every 15 min; Settings > Sync now = 25 s)     │
├─────────────────────────────────────────────────────────────────────────┤
│  SalpakanSyncService::run($only, $seconds, $by)  — cache lock, so two   │
│  runs never overlap; every step's outcome → games_sync_states           │
│                                                                         │
│  1 players   from resumeCursor, else cursor − 120 s overlap; after each │
│              page: upsert (by gameKey+remotePlayerId), cursor = newest  │
│              updated_at, restart at page 1 from there (a row changed    │
│              mid-run moves to the end instead of shifting a row past a  │
│              page); a page of identical updated_at steps to page+1.     │
│              Email or opt-out changed → acumbamailStatus back to pending│
│  2 activity  since = min(cursor, yesterday UTC); pages walked, resume   │
│              page kept; finished → cursor = yesterday (today still grows)│
│  3 orders    like players (bulk upsert, ecom* columns untouched), then  │
│              players' purchasesCount / totalSpentCents recomputed       │
│  4 ecom      GameEcomOrderLogger: completed/refunded & not test & not   │
│              yet logged → ecom order SAL-{order_id}; logged & status    │
│              moved (ecomStatus ≠ orderStatus) → follow it               │
│  5 acumbamail pending (+ failed under max_attempts), 100 per run:       │
│              opted out & on list → unsubscribe; no email / @steam.invalid│
│              / opted out / invalid → skipped; else addSubscriber once   │
│  6 analytics GET /analytics → games_settings.analytics (no secrets)     │
│                                                                         │
│  401 from the game server → remaining game-server steps "Not tried";    │
│  any other failure is recorded and the next step still runs. The       │
│  command always exits 0; errors are logged with a [Games] prefix.       │
└─────────────────────────────────────────────────────────────────────────┘
```

**/ecom-orders mapping (GameEcomOrderLogger)**: game `completed` → `complete`, `refunded` → `refunded` (plus a processed full `ecom_refund_requests`/`ecom_refund_items`, so the Sales Report and Dashboard net it out like a refund made in /ecom-refunds), `cancelled` → `cancelled`. Pending orders are not logged until they complete; orders cancelled before completing and store test purchases are never logged. Amount in pesos: price × the rate on Settings (else `SALPAKAN_USD_TO_PHP_RATE`, 58); the original price and rate go in `orderNotes`; a currency with no rate (not USD/PHP) is kept back with `games_orders.ecomError` and retried each sync. Customer = the player (username as first name, real email only), no shipping, `paymentMethod` online_payment, handled by "System" (`usersId` 0), store "Salpakan Tactics!" (made in `ecom_product_stores` the first time). Idempotent: the order number is unique in `ecom_orders`.

**Analytics codes (Settings)**: validated in AXIS (G-…, GTM-…, AW-…, digits for Meta), then `PUT /analytics`; the game's answer is stored as the local copy with `analyticsPushStatus` accepted / rejected (422, field errors shown) / failed (401, unreachable). Secrets are sent only when typed (or "" when "remove" is ticked) and are never stored in AXIS.

**Pages** (`App\Http\Controllers\Games\Salpakan*Controller`, read-only over `games_*`): Players (filters: search, sign-up method, country, platform, inactive N days, purchases, marketing, registered/active date ranges; CSV), player page (profile, activity chart + table by day, orders), Usage History (per player per day), Inactive Players (7/14/30/60+ days, "reachable" = real email and not opted out; CSV), Sales & Orders (filters, totals per currency, CSV, link to /ecom-orders), Reports (sales by day/week/month, store, category, top items; usage sign-ups, DAU/WAU/MAU, matches, platforms; location by country → region/city; ApexCharts), Settings.

---

## 8c. Streamr Module Flow

Streamr is a separate app with its own database. Every call between it and AXIS carries `Authorization: Bearer {secret}`, `X-Streamr-Timestamp` (±300 s) and `X-Streamr-Signature` = hex HMAC-SHA256(secret, `"{timestamp}.{canonical}"`) — `App\Services\Streamr\StreamrSignature`, the twin of Streamr's own class.

```
┌─────────────────────────────────────────────────────────────────────────┐
│ A purchase (Streamr → AXIS)                                             │
│  Streamr reads the receipt with its AI, then POST /api/streamr/v1/orders│
│  (payload + receipt) → StreamrOrderWriter, one transaction:             │
│    store "Streamr" (made once), CRM client, ecom_orders (pending),      │
│    ecom_order_items, ecom_order_payments (pending, AI lines in the      │
│    notes, picture = /streamr-proofs?order=&n=), proof bytes, audit rows │
│    auto-approved by Streamr → payment verified + invoice, order         │
│    verified + complete (query-builder updates: no doorbell back)        │
│  Same uuid again → the same answer (duplicate: true); a re-upload after │
│  a rejection → POST /orders/{number}/proofs (≤ 3); a re-read →          │
│  POST /orders/{number}/ai-check.                                        │
├─────────────────────────────────────────────────────────────────────────┤
│ A decision (AXIS → Streamr)                                             │
│  An admin verifies/rejects (Streamr > Payment reviews or /ecom-orders — │
│  the same OrdersController code), sets a status, refunds, reverts…      │
│  → $order->save() → StreamrEcomOrderObserver (STR- orders only) →       │
│  after the response a signed POST {STREAMR_APP_URL}/api/mother/orders/  │
│  changed → Streamr re-reads GET /api/streamr/v1/orders/{number} and     │
│  applies the plan/credits. Lost doorbell: Streamr's 5-minute sync.      │
├─────────────────────────────────────────────────────────────────────────┤
│ Clients: Streamr pushes PUT /clients/{id} snapshots (newest wins). An   │
│ action on Streamr > Clients is POSTed to /api/mother/clients/{id}/      │
│ actions at once (15 s); Streamr applies it and returns the fresh        │
│ snapshot. Logged in streamr_client_actions (Retry on failure).          │
├─────────────────────────────────────────────────────────────────────────┤
│ Support: Streamr pushes tickets/messages/status changes; a reply or     │
│ close/reopen here is stored (origin mother), rung to Streamr after the  │
│ response, and also served by GET /support/updates?since={last id}.     │
└─────────────────────────────────────────────────────────────────────────┘
```

**Rules**: the store name "Streamr" (`STREAMR_STORE_NAME`) is the match key of the items — never rename it. Nothing about a Streamr client, plan or credit is decided in AXIS; Streamr applies everything and sends its own emails (no trigger flows for the Streamr store). Receipts are kept as DB blobs and streamed only to signed-in admins. With `STREAMR_API_TOKEN` empty the API answers 503 and nothing is sent.

---

## 8d. Studio Module Flow (2026-11-29)

```
┌─────────────────────────────────────────────────────────────────────────┐
│ In: record (/studio-record: camera / screen / screen+camera drawn onto a │
│ canvas of the preset size, MediaRecorder, then Mediabunny Conversion →  │
│ MP4), upload, AI (StudioAi), free music (StudioMusic → Openverse,       │
│ StudioIncompetech → Kevin MacLeod; Studio.Beats writes music in the     │
│ browser: studio-music.js)                                               │
│  Every file: POST /studio-upload-start → chunks (5 MiB raw bodies, index │
│  in the query; S3 multipart part per chunk on the bucket, appended file │
│  locally; a repeated index is acknowledged, out of order refused) →     │
│  /studio-upload-finish (size, duration, thumbnail data URL) → ready.    │
├─────────────────────────────────────────────────────────────────────────┤
│ Edit: everything in the browser (public/studio-app/js). The timeline JSON is │
│ autosaved (2.5 s debounce) to /studio-editor-save. Preview = one        │
│ <video>/<audio> per clip, sound through WebAudio gains; frames drawn by │
│ Studio.R.renderFrame. Export = the SAME renderFrame per frame, clips    │
│ decoded by Mediabunny CanvasSink at exact source times, sound mixed in  │
│ an OfflineAudioContext, H.264 + AAC MP4 (WebCodecs; AAC falls back to   │
│ the vendored WASM encoder) → uploaded as source=export (+ music credits)│
├─────────────────────────────────────────────────────────────────────────┤
│ AI: /studio-ai-start makes a queued job + a "generating" media row; the │
│ page fires /studio-ai-run (runs it in that request) and polls           │
│ /studio-ai-status. studio:run --ai picks up jobs the page never ran     │
│ (queued > 90 s) and re-queues runs that died (running > 20 min, once).  │
│ Pictures: OpenAI GPT Image 2.x (size = frame shape, long side 2048,     │
│ multiples of 16) or Gemini image models (aspectRatio, imageSize 2K).    │
│ Video: Gemini Omni Flash, POST /v1beta/interactions (synchronous, up to │
│ minutes), video inline or files/<id> → download. Sora + Veo are gone.   │
├─────────────────────────────────────────────────────────────────────────┤
│ Schedule: /studio-scheduler-save validates each account (media kind,    │
│ caption length, duration, IG JPEG only, TikTok privacy + music consent, │
│ YouTube title, and a time before the sign-in ends: signInEndsAt() =     │
│ the refresh token's end, else the access token's (LinkedIn's 60 days))  │
│ → post + one target per account (scheduledAt copied).                  │
│ studio:run (every minute, background): StudioPublisher::recoverStuck,   │
│ publishDue (claim scheduled→publishing with one conditional update →    │
│ platform publish → published, or processing + nextCheckAt), and         │
│ checkProcessing (IG container, FB reel, TikTok status, LinkedIn video,  │
│ X media). Errors: RuntimeException code 1 = retry (≤ 3, backoff),       │
│ code 2 = token refused → account expired. "Post now" also runs          │
│ publishDue in app()->terminating() after the answer is sent. Laravel    │
│ Cloud's Scheduler toggle (App cluster) runs schedule:run every minute   │
│ and wakes a sleeping environment for it; claims are atomic, so several  │
│ replicas running studio:run never post twice. StudioAutomationTest     │
│ drives the whole chain: save → studio:run each minute → 6 platforms.    │
├─────────────────────────────────────────────────────────────────────────┤
│ Connect: /studio-oauth-start?app=&brand= (state + PKCE verifier for X   │
│ in session 'studio_oauth') → the platform → /studio-oauth-callback (one │
│ redirect URI for every platform) → connect() candidates → saveAccount.  │
│ Meta returns every Page + its IG account: the list is put ENCRYPTED in  │
│ session 'studio_meta_pick' and the admin ticks the brand's own (#pick). │
└─────────────────────────────────────────────────────────────────────────┘
```

**Platform rules worth remembering** (verified 2026-11-29): Meta Graph v27.0, IG Reels and FB Reels uploaded to rupload.facebook.com (no public URL needed; FB regular video / photos and IG photos pull `StudioMedia::publicUrl()`, a 6-hour signed `/studio-public/{id}/{name}`), FB Reels 3–90 s and 30 a day; TikTok access tokens 2 h, refresh tokens rotate, unaudited apps post SELF_ONLY only, creator_info must be shown before posting (`/studio-scheduler-tiktok`); YouTube refresh tokens of a "Testing" consent screen die after 7 days, 100 uploads/day, privacyStatus always sent; LinkedIn member tokens 60 days, no refresh; X is pay-per-use (~$0.015 a post), PKCE.

**Exports** (2026-12-10): every upload with `source=export` (editor videos and frames, designer photos, reels, the Post library's drawn photos) is listed on Studio > Exports (`StudioExportsController`): where it was made (library file → project kind → none), its company (project → library post → newest post), and its state from the `studio_posts` that use it (scheduled / posted / did not go out / not scheduled yet). Each one downloads (`studio-media-file&download=1`) or goes to `/studio-scheduler?media=&brand=` on its own; `/studio-scheduler?post=` opens one post. Both auto-opens run after the Scheduler's whole script (a `setTimeout(0)`): called inline, the composer read a `let` declared further down and the page broke.

**Media library** (2026-12-10): Studio > Media library lists every file with where it is used (`StudioMediaUses`: projects and designs, posts by status, the Post library; Meet's recordings no longer count since Meet was removed on 2026-12-14). "Not used" = no needed use; the latest export of a project and a post that already went out do not count. Deleting puts a file in "Recently deleted" for 30 days (Put back / Delete forever); a file that a post on its way uses cannot be deleted (also refused by the Create page's delete). `studio:media-purge` (daily 03:40) removes the bytes of files deleted over 30 days ago, unless a blocking use or another live row sharing the same path keeps them, and marks the row `meta.purgedAt` (the row stays for history).

**Flows > Reports** (2026-12-15): the second tab of Studio > Flows (`?tab=reports`). The first time it opens, `studio-flows-report.js` calls GET `/studio-flows-report?days=&brand=&platform=` (`StudioFlowsReportController::data`); a filter change calls it again (no page reload) and rewrites the address. The answer comes from aggregate queries, each GROUP BY day (Manila wall time, `DATE()`), place and company, scoped to the admin and with deleted rows left out:
```
studio_post_targets ⋈ studio_posts (p.usersId, both active)  published → DATE(publishedAt) │ failed → DATE(updated_at)
studio_group_shares ⟕ studio_fb_groups (usersId, group not deleted)  company = COALESCE(gs.brandId, g.brandId)
     published → COALESCE(publishedAt, sharedAt) │ failed → updated_at │ pending / declined → sharedAt   (place "group")
studio_profile_shares (usersId)  shared → sharedAt │ failed → updated_at                                  (place "profile")
studio_link_clicks ⋈ studio_links (l.usersId, active) ⟕ studio_posts (none or active), isBot = 0
     company = COALESCE(post's brand, link's brand), place = l.channel; + SUM(isUnique), by hour, by postId, by groupId
studio_account_stats (the companies' shared accounts)  the last read before the range + the reads in it,
     carried forward per account → followers gained per company (or per page when a company is picked);
     views / engagements by insightsDate
```
Range: `from = today − (days − 1)`; "All" (0) starts at the first result of any of those (≤ 365 days, ≥ 7); past 90 days the buckets are Monday weeks. The page draws: the KPI tiles (a tile = the sum of its chart), what went out each day (stacked per place in the fixed order facebook, group, profile, instagram, youtube, tiktok, linkedin, fbprofile, then pinterest, reddit, linkedin_page, x folded into "Other"), clicks each day, followers gained, clicks by hour, went out vs failed and clicks per place and per company, top 10 posts and groups + "Other", clicks by kind of post (from the post's media: video / photo / several photos / words only).

**Group ranking** (2026-12-15, `StudioGroupRank`; details in codebase-architect §10.8): which Facebook groups get each day's shares first.
```
a share's result ── gs/gc/pm-g report, queue "done" ──► StudioGroupRank::afterResult(uid) ─► recompute(uid)
  published = live │ declined │ published + gone (removedAt) │ pending > 7 days │ failed cannot_post  = blocked
  pending < 7 days = waiting (not counted yet) │ other failures = not counted
recompute (also ensureFresh: rows > 60 min old, in planFor and /studio-groups-data; studio:run hourly)
  per group (pooled by company + fbKey, since the owner's reset), each result weighted w = 0.5^(days/30):
    p = (Σw live + 2) / (Σw live + Σw blocked + 3)
    I = (Σw·e + 2μ) / (Σw + 2)   e = reactions + comments + shares + link clicks of a measured live share
    μ = (others' Σw·e + 3) / (others' Σw + 3)   (the company's other groups, or every company's when < 3 measured)
    score = p × (1 + I)
  standing: rested (until restedUntil) │ testing (< 3 results since the last rest) │ low (≥ 3 measured, avg < 1)
            │ top (p ≥ 0.5) │ mixed
  auto mode: last 3 results blocked, or < 25 % live after ≥ 6 ──► rested 30 days, planned shares skipped
planFor(uid) ── groups that can take a share now ──► order(open, room, groupsExplorePct, named)
  always (by score) → proven (top/mixed) by score for room − E − always → E groups being tested
  (Thompson draw, best first; E = room × pct, fraction rounded up at random) → the rest → low
  never and rested left out (a rested group named by the composer stays); composer-named first;
  daily limit, 7-day gap per group, minutes between shares and hours unchanged
owner: rank_always │ rank_never │ rank_auto │ rank_reset  (POST /studio-groups-action)
```

**Group campaigns** (2026-12-16, `StudioGroupCampaigns`; details in codebase-architect §10.8): one company's Page posts shared more often into a few groups; the regular group sharing is off while one is on.
```
start (draft|paused, none other on, end day not passed)
  ├─ regular planned shares (writing|review|ready) ──► skipped, errorCode campaign_held
  └─ planFor now
studio:run ─► StudioGroupShares::run = plan() [skips admins with one on] + StudioGroupCampaigns::run()
  endDue (endsAt ≤ now ─► end) ─► planFor each running campaign (paired admins)
planFor: inside hours │ room = dailyMax − today's non-skipped − older waiting
  groups = pick: ticked & blocked()==null │ auto: best autoCount by tier, score (ensureFresh first)
           sorted by lastSharedAt (never first), score
  posts  = newest: Page posts of postDays (not "No groups") │ pick: targetIds in order
  each group: not shared since dayStart − (gapDays − 1) days, a post it has not had
             (held shares don't count) ─► share {campaignId, status writing, dueAt = slot}
while on: live() = regular false, enabled true, campaign dailyMax/gapDays
  shareTask/act: campaignHold ─► a regular share is skipped/refused; a campaign share goes only while running
pause / end / edit ─► its planned shares skipped (campaign_held); end ─► the regular sharing is back
```

**Swipe file** (2026-12-16, `StudioSwipes`; details in codebase-architect §10.8): a Save button on posts on nine sites (the "DS AXIS Swipe File" Chrome extension) keeps the post with a picture of it in a category; Studio > Swipe file shows them and turns one into an AI-maker brief.
```
hover a post ─► content.js site adapter post(el) ─► round Save button ─► check {urls} (tick: saved · category)
press ─► check now if no tick yet ─► panel: category chips / + New (POST categories) / note
Save ─► read(post): url, author, words ("See more"), picture, date, counts
      ─► scroll the post's top into view, hide the UI ─► worker captureVisibleTab ─► crop to the post (≤1080 wide JPEG)
      ─► POST /api/studio-swipe/v1/save (Bearer sws_…, multipart)
server save(): cleanUrl ─► keyOf ─► one row per post (update: new non-empty fields win, note only if sent, old shot deleted)
right-click menu / Alt+Shift+S / popup ─► same panel (page, link, picture, picked words on any site)
Studio > Swipe file ─► filter / move / note / remove ─► "Make a post like this" ─► /studio-make?swipe=id (brief(): "inspired by ... do not copy it")
```

**Reddit posts through the Sharer extension** (1.7.0, 2026-12-15; details in codebase-architect §10.8 "Reddit on www.reddit.com"). Reddit closed old.reddit.com, where 1.4–1.6 posted (sign-in only from about July 2026, then only for accounts that used it in the six months before; the user's account got "forbidden (reddit.com)" three times), so every Reddit post now goes on www.reddit.com and waits for extension `REDDIT_AGENT` 1.7.0.
```
StudioExtensionPosts::dueTask ── agentVersion < 1.7.0 ──► held: "version 1.7.0 is needed to post to r/x (Reddit closed old.reddit.com ...)"
   └─ task rp-<id>: url = www.reddit.com/r/<sub>/submit/?type=TEXT|IMAGE  (u_<name>: /user/<name>/submit/)
                    fallbackUrl = old.reddit.com/r/<sub>/submit[?selftext=true]  (null for a gallery)
background.js redditStep ──► reddit.js on the www tab:
   account: /api/me.json → /user/me/ (moves to /user/<name>/ or sign-in) → #login-button   wrong/none → stop
   again: /user/<name>/submitted.json → else /user/<name>/submitted/ (shreddit-post attributes)   found → done
   Text / Images & Video tab → title → words (Switch to Markdown → textarea, else paste into the rich box)
   → pictures (the page's own file input; gallery = multiple) → flair → Post when on ──"pressed" (+bodyInPost)
   answers: new post page → posted │ toast/alert words → refusal(): rate_limited (retryMinutes) │ not_allowed │
            flair_required │ text_off │ images_off │ no_subreddit │ needs_you (human check, post check) │ reddit_refused
            no answer → the account's posts (15 min) → posted, else unsure
   no_form / no_file_input before any press, fallbackUrl, old.reddit not marked closed in the last 30 days:
      navigate once to old.reddit ── "forbidden" / its sign-in / www's sign-in → old_closed ──► the www words +
      "(old.reddit.com, tried instead, is closed to this account too.)", oldRedditClosed = now (30 days)
      ── its form works → 1.4.0's steps there │ its form fails too → the www words + a note        (never a loop)
   posted, words not in the post (bodyInPost false) → the new post's www page: comment-body-header
      comment-composer-host → Markdown → Comment (a failed comment never fails the post: commentError)
StudioExtensionPosts::report → reportOk (link normalised to www) │ reportFail (safe codes retried ≤ 3, "Tried N times. " +
   the extension's words when they already say Retry; the rest fail at once with what to do)
```

### 8d+. Studio Post library (2026-12-07)

```
Ready-made JSON (database/data/studio-library/<brandKey>/batch-NN.json, celebrations-N.json)
   │  each visit to a company (studio-posts-data → syncStarter, lock; new ones only, deleted never back)
   │  or "Add them to the library" (POST studio-posts-starter)
   │  files rewritten? (stamp changed) → refreshStarter: untouched words/captions (md5 matches an earlier
   │  version in studio-library-history/<brandKey>.json) take the new text; designed posts keep their words,
   │  scheduled files their captions
   ▼
StudioPostLibrary::loadStarter ── studio_library_posts (seedKey, template by pillar, occasion for PH celebrations)
   │                               + studio_library_files (facebook, instagram, linkedin, x + captions)
   ▼
photo.status pending ── fetchPhotos (page: studio-posts-photos; cron: studio:run --ai)
   │   allowed https host → download → GD normalise → studio_media (source stock, credit) → photoMediaId
   │   500/timeout: retry after 5/10 min (3 tries); 429/503: all copies pause (Retry-After, 1-30 min; no try used)
   │   404/host not allowed: failed (pick another photo)
   ▼
Post page: words / captions / thinking / sources edited (studio-posts-save); previews drawn by D.libDoc
   │   "Edit design" → studio-posts-action design → studio_projects (kind design) linked to the file
   ▼
Schedule: per ticked file → render JPEG → Studio.upload (source export) → studio-scheduler-save
   (one Scheduler post per file, its accounts as targets, caption + CC BY credit) → action scheduled
   (files remember mediaId, lastPostId; post timesScheduled++) → the normal publish flow (8d)
```
Pillars are shared (add / rename; delete only when no posts use them). Deleting a post soft-deletes it; its design projects stay in the Studio.

## 8e. Meet Module Flow (removed)

Meet was removed on 2026-12-14; its meet_* tables were kept with their data. Its recordings stay in the Studio library as ordinary files (source `meet`); video meetings are Meetly's job now (codebase-architect §10.10).

## 8f. Lead Finder Flows (2026-12-14; the Email Flow folded in 2026-12-15)

Per-lead if/else email flows (codebase-architect §10.11, tables database-architect §2.5g). Flows are the only Lead Finder sender: the old Email Flow sequence (and its sender in `outreach:process-queue`) became the flow "Email Flow". Code: `app/Modules/OutreachEngine/Services/Flows/*`.

```text
outreach:flows (every minute)  → FlowEngine::tick(userId)
   advance due runs (nextAt <= now): walk steps until one has to wait (MAX_HOPS 25 a tick, MAX_STEPS_PER_RUN 300)
     send      → a draft (template / text / AI-written), status ready, never sent here
     send with a template switched off in Templates → skipped (event "skipped"), on to the next step;
                 at Email 1 (sentCount 0) → needs_you
     wait      → nextAt = nodeEnteredAt + N (weekdays only / sending hours if ticked)
     wait_reply→ waitUntil = nodeEnteredAt + N; a reply moves it down "Replied", the time running out down "No reply"
     decision  → FlowAi::decide(reply, instruction, choices) → {branch, reason, optOut}; 3 failures → run "needs_you"
     ai_reply  → FlowAi::reply → draft "approval" (review page) or "ready" after a random delay (delayMin..delayMax)
     mark      → interest / flowStage / notice;  end / goto → done / jump
   enrol (only when automatic sending is on): an ON flow whose Start has newLeads and whose Email 1 template
     is switched on lets in never-emailed uncontacted / queued leads (queued first), at most PIPELINE (3)
     waiting for a first email at a time
outreach:process-queue (every minute) → window check → no ON flow: nothing → FlowSender sends ONE ready draft
   (sending hours, daily cap, slow start, throttle, suppression, unsubscribe link, bounces all as before;
    per lead: 30 min gap, 3 a day; reply > follow-up > first; a lead marked "replied" with no reply
    event in its run is stopped; an email to the lead with no flowRunId (an old release in the minute of
    the deploy): same template → adopted as this step, else → needs_you, never sent twice)
IMAP reader → InboundProcessor::ingest → FlowEngine::onInbound(lead, row, reply|bounce|unsubscribe)
```

**What "sent" and "opened" count** (2026-12-21): a flow's "sent" = `outreach_email_logs` with status sent or bounced and a `sentAt`, the same on the Flows list, the flow's page and the sent list. "Opened" = status sent with `openedAt`. A test send is outside the counting: it writes no log row, so the daily limit and the slow start never see it, and its unsubscribe link and tracker picture carry an id no log has.

**Safety rules (always, whatever the flow says)**: a reply that asks to stop (`FlowText::looksLikeOptOut`, checked before any AI) or that the AI marks `optOut` → address suppressed, lead unsubscribed, run stopped, waiting drafts cancelled. Bounces stop the run. One live run per lead (unique `activeLeadId`); a lead enters flows once. A reply that lands at a step that is not waiting for one follows the flow's rule: `stop` (default: cancel drafts, notify, stop) or `goto` a step. AI replies wait for the owner's OK unless the step says "send on its own". AI calls go through `LlmService` (spend limits; no temperature for Claude); when the AI spend cap is hit the step retries in 30 min. Draft claim (`ready → sending`) and a per-run cache lock stop double sends.

**The old Email Flow, moved (migration 160020, `EmailFlowConversion`)**: each account's switched-on templates in send order became the flow "Email Flow": Send T1 → Wait for a reply (T2.waitDays) → Send T2 → … → Wait for a reply (noReplyAfterDays) → End, weekdays not skipped, ON when sending was on. Each lead the old sequence emailed (k sent / bounced emails) carries on after its k-th Send, its wait counted from its last email, so the next email goes when the old sequence would have sent it (overdue → at once), as "Re: first subject" in the same thread (its old logs joined the run). Replied → done; unsubscribed / bounced / failed / do-not-email → stopped. Same rules as before: stop on reply / bounce / unsubscribe, a status set by hand on the Leads page stops the run (`LeadsController::stopFlowFor`), Settings decide whether only checked emails get mail. Not kept: the old "failed after 3 failures in a row" status (a flow draft goes to needs_you after its tries).

**Controls**: Flows page = sending switch (needs SMTP; says when no flow is on), sent today / cap, slow start, hours, pipeline with the Reoon check, spam check (Email 1 of the ON flow: its template, or its written subject / body), activity. Settings = hours, days, cap, delays, slow start, the email check. Flow Start = let new leads in, only checked emails, kinds of business, searches, a day. Send step = template / written / AI, thread, "Edit this template". Saving a flow that removes steps leads are on asks first (409), then stops those runs. Switching a flow on checks SMTP, a valid graph and (if it uses AI) the AI key.

**Reports tab (2026-12-15, `FlowReport`, GET `/outreach-ai-flows-report?range=7|30|90|all&flowId=`)**: aggregate queries for the signed-in account (`usersId`), deleted rows left out, days in Asia/Manila. Where each number comes from:
- **Emails sent** = `outreach_email_logs` with status sent or bounced, `sentAt` in the range, the lead active (a deleted lead takes its emails out); one flow = its `flowId`. **Businesses emailed** = the distinct leads of those emails (the cohort for the rates).
- **Replies / unsubscribes** = leads of that cohort whose status is replied / unsubscribed, dated by their first inbound non-bounce `receivedAt` (else `repliedAt`, else `updated_at`) / the suppression date (else `updated_at`). Reply and unsubscribe rates are out of the businesses emailed; the bounce rate is out of the emails sent; **delivered** = sent − bounced. Bounces are dated by the day the email went.
- **Daily limit** (the dashed line, all flows only) = today's settings for each day: no line on non-sending days, `dailySendCap` (at most 50), or the slow start (`startCap + inc × days since warmupStartedOn`, at least 1) when lower; summed per week.
- **Stages** = leads created in the range (one flow: its runs started in the range, without the first three stages): has an email, checked safe, went into a flow, Email 1 sent, a follow-up sent, replied (each an `EXISTS`, summed in one query).
- **Each email step**: all flows group by the step's place in the flow's main sends (Email 1, Follow-up N), the AI's answers to replies, and other emails; one flow by its own steps (Email 1 named by its template / subject). A reply counts for the last email before it (reply drafts left out).
- **Side by side**: per flow (emails sent before Flows existed are "Emails from before Flows"; deleted flows say so), per kind of business (`aiCategory`, else Google's `category` made readable, merged case-blind) and per place (city, else province): the 10 most emailed, ranked by reply rate.
- **Email check** = leads checked in the range (`verifiedAt`), grouped safe (safe / valid), catch-all, role address, unknown, invalid (invalid / disabled), other risky (disposable / spamtrap / inbox full). **Spam checks** = finished seed tests (done / failed) sent in the range, the last 12, inbox / spam / not found / could not check (account-wide; none for one flow). **Replies by hour** = first replies with an inbox time (replies marked by hand have none).
- **Range**: 7 / 30 / 90 days end today; All runs from the first lead or email (at most 730 days, at least 7). Past 90 days the buckets are weeks starting Monday.

## 8f+. Lead Finder companies, mailboxes, hand-over and the Inbox (2026-12-16)

Code: codebase-architect §10.11b; tables: database-architect §2.5h.

```text
a new search (OutreachBatch created) → CompanyTagger::autoTag: every company whose rule matches (words in the business type, or all)
flow → companyId → Mailboxes::forFlow → Mailbox main | c{id}  (company in main mode / no company → main)
outreach:flows enrol → per mailbox: its cap, slow start, PIPELINE; a Start with companyBatches lets in only leads whose search is tagged to the flow's company
outreach:process-queue → FlowSender → the draft's flow mailbox: OutreachDecisionService(settings, mailboxKey) (cap, slow start, throttle per mailbox; days, hours, switch, delays account-wide)
                         → SmtpMailerService over MailboxSettings (that mailbox's From / SMTP) → log.mailbox = key
outreach:fetch-replies → every mailbox with IMAP set → InboundProcessor(mailbox) → row.mailbox = key → FlowEngine::onInbound
   reply into another mailbox than the live run's flow → a conversation in the mailbox it came into (source reply); the run is not moved by it,
                                                          except a "please stop" (FlowText::looksLikeOptOut): the live run of ANY company stops, address suppressed
   reply and no live run takes it                       → a conversation (source reply); a "please stop" still suppresses the address
Hand over to me step → Conversations::open(source handoff, flowId, runId, note) → run DONE, currentKind handoff (+ notify / email me / interest as set)
Draft "Don't send" in Review → conversation (source skip)
Inbox Move → FlowEngine::moveLead(lead, target, conversation)
   refused: lead deleted / no valid email; do-not-email (unsubscribed, bounced, suppressed); target invalid; target mailbox SMTP not set; lead already ran the target flow
   else: a live run is stopped ("Moved to ..."), a new run starts at the target's Start (entry moved, movedFromRunId), conversation → moved
   the moved run's first email skips FlowSender's "they replied" / "already emailed" stops, and goes out at the target mailbox's slow pace
Inbox reply → that conversation's mailbox, threaded (Re:, In-Reply-To / References), outside the automated cap; a new reply from them re-opens a done / moved conversation
```

**Why**: each company sends from its own address and warms it from low to high on its own; a lead one company loses can be offered to another company's flow without the first mailbox's history counting against it. Nothing is sent from the Inbox automatically.

## 8g. LinkedIn Flows + my follower count (2026-12-14; Campaigns and Engage moved into Flows 2026-12-15)

Per-person if/else flows on LinkedIn, drawn with the same shared builder as 8f (codebase-architect §10.7 "Flows", tables database-architect §2.5d). Code: `app/Services/Linkedin/Flows/*`, `app/Services/Linkedin/LinkedinMyStats.php`.

```text
linkedin:run (every minute) → LinkedinFlowEngine::tick()   (only when a flow is ON; flows are OFF by default)
   settleLost: a step handed out with no word back for 60 min → write = "unknown" (never again), read = tried again
   enrol each ON flow's Start: campaign people (new / connected / both), my connections, people who commented on my posts;
         words to match; at most N a day; never someone live in another flow or already in this one (activeKey unique)
   move due runs (nextAt <= now), MAX_HOPS 25 a tick, MAX_VISITS 300 a run:
     view_profile / follow / like_post / comment_post / connect / message / ai_reply / reply_comment
                 → one linkedin_flow_actions row per visit (visitKey unique), status approval (AI text, waits for my OK)
                   or ready; the person waits at the step until LinkedinFlowResults settles it
     like / comment on their post → find_post first (fetch_profile_posts, again daily while the step's "wait for a
                   post" days last); no recent post by then → moves on
     message / ai_reply → skipped when they wrote meanwhile (replyPending) or are not connected;
                   WAIT while Settings > Messages is off (messagesEnabled)
     wait / wait_accept (Accepted | Not accepted after N days, optional withdraw) / is_connected
     wait_reply (Replied | No reply after N) → decision: LinkedinFlowAi::decide(their messages, instruction, choices)
                   → {choice, reason}; "Anything else" when nothing fits; no AI key / failures → run needs_you
     check_comments / reply_comment / comment_answered (Engage replies, or the flow's own engage_replies check)
     notify (a notice + stage), end, goto
LinkedinPlanner::next() → read_my_stats (once a day) → … → LinkedinFlowPlanner (checks: check_replies all:true for people
   who got a flow message, check_connections when someone waits for an accept; writes: the ready actions, inside the
   active hours, daily plan, pauses and limits, + views 40 / follows 15 / likes 30 a day; 1.8.0 kinds only to extension 1.8.0+)
/report → LinkedinResults::apply → LinkedinFlowResults (payload flowActionId / flowReplies) → settle the action, log the
   same linkedin_activity rows as the campaigns (limits count flow steps), wake the person; their reply → onReply
```

**Safety rules**: never a write twice (`write_unknown`, no answer, timeout, extension errors on a write → status `unknown`, "most likely went out", not handed out again; the extension's own follow / like report `write_unknown` when they cannot tell). One live flow per person, campaigns / welcome messages / invite notes / Engage skip people live in a flow. A reply cancels every unsent message of that person (no nudge after they answered); a reply at a step that does not read replies follows the flow's `replyRule` (continue | stop | goto). AI steps wait for the admin's OK unless "send by itself"; AI texts in the admin's voice (`LinkedinAi::voiceText`), no temperature to Claude. Removing steps people are on asks first (409) and moves them on.

**Campaigns and Engage are flows (2026-12-15)** (codebase-architect §10.7 "Campaigns and Engage folded into Flows"). Sidebar: Dashboard, Flows, Prospects, Messages, Comments, Settings; the old pages redirect to `/linkedin-flows`.

```text
search flow (kind people, Start source "search")      = what a campaign was
   flow saved → LinkedinFlows::syncSearch → its linkedin_campaigns row (flowId): search fields, engageMode,
                engageWhileOff; status active only while the flow is on and still searching
   LinkedinPlanner search step fills that row's prospects (unchanged) → LinkedinFlowEngine enrols them just in time
                (SEARCH_AHEAD 5, or the day's connect requests) → connect → wait_accept → message → wait_reply → ...
   "Check who accepted": LinkedinPlanner::waiting() = prospects + live flow runs (no prospect) invited in the last
                60 days and not yet accepted; LinkedinFlowResults::connections() adds the flow people found accepted
comment flow (kind posts, LinkedinPostsFlow, one per admin) = what Engage was
   switch → engageEnabled; steps ↔ linkedin_settings.engage* (graph() / read() / apply())
   planner Engage steps unchanged: whose posts = search flows scopeCommentable (engageMode != off AND (flow on OR
                engageWhileOff)) at their stage, then my connections / feed; people live in any other flow are left
                to it (leftToFlows); 8-10 comments a day at the day plan's random times; replies under my comments
   pool-based: no per-person runs, so "one live flow per person" is untouched
Messages off → every message / ai_reply step waits (no text written, looked at again every 30 min);
   Messages on → LinkedinFlows::rewriteAiMessages: AI drafts rewritten, runs at message steps woken (nextAt = now)
LinkedinFlowConversion::run() (migration 2026_12_14_170200; linkedin:run again while needed(); flowsConvertedAt)
   campaign (not deleted) → search flow s1 c1 a1 m1 r1 m2 r2 (e1-e5), same texts / delays; on = active AND Outreach on;
                engageWhileOff = active AND Outreach off AND engageMode != off
   prospect: new → none (Start takes them; locked + leased invite task → c1) | invited → a1 | connected → m1
                (welcomeDraft → ready action) or done | messaged → r1 | followed_up → r2 | replied, withdrawn → done |
                skipped, failed → left | live in another flow → left there
   Engage settings → the comment flow (on if Engage was on); engagements and reply watches untouched
```

Never twice through the move: a person's run starts at the step after what was already sent (invites, messages and follow-ups are dated from the prospect's own times); someone whose campaign invite was leased at the move waits at the connect step until that lease ends. If the extension's report came in, the step moves on ("A connect request to them is already waiting."). If it was lost, the step sends one, as the campaigns would have, and the extension reads the relationship first (a pending request answers `already_invited`).

**Reports tab (2026-12-15)** (codebase-architect §10.7 "Reports tab"): read-only, nothing is stored.

```text
/linkedin-flows?tab=reports (or the Reports tab) → first open only: load ApexCharts + axis-charts
   → GET /linkedin-flow-reports-data?range&flow (each filter change; the previous request aborted)
   → LinkedinFlowReports(admin)->build(range, flow)
        range 7 | 30 | 90 | all (from the first day anything happened, max 730 days); else 30; > 90 days → weeks (Monday)
        scope all flows | one people flow | the comment flow (an unknown / deleted flow → all)
        per day (GROUP BY DATE, Manila): invites (runs.invitedAt), accepted (runs.connectedAt, invited), replies (runs.replyAt),
             messages (flow actions message / ai_reply done|unknown by doneAt + prospects messagedAt / followedUpAt before
             flowsConvertedAt), comments (activity post_commented), answered (engage replies replied, not like-only)
        tiles = the sums of those + people live now (+ waiting for me) + followers (linkedin_my_stats, change in range)
        rates per flow (cohorts): accepted / invited in range; replied / last messaged in range (sentCount > 0)
        steps (one flow): runs started in range → distinct (run, step) from enter / step events, plus each run's first
             step's ancestors (LinkedinFlowGraph::path; people the conversion placed part-way down); goto left out
        AI choices: branch events of decision steps; hours: HOUR(connectedAt / replyAt) per hour
   → tiles, line charts, stage bars, meters, hour columns; each card "Show as table"; empty → "No results yet" + hint
```

**My follower count** (`LinkedinMyStats`): due once a day inside the active hours (also with outreach and comments off), retried after 3 h when a read fails; the extension (1.8.0) reads LinkedIn's `networkinfo` API, else my own profile page; `store()` keeps settings + `linkedin_my_stats` (day row) + today's `studio_account_stats` row for every Studio `linkedin` account of the same admin; Studio's Page growth (`StudioAccountStats`) reads LinkedIn through `LinkedinMyStats::forStudio()` with a plain note when there is no number yet.

## 8h. Dashboard > Reports (2026-12-15)

The home page's Reports tab (`?tab=reports`): every business at a glance. `DashboardController::reportsData` → `App\Services\Dashboard\DashboardReports::cached($userId, $range, $fresh)` (cache key `dashboard-reports:v1:{admin}:{range}`, 5 minutes; `refresh=1` skips it) → `build($range)`.

```
range 7 | 30 | 90 | all (default 30). Days are Philippine days; "now" = Asia/Manila.
  7/30/90 → the last N days to today, and the N days before for "vs the N days before" (one query covers both)
  all     → from the first record of any business (orders, approved anee.io orders, members, players, Streamr/Meetly
            clients, Meetly payments, TouristGuidePh inquiries/accounts, my LinkedIn requests, Studio posts, Lead Finder
            emails), at most 730 days; no "change" lines
  over 90 days → summed into weeks starting Monday
tables  → one table list per connection (main + RgDb); a business whose table is missing, or whose query fails, gets
          ok=false ("Could not load this part", logged) and is left out of the totals with a note; the rest loads
```

**Money in (pesos only, nothing counted twice).** `ecom_orders` with `deleteStatus = 1` and `orderStatus` complete or refunded, `grandTotal` by `DATE(created_at)`, split by order number: `SAL-` → Games, `STR-` → Streamr, `ANI-` → anee.io (the old checkout), `MLY-` → ignored (Meetly is read from its own payments), anything else → E-commerce (the stores). anee.io also adds `as_orders` approved (`total` by `approvedAt`) in PHP; USD orders have no peso value, so they are left out with a note. TouristGuidePh = `rg_gp_topups` approved (`php_amount` by `reviewed_at`). Meetly = `meetly_payments` paid (`amount` by `paidAt`, PHP only). `games_payments` are never summed (each one is also a `SAL-` order). The KPI "Money in" and the two money charts are before refunds; refunds = `ecom_refund_requests` processed (`approvedAmount` by `processedAt`, joined to a live order), shown on the chart's subtitle; E-commerce's "Net sales" = its sales minus its refunds. "Paid orders" = the count behind the money (orders, payments, top-ups).

**The other KPI tiles.** New sign-ups = anee.io members + TouristGuidePh accounts + Games players + Streamr clients + Meetly clients (the same series as each section). Waiting for you (now, not the range) = anee.io `as_orders` review + TouristGuidePh new inquiries and pending top-ups + `games_payments` review + Streamr `STR-` orders waiting for a payment check + `meetly_payments` review + store orders waiting for a payment check (`paymentVerificationStatus` pending, `orderStatus` pending or null); amber clock icon + words when above 0, green check "Nothing waiting right now" at 0.

**Per business** (whole business unless "your numbers"):

- anee.io: Money in (above); New members = `anisystem_users` `deleteStatus = 1`, `status` not pending, system emails left out, by `created_at` (the chart); On a paid plan now = distinct `anisystem_subscriptions.userId` active, `price > 0`, not expired; Orders to check = `as_orders` review.
- TouristGuidePh (`RgDb`; the site writes UTC, so its days are shifted to Manila): Inquiries = `rg_business_inquiries` not spam, by `created_at` (the chart); To answer or check = new inquiries + pending top-ups; New accounts = `rg_owners`; Gold Points sold (when any) else Trips planned (`rg_trips` in the range).
- Games: Sales (`SAL-` orders); New players = `games_players` by `registeredAt` (the chart); Players who played = distinct `remotePlayerId` in `games_player_activity` (`activityDate`, the game server's UTC day); Payments to check = `games_payments` review.
- Streamr: Sales (`STR-` orders, the chart); Active clients = `streamr_clients` (not admin roles) active and not expired, or in grace; New clients by `registeredAt`; Payments to check (`STR-` orders waiting).
- Meetly: Payments (the chart); Paying clients = `meetly_clients` active on a plan other than free that has not ended; New clients by `registeredAt`; Payments to check = `meetly_payments` review.
- LinkedIn (your numbers: `usersId` and your live flows): Connect requests sent = `linkedin_flow_runs.invitedAt`; Accepted = `connectedAt` (the chart) + acceptance rate of the requests sent in the range; People who replied = `replyAt`.
- Studio (your numbers): Posts published = `studio_post_targets` published (one per platform) of your live posts of live companies (the chart); Link clicks = `studio_link_clicks` on your live links, bots left out; Followers gained = each connected page's last `studio_account_stats.followers` in the range minus its last count before it (or its first in the range): the companies' shared pages, every admin sees the same.
- Lead Finder (your numbers): Emails sent = `outreach_email_logs` sent or bounced by `sentAt`, on live leads (the chart); Businesses that replied = of the businesses emailed in the range, those now `outreachStatus` replied; Leads found = `outreach_leads` added in the range.
- E-commerce: Net sales, Orders (amber "N payments waiting for your check" when any), Average order (before refunds), Refunds; chart = sales before refunds.

Queries: about 29 for 7 / 30 / 90 days and 31 for All (aggregate GROUP BY per business, no per-row queries), whatever the data size. Tests: `tests/Feature/Dashboard` (`phpunit.dashboard.xml`).

## 8i. Facebook > Friend finder (2026-12-17)

John Tugare's own Facebook profile befriends active, high-follower people in the companies' fields, read from the Facebook groups he joined, one industry (company) at a time, through the Sharer extension (1.8.0+). Pages and files: codebase-architect §10.13; tables: database-architect §2.5i.

```
every extension check (POST /api/studio-share/v1/next → StudioGroupShares::pick, friend steps LAST)
  FbFriends::nextTask: off → nothing | extension < 1.8.0 → "download again" | paused → wait
    → stale steps given back (15 min) → industries synced from joined groups (10-min throttle)
    → a step going → wait | outside dayStart–dayEnd → wait | a random day off → wait
    → < 5 min after any extension step, < 10 min after a share → wait
    → cancel (no answer in cancelAfterDays; or open ≥ pendingMax: oldest ≥ 5 days) [checksPerDay]
    → check (nextCheckAt due) [checksPerDay] → own profile (once a day)
    → request (current industry, highest score; ≤ today's number = range draw × warm-up ≤ 25;
               open < pendingMax; nextRequestAt; then gapMin–gapMax minutes)   (only these ignore nextReadAt)
    → read a profile (while < max(10, 2 × today's number) wait to be asked) [looksPerDay]
    → read a group (when < 20 people wait; each group every 5 days; oldest first) [scansPerDay]
      no group left and nobody waiting → next industry (rotate)
POST /report  → FbFriends::report: fb_limit or challenge → pause 72–120 h, warm-up again
  friend_scan → new people (found; max 40 a read; own profile left out)
  friend_look → skipped (friends / open / incoming / follow-only / < minFollowers / self) or looked
  friend_add  → requested (check in 2–4 days) | unsure (pressed, not seen: check in 1–3 h) | queued again (limit, safe failure)
  friend_check → accepted | requested (check in 3–5 days) | declined | (unsure, no request) queued again
  friend_cancel → cancelled | accepted | declined (gone) | (failed) tried again after 20 h
studio:fb-friends (every 5 min) → stale steps; FbFriendScore::run: looked → Claude (8 a call, 3 calls)
  score = round(influence × 0.55 + fit × 0.45) ≥ scoreMin → queued, else skipped; AI trouble → retried after 30 min
```

Since 2026-12-20 there are two divisions (codebase-architect §10.13 "Two divisions"); the steps above hold for both, with these changes:

```
running: one batch per division (groups | friends), taking turns; today's number, gaps, open requests, reads, checks,
         cancelling after 15 days and every pause are counted for the ACCOUNT, so two batches never send more than one would
extension < 1.10.0 → only check and cancel (reading and asking need 1.10.0)
division friends: friend_mine (own list, every 14 days) → fbf_friends → friend_list (≤ listsPerDay) → 40 people closest to the topics
friend_look → FbFriendRules::judge: groups  = professional AND ≥ 15,000 followers AND ≥ 1 post a week over 8 weeks
                                    friends = ≥ 5,000 followers OR ≥ 3,000 friends (professional / posts only when asked)
              not shown by Facebook → skipped "unread" (never guessed) | passes → looked → Claude (+ which topics they match)
numbers changed (Settings or a batch) → rejudge: everyone already read, by what was read (older than 45 days: read again)
left out by one division but fits the other's running batch → moves there once (adoptedFrom)
```

Rules: never more than 25 friend requests a day; no request outside the hours, on a day off, during a pause, or while the extension is older than 1.8.0; a press that may have happened is never pressed again before a check (unsure); every limit or checkpoint stops everything for days and restarts the warm-up; Facebook can still restrict the account, and the pages say so. Tests: `tests/Feature/Studio/FbFriendsTest.php` (`phpunit.studio.xml`).

## 8j. SEO Manager (2026-12-18)

Module `app/Modules/SeoManager` (codebase-architect §10.14, tables in database-architect §2.5j). One admin's sites, per business, checked against Google, Ubersuggest and their own pages; Claude explains and proposes; Approve changes a page only where DS AXIS keeps it.

```
Check now (seo.sites.analyze) / seo:daily 05:30 → Analyzer::queue (one open run per site)
  → right after the response (config seo.run_after_response) or seo:work (every minute, 2 runs, stale > 25 min = failed)
  → claim: UPDATE seo_runs SET running WHERE id AND status = queued
  crawl     Search Console's top pages + sitemap (≤ crawlLimit) → status, title, description, H1, canonical, noindex,
            words, images without alt, internal links (HEAD ≤ 60), load time → seo_pages
  gsc       service account JWT (webmasters.readonly) → searchAnalytics 28 d / the 28 before / 90 d daily → seo_daily
  ga        JWT (analytics.readonly) → runReport date / landingPage / channel (keyEvents dropped if refused) → seo_daily
  keywords  tracked keywords ← GSC queries (position, previous, clicks, ranking page) → seo_keyword_positions (1 a day)
  ubersuggest  what the look-ups (and the optional extension) brought in for the site
  issues    rules → fingerprint sha1(code|url|subject) → new = open; not found again = gone only if its step ran
            (and its page was read); applied/done/gone found again = open "(It came back ...)"; dismissed stays
            fixType = auto when Fixer::for(site)->locate(url, field) finds the row (TouristGuide.ph rg_*, anee.io as_site_pages)
  ai        SeoAi (own key → Studio's → Lead Finder's): summary, keyword ↔ behaviour notes,
            proposedValue / instructions per issue (never over a value the admin typed), following the admin's note for the AI
            on the thing the issue is in (ownerNote); no key → rules' summary, step skipped
  finish    score = 100 − Σ open (critical 15, high 6, medium 2, low 0.5) → seo_sites.score, SeoBadge::forget
  then      seo:work → Plans::sync (problems closed → their things done) → PlanIntake::work: every open problem with
            plannedAt null → the company's newest open batch (none open → a new batch), plannedAt = now; waits while a
            check of that site or an analysis of that company runs. Found again after a fix → plannedAt null → in again

Approve (seo.issues.approve, in a DB transaction)
  fixType auto AND the fixer still finds the row → length check → read before → write → READ BACK
      equal → seo_fix_log (before/after/target), every open issue on that url + field = applied, seo_pages follows
      not equal → write before back, 422 "did not stick", nothing logged
  otherwise → status manual ("To do": the exact change to copy; an auto issue whose row is gone becomes manual) — never "fixed"
Undo (seo.fixes.undo) → refused if already undone or the page changed since; before written back; applied issues reopen

Action plan = the one to-do list (the Problems page is gone since 2026-12-21; /seo-issues redirects to it)
  Approve / Mark done / Dismiss on a problem → Plans::sync; Undo / Open again / Goals "Add" → Plans::bringBack (the thing
  in an open batch is to do again, else PlanIntake::add(asked) puts it in the newest open batch)
  Note for the AI (seo.plans.item act=note → aiNote) → ownerNote in Write with AI, the check's AI and the next analysis,
  the end of every brief (Copy for an AI, CSV, ZIP); the next analysis copies it to the new thing (PlanNotes::carried)
Analyze (seo.plans.start, per company; worked by seo:work → Plans::work)
  collecting  sites not checked for 24 h → a check; research due → started; waits ≤ 90 min
  analyzing   per site: PlanDrafts (rules: the complete list) → Claude merges / rewords / orders / adds (nothing serious dropped)
  done        one batch: task group after task group, the best first in each (nothing new → no batch)
              an open batch nobody started is replaced; a started one stays, the new one has only what is not in it
  item done   → checked on the live site now, +1 day, a few days later, weekly (daily while missing), ≤ 180 days
              ok | changed | missing | back | waiting | unseen; its problems follow (and the other way round)
  batch done  → baseline = the 28 days before its first thing was done → records after 7, 14, 28, 56, 84 days (3 days late: Search Console)
              → Reports > Batches; what was left stays "not done" in it, the next analysis plans it again

Extension "DS AXIS SEO Helper" (Bearer seo_..., SeoExtensionToken, 120/min)
  optional since 1.1.0: only keeps what the admin looks at, opens nothing
  ubersuggest.com page loads JSON → inject.js (skips auth/account/billing/... paths) → POST /api/seo-ext/v1/capture
      → Ubersuggest::capture: kind + query from the URLs or the posted request, raw JSON kept, rows of the biggest SEO-looking list;
        lists of one page within 15 min add up, an older capture of the same look-up is replaced

Desktop app (2026-12-21; resources/seo-desktop, runs on the admin's Windows PC)
  hello every few minutes → due? (a planned day and time passed since the last run, or Fix now) → start → per site {texts, code}
  texts: the local Claude writes → approve → Fixes::approve (read back) → the thing done
  content (anee.io: texts in as_site_pages): POST pages → files → the local Claude researches online and edits them → DS AXIS's checks
         + the site's check.py + a second Claude that looks the facts up → POST page (live at once, seo_page_changes) → result fixed + changes
  code:  git worktree of the newest origin/<branch> → the local Claude edits (no commands, no web) → dates in sitemap*.xml
         → Guard (forbidden files put back, secrets, syntax) → a second, read-only Claude → commit (8 things each, pushed and marked done group by group)
         → push (never forced; moved meanwhile = rebased) → result fixed + commit → pushed → sitemapDueAt = +10 min
         → 10 min watch: a page that opened before answers 5xx five times → git revert + push → result failed → to do again
  no internet / Claude's limit → again in 3 hours, 4 times at most; no folder picked → held
seo:work: AutoAnalyze (each company, Mon + Thu 06:00) | SitemapPing | DesktopApp::expire (no beat for 30 min = stopped) | closeFinished

Ubersuggest look-ups (2026-12-20; its MCP server, no Chrome)
  Connect (Settings) → UbConnect::begin → Ubersuggest's sign-in (OAuth, PKCE) → callback → finish → ubAuth encrypted
  UbResearch::start / look-up by hand → seo_ext_jobs queued → UbLookups::run (lock per admin; after the response, else seo:work)
      → UbConnect::call(tool) (token renewed when it ends) → Ubersuggest::keep → done
      signed out → stays queued, the pages say Connect | preparing → again in 6 s × tries (≤ 12) | offline → 15·2^tries s (≤ 8)
      limit / refused → failed with the reason | left by a dead worker 10 min → asked again
  UbResearch::tick: competitors in → 3 closest: top_pages + domain_keywords, then backlink_opportunities → all in → analyze
```

Rules: keys (Google JSON, Claude) are encrypted and never sent to the page or to Claude; the extension key is shown once and stored as sha256; no page is changed without Approve, and a change counts only when the database reads back the new value; problems from a source that did not answer this time are kept open. Tests: `tests/Feature/SeoManager` (`phpunit.seo.xml`).

## 9. Data Flow Diagrams

### 9.1 Crypto Module Data Flow (removed)

Removed with the Crypto Checker on 2026-12-15 (see Section 3); its tables were kept with their data and nothing reads them.

### 9.2 E-commerce Order Data Flow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    E-COMMERCE ORDER DATA FLOW                           │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Source Tables                Transformation            Target Tables  │
│  ┌─────────────────┐         ┌─────────────┐          ┌─────────────┐ │
│  │ ecom_products   │────────►│             │─────────►│ ecom_orders │ │
│  │                 │ Lookup  │   Order     │ Generate │ (main)      │ │
│  └─────────────────┘         │   Creation  │ orderNum │             │ │
│                              │   Process   │          ├─────────────┤ │
│  ┌─────────────────┐         │             │─────────►│ orders_     │ │
│  │ ecom_products_  │────────►│ Snapshot    │ Copy     │ products    │ │
│  │ variants        │ Price   │ Product     │ Data     │ (snapshot)  │ │
│  └─────────────────┘ Stock   │ Info        │          │             │ │
│                              │             │          ├─────────────┤ │
│  ┌─────────────────┐         │             │─────────►│ orders_     │ │
│  │ clients_all_    │────────►│ Lookup or   │ Copy     │ client      │ │
│  │ database        │ Exist?  │ Create New  │ Info     │ (snapshot)  │ │
│  └─────────────────┘         │ Client      │          │             │ │
│                              │             │          ├─────────────┤ │
│  ┌─────────────────┐         │             │─────────►│ orders_     │ │
│  │ shipping_       │────────►│ Calculate   │ Save     │ shipping    │ │
│  │ options         │ Fee     │ Shipping    │ Address  │ (snapshot)  │ │
│  └─────────────────┘         └─────────────┘          └─────────────┘ │
│                                    │                                   │
│                                    ▼                                   │
│                         ┌─────────────────┐                           │
│                         │ UPDATE variant  │                           │
│                         │ stocksAvailable │                           │
│                         │ (decrement)     │                           │
│                         └─────────────────┘                           │
│                                                                         │
│  Note: Order tables store SNAPSHOTS, not references.                   │
│  This preserves historical accuracy if products change.                │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

---

## 10. Common Query Patterns by Module

### 10.1 User-Scoped Queries (`delete_status` + `usersId` modules)

```php
// Standard pattern for user-specific data (the crypto models that first used it were removed 2026-12-15)
$data = Model::active()
    ->forUser(Auth::id())
    ->orderBy('created_at', 'desc')
    ->get();

// With date filtering
$data = Model::active()
    ->forUser(Auth::id())
    ->whereBetween('created_at', [$start, $end])
    ->get();
```

### 10.2 E-commerce Queries

```php
// Products with variants (different soft delete!)
$products = EcomProduct::with(['variants' => function($q) {
    $q->where('deleteStatus', 1);
}])
->where('deleteStatus', 1)
->where('isActive', 1)
->get();

// Shipping options for province
$options = EcomProductsShippingOptions::where('shippingId', $shippingId)
    ->where('provinceTarget', $province)
    ->where('deleteStatus', 1)
    ->first();
```

### 10.3 anee.io Queries (Ani-Senso code)

```php
// Courses (deleteStatus as boolean/string!)
$courses = AsCourse::where('isActive', true)
    ->where('deleteStatus', true)
    ->get();

// Chapters ordered
$chapters = AsCourseChapter::where('asCoursesId', $courseId)
    ->where('deleteStatus', 1)  // Integer here!
    ->orderBy('chapterOrder', 'ASC')
    ->get();

// Topics with eager loading
$chapters = AsCourseChapter::where('asCoursesId', $courseId)
    ->where('deleteStatus', 1)
    ->with(['topics' => function($q) {
        $q->where('deleteStatus', 1)
          ->orderBy('topicsOrder', 'ASC');
    }])
    ->orderBy('chapterOrder', 'ASC')
    ->get();
```

---

## 11. Critical Business Rules

### 11.1 Crypto Module Rules (removed)

The Crypto Checker and its rules were removed on 2026-12-15; its tables were kept with their data and nothing reads them.

### 11.2 E-commerce Rules

| Rule | Implementation | Location |
|------|---------------|----------|
| Order snapshots product data | Copy, not reference | `OrdersCustomAddController::store()` |
| Stock decrement on order | Update variant after order | Order creation flow |
| Province-specific shipping | Shipping options lookup | `calculateShipping()` |
| Soft delete uses integer 1/0 | `deleteStatus = 1` for active | All e-commerce models |

### 11.3 anee.io Rules (Ani-Senso code)

| Rule | Implementation | Location |
|------|---------------|----------|
| Content ordering via drag-drop | `*Order` columns | chapters, topics, resources |
| Max order auto-increment | `max() + 1` on create | `storeChapter()`, `storeTopic()` |
| Image cleanup on update | `unlink()` old file | `update()` methods |
| Mixed deleteStatus types | Boolean/Integer | See inconsistency warnings |

---

## 12. Security Considerations

### 12.1 Authentication Points

| Entry Point | Protection | Notes |
|-------------|------------|-------|
| Web routes | `->middleware('auth')` | Redirects to login |
| API `/check-process` | Removed 2026-12-15 with the Crypto Checker (404 now) | `access-token` table kept, unread |
| File uploads | Auth middleware + validation | Size/type limits |

### 12.2 Authorization Gaps (Known Issues)

1. **No role-based access control** - All authenticated users have same permissions
2. **No ownership validation in some e-commerce routes** - Products not user-scoped
3. ~~API token has no expiration~~ - gone with `/api/check-process` (removed 2026-12-15)
4. **SMTP passwords stored in plain text** - `notification_email.password` (the crypto alerts' table: kept with its data after 2026-12-15, nothing reads it; clear the passwords if they are still real)

### 12.3 Input Validation

- Controllers use `Validator::make()` with custom messages
- File uploads have MIME type and size validation
- Decimal values use regex for precision: `/^\d+(\.\d{1,2})?$/`

---

## 13. Integration Dependencies

### 13.1 External Services

| Service | Purpose | Failure Handling |
|---------|---------|------------------|
| Salpakan Tactics! game server (`/api/axis/v1`) | Players, activity, orders, analytics codes | `SalpakanApiException`; step marked failed in `games_sync_states`, next sync carries on from its cursor |
| Acumbamail API | Adds game players to list 1571430 (games_salpakan) | `AcumbamailException`; 400 counted per player, 401/429/unreachable stop the batch |

### 13.2 Internal Dependencies

CheckProcessController and the ten crypto models it depended on were removed on 2026-12-15 (see Section 3).

---

## 14. Troubleshooting Guide

### 14.1 Common Issues

| Symptom | Likely Cause | Solution |
|---------|--------------|----------|
| Wrong soft delete behavior | Module uses different pattern | Check codebase-architect for correct pattern |
| Empty product list | `deleteStatus` value mismatch | Use `1` not `'active'` for e-commerce |
| Chapters not ordered | Missing `orderBy('chapterOrder')` | Add to query |

### 14.2 Debugging Points

```php
// Enable query logging
DB::enableQueryLog();
// ... execute queries
Log::info(DB::getQueryLog());
```

---

## 15. Quick Reference

### Controller → Logic Mapping

| Controller | Primary Logic | Key Methods |
|------------|---------------|-------------|
| `ProductsController` | E-commerce product management | Full CRUD + variants, images, shipping |
| `OrdersCustomAddController` | Order creation wizard | Multi-step order creation |
| `AniSensoCourseController` | Removed 2026-12-14 (course data stays for e-commerce) | — |
| `Games\SalpakanSettingsController` | Salpakan analytics codes, sync status, Sync now, peso rate | `saveAnalytics()`, `syncNow()`, `saveRate()`, `retryAcumbamail()` |
| `Games\SalpakanPlayersController` / `SalpakanUsageController` / `SalpakanSalesController` / `SalpakanReportsController` | Salpakan players, play, inactive segment, orders, reports (read-only) | `data()`, `export()`, `inactiveExport()`, `totals()`, `sales()`, `usage()`, `location()` |
| `Api\StreamrApiController` | Streamr's API into AXIS (orders, state, references, clients, support) | `createOrder()`, `addProof()`, `aiCheck()`, `order()`, `orders()`, `upsertClient()`, `supportTicket()`, `supportUpdates()` |
| `Streamr\StreamrPaymentsController` / `StreamrClientsController` / `StreamrSupportController` / `StreamrSalesController` / `StreamrHealthController` | Streamr payment reviews, clients + actions, support desk, sales, link status | `one()`, `action()`, `reply()`, `setStatus()`, `data()`, `export()`, `ping()`, `retryAction()` |

### API Endpoints

| Endpoint | Method | Purpose |
|----------|--------|---------|
| `/api/check-process` | GET | Removed 2026-12-15 with the Crypto Checker (404 now) |
| `/api/user` | GET | Get authenticated user (Sanctum) |
| `/api/streamr/v1/*` | GET/POST/PUT | Streamr only (StreamrApiToken: bearer + timestamp + HMAC; 120/min) — see Section 8c |
| `/api/seo-ext/v1/{ping,capture,next,done}` | GET/POST | The optional "DS AXIS SEO Helper" extension only (next: never a job, done: nothing, kept for 1.0.0) (SeoExtensionToken: `Bearer seo_...`; 120/min) — see Section 8j |

### Cron Jobs (Expected)

| Schedule | Endpoint | Purpose |
|----------|----------|---------|
| ~~Every 5 min~~ | ~~`/api/check-process?token=xxx`~~ | Removed 2026-12-15 with the Crypto Checker: switch off the outside cron that called it |
| Every 5 min | `studio:fb-friends` (App\Console\Kernel, withoutOverlapping(10)) | Facebook > Friend finder: steps the extension never reported are given back; Claude scores the profiles read (Section 8i) |
| Every minute | `seo:work` (App\Console\Kernel, withoutOverlapping(30), background) | SEO Manager: queued site checks (2 a minute), stuck checks failed, the automatic Ubersuggest research started when due, its look-ups asked, the reports written; the action plans written, new problems put in them, the things marked done looked at, the done batches' results recorded; the automatic analyses on their days, changed sites' sitemaps sent to Search Console, the desktop app's lost runs closed and its finished batches marked done (Section 8j) |
| Daily 05:30 | `seo:daily` (App\Console\Kernel, withoutOverlapping(120), background) | SEO Manager: a check of every site whose admin has "Check every day" on |
| Every 15 min | `games:sync salpakan --seconds=720 --by=scheduler` (App\Console\Kernel) | Salpakan Tactics! players, activity, orders → AXIS; sales → /ecom-orders; players → Acumbamail; analytics codes read back |

---

## 16. Related Skills & Agent Harmony

### 16.1 Skill Ecosystem

This skill is part of the DS AXIS architect skill system:

| Skill | Purpose | When to Reference |
|-------|---------|-------------------|
| **codebase-architect** | System structure, patterns | WHERE code lives, HOW to structure |
| **database-architect** | Database schema, relationships | WHAT data exists, table structures |
| **logic-architect** (this) | Business logic, data flows | HOW logic executes, API integrations |
| **ds-axis-agent-harmony** | Agent collaboration rules | Multi-agent development |
| **pact-skills-updater** | Keep skills synchronized | After logic changes |

### 16.2 Cross-References

- For code structure → See `codebase-architect.md`
- For database schemas → See `database-architect.md`
- For agent workflows → See `ds-axis-agent-harmony.md`

### 16.3 DS AXIS Context Reminder

This system is the **centralized admin backend** for Dragon Scale Web Company. Logic documented here serves administrative operations across all sub-ventures. Customer-facing frontends are separate systems that will consume data managed here.

---

*This document provides the logical flow layer of the DS AXIS system. Refer to `codebase-architect.md` for structural patterns, `database-architect.md` for data schema details, and `ds-axis-agent-harmony.md` for multi-agent collaboration guidelines.*
