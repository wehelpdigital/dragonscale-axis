# Database Architect - DS AXIS Database Map

> **Purpose**: This skill provides a comprehensive architectural map of the DS AXIS (Dragon Scale Axis) MySQL database to help agents understand the complete data structure, relationships, conventions, and integration with the Laravel application layer defined in `codebase-architect.md`.
>
> **System Context**: DS AXIS is the centralized admin dashboard for Dragon Scale Web Company, managing multiple sub-business ventures. This database serves as the unified data store for all ventures.

---

## 1. Database Overview

| Property | Value |
|----------|-------|
| **System** | DS AXIS (Dragon Scale Axis) |
| **Database Name** | `onmartph_axis` |
| **Host** | `15.235.219.232` (Remote Production) |
| **Port** | `3306` |
| **Engine** | MySQL/MariaDB |
| **Charset** | UTF-8 |
| **Total Tables** | 44 |
| **Architecture** | Multi-Venture Unified Database |

### Database Design Philosophy

As DS AXIS is the **centralized admin system** for Dragon Scale Web Company, the database:

1. **Unified Storage**: All sub-ventures share one database with prefixed tables
2. **Multi-Tenant Ready**: Uses `usersId` and store identifiers for data isolation
3. **Extensible Structure**: Designed to accommodate new ventures/modules
4. **Admin-Focused**: Optimized for administrative operations, not customer-facing load

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    DS AXIS DATABASE ARCHITECTURE                        │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  onmartph_axis Database                                                │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │                                                                   │   │
│  │  ┌───────────────┐  ┌───────────────┐  ┌───────────────┐        │   │
│  │  │  Core Tables  │  │Crypto (unread)│  │E-com Venture  │        │   │
│  │  │  • users      │  │ • task        │  │ • ecom_*      │        │   │
│  │  │  • axis_tags  │  │ • historical_*│  │               │        │   │
│  │  │  • clients_*  │  │ • income_*    │  │               │        │   │
│  │  └───────────────┘  └───────────────┘  └───────────────┘        │   │
│  │                                                                   │   │
│  │  ┌───────────────┐  ┌───────────────┐  ┌───────────────┐        │   │
│  │  │Ani-Senso Vent.│  │Notif. (unread)│  │Future Ventures│        │   │
│  │  │ • as_*        │  │ • notification│  │ • [expandable]│        │   │
│  │  │               │  │ • threshold_* │  │               │        │   │
│  │  └───────────────┘  └───────────────┘  └───────────────┘        │   │
│  │                                                                   │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### Data Volume (Current Records)

| Table | Records | Notes |
|-------|---------|-------|
| `users` | 6 | Admin users |
| `task` | 1 | Crypto trading task (Crypto Checker removed 2026-12-15: kept, nothing reads it) |
| `historical_price` | 31,445 | Price snapshots (crypto: kept, nothing reads or writes it since 2026-12-15) |
| `historical_ladder` | 31,440 | Ladder data (crypto: kept, unread, no longer written) |
| `difference_history` | 31,443 | Difference tracking (crypto: kept, unread, no longer written) |
| `notification_history` | 41 | Crypto alert notifications (kept, unread) |
| `ecom_products` | 8 | Products catalog |
| `ecom_products_variants` | 9 | Product variations |
| `ecom_orders` | 0 | Orders (new module) |
| `as_courses` | 7 | Educational courses |
| `clients_all_database` | 6 | Client records |
| `axis_tags` | 6 | Access trigger tags |

---

## 2. Module-Table Mapping

### 2.1 User Management Module

```
users
├── id (PK, bigint unsigned, auto_increment)
├── name (varchar 191)
├── email (varchar 191)
├── email_verified_at (timestamp, nullable)
├── password (varchar 191)
├── dob (date, nullable)
├── avatar (text, nullable)
├── remember_token (varchar 100, nullable)
├── delete_status (text) ← SOFT DELETE: 'active' or 'deleted'
├── created_at (timestamp)
└── updated_at (timestamp)

password_resets
├── email (varchar, indexed)
├── token (varchar)
└── created_at (timestamp)

personal_access_tokens (Laravel Sanctum)
├── id (PK, bigint unsigned)
├── tokenable_type (varchar)
├── tokenable_id (bigint, indexed)
├── name (varchar)
├── token (varchar 64, unique)
├── abilities (text, nullable)
├── last_used_at (timestamp, nullable)
├── expires_at (timestamp, nullable)
├── created_at (timestamp)
└── updated_at (timestamp)
```

**Model Mapping**: `App\Models\User` → `users` table

---

### 2.2 Crypto Tracking Module (removed 2026-12-15; tables kept)

The Crypto Checker was removed on 2026-12-15 (DS AXIS no longer does crypto). Every table below was kept with its data, but nothing reads or writes them any more: the models (`Task`, `ThresholdTask`, `IncomeLogger`, `HistoricalPrice`, `HistoricalLadder`, `DifferenceHistory`, `NotificationHistory`, `NotificationEmail`, `NotificationReceiver`, `AccessToken`), the `Crypto*` controllers and `/api/check-process` are gone. The schemas stay here for reference. Do not drop these tables without asking the user.

#### Core Task Table
```
task
├── id (PK, int, auto_increment)
├── usersId (int) ← FK to users.id
├── taskCoin (text) ← e.g., "BTC", "ETH"
├── taskType (text) ← 'to sell' or 'to buy'
├── status (text) ← 'current', 'completed', etc.
│
│   [To Sell Tracking]
├── currentCoinValue (decimal 18,8) ← Current crypto value
├── startingPhpValue (decimal 10,2) ← Starting PHP value
├── minThreshold (int) ← Minimum threshold
├── intervalThreshold (int) ← Interval for notifications
│
│   [To Buy Tracking]
├── toBuyCurrentCashValue (decimal 10,2)
├── toBuyStartingCoinValue (decimal 18,8)
├── toBuyMinThreshold (int)
├── toBuyIntervalThreshold (int)
│
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**: none (`App\Models\Task` was removed 2026-12-15)

#### Threshold Tracking
```
threshold_task
├── id (PK, int)
├── usersId (int) ← FK to users.id
├── taskId (int) ← FK to task.id
├── thresholdQuotient (int)
├── date (date)
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**: none (`App\Models\ThresholdTask` was removed 2026-12-15)

#### Income Logging
```
income_logger
├── id (PK, int)
├── usersId (int) ← FK to users.id
├── taskCoin (text) ← Coin type
├── taskType (text) ← 'to buy' or 'to sell'
├── originalPhpValue (decimal 10,0)
├── newPhpValue (decimal 10,0)
├── difference (decimal 10,0) ← Calculated field
├── transactionDateTime (datetime)
├── delete_status (text) ← SOFT DELETE: 'active'/'deleted'
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**: none (`App\Models\IncomeLogger` and `CryptoIncomeLoggerController` were removed 2026-12-15)

#### Historical Data (High-Volume Tables)
```
historical_price (~31K records)
├── id (PK, int)
├── coinType (text) ← e.g., "BTC", "ETH"
├── valueInPhp (decimal 10,2)
├── created_at (datetime)
└── updated_at (datetime)

historical_ladder (~31K records)
├── id (PK, int)
├── data (text) ← JSON-encoded ladder data
├── created_at (datetime)
└── updated_at (datetime)

difference_history (~31K records)
├── id (PK, int)
├── usersId (int) ← FK to users.id
├── taskType (text)
├── toSellCurrentCoinValue (decimal 18,8)
├── toSellStartingPhpValue (decimal 10,2)
├── toBuyCurrentCashValue (decimal 10,2)
├── toBuyStartingCoinValue (decimal 18,8)
├── cashDifference (decimal 10,2)
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**: none (`HistoricalPrice`, `HistoricalLadder`, `DifferenceHistory` were removed 2026-12-15; the tables are no longer written)

#### Notification System
```
notification_history
├── id (PK, int)
├── taskId (int) ← FK to task.id
├── usersId (int) ← FK to users.id
├── finalAmount (int)
├── difference (int)
├── created_at (datetime)
└── updated_at (datetime)

notification_email
├── id (PK, int)
├── usersId (int) ← FK to users.id
├── email (text) ← SMTP sender email
├── password (text) ← SMTP password
├── smtp_host (text)
└── smtp_port (int)

notification_receiver
├── id (PK, int)
├── usersId (int) ← FK to users.id
└── emailRecipient (text) ← Recipient email
```

**Model Mapping**: none (`NotificationHistory`, `NotificationEmail`, `NotificationReceiver` were removed 2026-12-15)

---

### 2.3 E-commerce Module

#### Product Catalog
```
ecom_products
├── id (PK, int)
├── productName (text)
├── productDescription (text)
├── productStore (text) ← Store identifier
├── productType (text) ← 'ship', 'digital', etc.
├── shipCoverage (text, nullable) ← For shippable products
├── isActive (int) ← 1=active, 0=inactive
├── deleteStatus (int) ← SOFT DELETE: 1=active, 0=deleted
├── created_at (datetime)
└── updated_at (datetime)

ecom_products_variants
├── id (PK, int)
├── ecomProductsId (int) ← FK to ecom_products.id
├── ecomVariantName (text)
├── ecomVariantDescription (text)
├── ecomVariantPrice (decimal 10,2) ← Selling price
├── ecomRawVariantPrice (decimal 10,2, nullable) ← Original price
├── costPrice (decimal 10,2, nullable) ← Cost for profit calc
├── affiliatePrice (decimal 10,2, nullable)
├── stocksAvailable (int)
├── maxOrderPerTransaction (int, default 1)
├── isActive (int) ← 1=active
├── deleteStatus (int) ← SOFT DELETE: 1=active, 0=deleted
├── created_at (datetime)
└── updated_at (datetime)

ecom_products_variants_images
├── id (PK, int)
├── ecomVariantsId (int) ← FK to variants.id
├── imageName (text)
├── imageLink (text) ← Image URL/path
├── imageOrder (int) ← Display order
├── deleteStatus (int) ← SOFT DELETE
├── created_at (datetime)
└── updated_at (datetime)

ecom_products_variants_videos
├── id (PK, int)
├── ecomVariantsId (int) ← FK to variants.id
├── videoLink (text)
├── videoOrder (int)
├── deleteStatus (int) ← SOFT DELETE
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**:
- `App\Models\EcomProduct` → `ecom_products`
- `App\Models\EcomProductVariant` → `ecom_products_variants`
- `App\Models\EcomProductVariantImage` → `ecom_products_variants_images`
- `App\Models\EcomProductVariantVideo` → `ecom_products_variants_videos`

#### Product Stores
```
ecom_product_stores
├── id (PK, int)
├── storeName (text)
├── storeDescription (text, nullable)
├── storeLogo (text, nullable)
├── isActive (int)
├── deleteStatus (int) ← SOFT DELETE
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**: `App\Models\EcomProductStore` → `ecom_product_stores`

#### Shipping Configuration
```
ecom_products_shipping
├── id (PK, int)
├── shippingName (text) ← e.g., "Standard", "Express"
├── shippingDescription (text)
├── defaultPrice (int) ← Base shipping price
├── defaultMaxQuantity (int)
├── isActive (int)
├── deleteStatus (int) ← SOFT DELETE
├── created_at (datetime)
└── updated_at (datetime)

ecom_products_shipping_options
├── id (PK, int)
├── shippingId (int) ← FK to shipping.id
├── provinceTarget (text) ← Philippine province
├── maxQuantity (int)
├── shippingPrice (decimal 10,2)
├── isActive (int)
├── deleteStatus (int) ← SOFT DELETE
├── created_at (datetime)
└── updated_at (datetime)

ecom_products_variants_shipping (Junction Table)
├── id (PK, int)
├── ecomVariantId (int) ← FK to variants.id
├── ecomShippingId (int) ← FK to shipping.id
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**:
- `App\Models\EcomProductsShipping` → `ecom_products_shipping`
- `App\Models\EcomProductsShippingOptions` → `ecom_products_shipping_options`
- `App\Models\EcomProductsVariantsShipping` → `ecom_products_variants_shipping`

#### Discounts
```
ecom_products_discount
├── id (PK, int)
├── discountName (text)
├── discountDescription (text)
├── discountType (text, nullable) ← 'product', 'order', 'shipping'
├── discountTrigger (text, nullable) ← 'auto', 'code', etc.
├── discountCode (text, nullable) ← Promo code
├── amountType (text, nullable) ← 'percentage', 'fixed', 'replacement'
├── valuePercent (decimal 10,0, nullable)
├── valueAmount (int, nullable)
├── valueReplacement (int, nullable)
├── discountCapType (text, nullable)
├── discountCapValue (int, nullable)
├── totalDiscountType (int, nullable)
├── perProductDiscountCap (int, nullable)
├── usageLimit (int, nullable)
├── expirationType (text, nullable) ← 'date', 'timer', 'never'
├── dateTimeExpiration (datetime, nullable)
├── timerCountdown (int, nullable)
├── isActive (int)
├── deleteStatus (int) ← SOFT DELETE
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**: `App\Models\EcomProductDiscount` → `ecom_products_discount`

#### Tags/Triggers
```
axis_tags
├── id (PK, int)
├── tagName (text) ← Tag identifier
├── tagType (text) ← 'access', 'discount', etc.
├── targetId (int) ← Related entity ID
├── expirationLength (int) ← Days until expiry
├── deleteStatus (int) ← SOFT DELETE
├── created_at (datetime)
└── updated_at (datetime)

ecom_products_variants_tags (Junction Table)
├── id (PK, int)
├── axisTagId (int) ← FK to axis_tags.id
├── ecomVariantsId (int) ← FK to variants.id
├── deleteStatus (int) ← SOFT DELETE
├── created_at (datetime)
└── updated_at (datetime)
```

#### Orders
```
ecom_orders
├── id (PK, int)
├── orderNumber (text) ← Unique order ID
├── paymentStatus (text) ← 'pending', 'paid', 'failed'
├── shippingStatus (text) ← 'pending', 'shipped', 'delivered'
├── customerFullName (text)
├── paymentAmount (decimal 8,2)
├── paymentDiscount (decimal 8,2)
├── shippingAmount (decimal 8,2)
├── totalToPay (decimal 8,2)
├── handledBy (text) ← Admin who processed
├── created_at (datetime)
└── updated_at (datetime)

ecom_orders_client
├── id (PK, int)
├── ordersId (int) ← FK to ecom_orders.id
├── customerFirstName (text)
├── customerLastName (text)
├── customerEmail (text)
├── customerPhone (text)
├── created_at (datetime)
└── updated_at (datetime)

ecom_orders_products
├── id (PK, int)
├── ordersId (int) ← FK to ecom_orders.id
├── productName (text) ← Snapshot of product
├── productDescription (text)
├── productStore (text)
├── variantName (text)
├── variantDescription (text)
├── variantPrice (decimal 8,2)
├── orderQuantity (int)
├── itemTotalPrice (decimal 8,2)
├── originalProductId (int) ← Reference to original product
├── originalVariantId (int) ← Reference to original variant
├── created_at (datetime)
└── updated_at (datetime)

ecom_orders_shipping
├── id (PK, int)
├── ordersId (int) ← FK to ecom_orders.id
├── houseNumber (text)
├── streetNumber (text)
├── zoneNumber (text)
├── barangayName (text)
├── municipalityCity (text)
├── provinceName (text)
├── zipCode (text)
├── orderRecipient (text)
├── recipientNumber (text)
├── additionalNotes (text)
├── shippingType (text)
├── shippingFee (int)
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**: `App\Models\EcomOrder` → `ecom_orders`

---

### 2.4 anee.io Course Module (Ani-Senso code, `as_*`)

**2026-12-14: admin pages removed, tables kept.** DS AXIS no longer has pages for these tables, but every one keeps its rows (no drops): the course tables below (still read by e-commerce, triggers and `routes/api.php`), `as_blogs`, `as_website_pages`, `as_homepage_sections` / `as_homepage_items`, `as_testimonials`, `as_chat_*`, `as_tutorials`, `as_community_ai_answer_drafts`, `recom_crop_breeds`, and the member media tables (`as_gallery_images`, the notes tables, `as_schedule_map_saves`; Schedule Manager still shows them per season). `as_email_templates` is still edited in Mail Settings.

**Old blog → anee.io drafts** (migration `2026_12_14_150000_old_anisenso_blog_posts_become_anee_drafts`): copies each `as_blogs` row with `deleteStatus = 'active'` into `as_site_pages` (section `blog`, the "Latest in Agriculture" blog anee.io serves at /blog) with `status = 'draft'`, `editedBy = 'Imported from the old blog'`, `editedAt` = the run, `sortOrder` 999, and the old `publishedAt` / `created_at` / `updated_at`. It leaves out the 22 posts the demo seeders (`AsBlogSeeder`, `AsBlogAdditionalSeeder`) made up, any post whose address or title the blog already has (so a second run adds nothing), and posts with no words. "Ani-Senso", "Ani-Senso Academy" and "anisenso.com" in the words become "anee.io" (`ani-senso` in the address becomes `anee-io`); link addresses are kept. The HTML becomes builder blocks (heading, text with `**bold**` and `[label](https://...)`, list, quote, table, image, divider; an embedded video becomes a link). A picture is kept only if it is a web address or a file in this app's `public/` (`config('anisystem.media_base')` or `app.url` + path). Counts go to the log. Nothing is deleted. `as_website_pages` (only the seeded "Homepage" placeholder) and `as_testimonials` (anee.io's landing page has no hidden testimonials, so any copy would go live at once) are not copied.

```
as_courses
├── id (PK, int)
├── courseName (text)
├── courseSmallDescription (text)
├── courseBigDescription (text)
├── coursePrice (decimal 10,2)
├── courseImage (text) ← Image path
├── isActive (varchar 5) ← 'true'/'false' as string!
├── deleteStatus (varchar 5) ← SOFT DELETE: 'true'/'false'
├── created_at (datetime)
└── updated_at (datetime)

as_courses_chapters
├── id (PK, int)
├── asCoursesId (int) ← FK to as_courses.id
├── chapterTitle (text)
├── chapterDescription (text)
├── chapterCoverPhoto (text)
├── chapterOrder (int) ← Display order (drag-drop)
├── deleteStatus (int) ← SOFT DELETE: 1=active
├── created_at (datetime)
└── updated_at (datetime)

as_courses_topics
├── id (PK, int)
├── chapterId (int) ← FK to chapters.id
├── topicTitle (text)
├── topicDescription (text)
├── topicContent (text) ← Rich HTML content
├── topicsOrder (int) ← Display order
├── deleteStatus (int) ← SOFT DELETE
├── created_at (datetime)
└── updated_at (datetime)

as_topics_resources
├── id (PK, int)
├── asTopicsId (int) ← FK to topics.id
├── fileName (text)
├── fileLink (text) ← Resource URL/path
├── created_at (datetime)
└── updated_at (datetime)

as_image_library
├── id (PK, int)
├── imageUrl (text) ← Uploaded image URL
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**:
- `App\Models\AsCourse` → `as_courses`
- `App\Models\AsCourseChapter` → `as_courses_chapters`
- `App\Models\AsTopic` → `as_courses_topics`
- `App\Models\AsTopicResource` → `as_topics_resources`
- `App\Models\AsImageLibrary` → `as_image_library`

---

### 2.5 Client Management

```
clients_all_database
├── id (PK, int)
├── clientFirstName (text)
├── clientMiddleName (text)
├── clientLastName (text)
├── clientPhoneNumber (text)
├── clientEmailAddress (text)
├── created_at (datetime)
└── updated_at (datetime)

clients_access_login
├── id (PK, int)
├── clientFirstName (text)
├── clientMiddleName (text)
├── clientLastName (text)
├── productStore (text) ← Store access
├── clientPhoneNumber (text)
├── clientEmailAddress (text)
├── clientPassword (text) ← Hashed password
├── isActive (int)
├── deleteStatus (int) ← SOFT DELETE
├── created_at (datetime)
└── updated_at (datetime)
```

**Model Mapping**: `App\Models\ClientAllDatabase` → `clients_all_database`

---

### 2.5b Games Module (`games_*`, 2026-10-27)

Mirrors of each game server's data (Salpakan Tactics!, `gameKey = 'salpakan'`). Every row carries `gameKey`; rows are matched to the game by the game's own ids (`remotePlayerId`, `remoteOrderId`), never by this table's `id`. Shared by every admin: no `usersId`. Written only by `games:sync` (and the Settings page); never edited by hand. Times are stored in Asia/Manila like the rest of AXIS (the game sends UTC; the sync converts); `activityDate` is the game server's UTC day.

```
games_players
├── id (PK, bigint unsigned)
├── gameKey (varchar 40)               ← 'salpakan'
├── remotePlayerId (bigint unsigned)   ← the game's player id; UNIQUE (gameKey, remotePlayerId)
├── username, email (nullable; Steam placeholders end in @steam.invalid)
├── signUpMethod ('password' | 'google' | 'steam')
├── registeredAt, remoteUpdatedAt, lastActiveAt (datetime)
├── lastPlatform ('web' | 'android' | 'ios' | 'windows' | 'linux' | 'mac')
├── countryCode (char 2), country, region, city
├── gamesPlayed, wins, losses, draws, elo, rankTier, rankName, xp, credits
├── adFree, isBanned, marketingOptOut (boolean)
├── purchasesCount, totalSpentCents      ← worked out from games_orders (completed, not test, game currency)
├── acumbamailStatus enum('pending','subscribed','skipped','failed','unsubscribed')
├── acumbamailEmail, acumbamailSubscriberId, acumbamailSubscribedAt, acumbamailUnsubscribedAt,
│   acumbamailTriedAt, acumbamailAttempts, acumbamailMessage
├── delete_status enum('active','deleted')
└── created_at, updated_at

games_player_activity                    ← one row per player per day played
├── id, gameKey, remotePlayerId
├── activityDate (date, UTC day)         ← UNIQUE (gameKey, remotePlayerId, activityDate) 'games_activity_player_day_unique'
├── platform, sessions, matchesPlayed, matchesWon, minutesPlayed
├── firstSeenAt, lastSeenAt (datetime)
├── delete_status, created_at, updated_at

games_orders                             ← every real-money order
├── id, gameKey
├── remoteOrderId (varchar 64, the game's UUID)   ← UNIQUE (gameKey, remoteOrderId)
├── remotePlayerId
├── store ('google_play' | 'steam'), orderKind ('item' | 'remove_ads')
├── productId, itemSlug, itemName, itemCategory
├── priceCents (int unsigned), currency (char 3)
├── orderStatus enum('pending','completed','cancelled','refunded'), isTestPurchase (boolean)
├── storeOrderId, orderedAt, completedAt, remoteUpdatedAt
├── ecomOrderId (→ ecom_orders.id), ecomStatus (game status the ecom order last reflected),
│   ecomLoggedAt, ecomPhpAmount (decimal 15,2), ecomRate (decimal 10,4), ecomError
├── delete_status, created_at, updated_at

games_sync_states                        ← UNIQUE (gameKey, dataType)
├── id, gameKey, dataType ('players','activity','orders','ecom','acumbamail','analytics')
├── cursorValue (players/orders: newest updated_at kept, ISO 8601 UTC; activity: next day to ask for, Y-m-d UTC)
├── resumeCursor, resumePage           ← where an unfinished run carries on
├── lastStatus enum('running','ok','partial','failed','skipped'), lastMessage, lastCount, remoteTotal, failCount
├── lastRunAt, lastSuccessAt, delete_status, created_at, updated_at

games_settings                           ← UNIQUE (gameKey, settingKey); key/value
├── id, gameKey, settingKey, settingValue (text), created_at, updated_at
    keys: analytics (JSON, never secrets), analyticsFetchedAt, analyticsPushedAt,
          analyticsPushStatus, analyticsPushMessage, usdToPhpRate, lastRunAt, lastRunBy
```

**Model Mapping**: `GamePlayer` → `games_players`, `GamePlayerActivity` → `games_player_activity`, `GameOrder` → `games_orders`, `GameSyncState` → `games_sync_states`, `GameSetting` → `games_settings` (all extend `BaseModel`)

**Tupad Run (`gameKey = 'tupad'`, 2026-12-30, migration `2026_12_30_100000_tupad_run_game.php`)**: written by the app itself through `/api/tupad/v1` (`TupadGame`), not by `games:sync`; days are Philippine days.

```
games_players (added columns, all nullable or 0; Salpakan rows leave them empty)
├── deviceId (varchar 64)               ← the phone's own random id; the player made on its first start
├── googleSub (varchar 64)              ← Google's account id once signed in
├── apiTokenHash (varchar 64, sha256)   ← the app's bearer token, looked up by hash
├── apiTokenEnc (text, encrypted)       ← the same token, so another phone of the account gets it
├── appVersion, characterKey ('boy' | 'girl')
├── levelReached, bestScore, totalScore, trashCollected, moneyEarned, secondsPlayed, adsShown
└── saveJson (mediumtext), saveUpdatedAt  ← the cloud save (hidden from toArray, with the token columns)
    signUpMethod 'device' | 'google'; gamesPlayed = runs, wins = cleared, losses = caught

games_player_activity: + adsShown        (matchesPlayed = runs, matchesWon = cleared)

games_runs                               ← one row per run, as the app reported it
├── id, gameKey, remotePlayerId, level, mapKey, result enum('cleared','died','quit'), caughtBy
├── score, trash, money, seconds, characterKey, platform, appVersion
├── isFlagged (boolean)                 ← score too big for its time: kept, never ranked
├── endedAt, delete_status, created_at, updated_at

games_ad_daily                           ← UNIQUE (gameKey, statDate, placement, platform) 'games_ad_daily_unique'
├── id, gameKey, statDate (date), placement ('app_open','run_start','death','next_level'), platform
├── shown, failed, created_at, updated_at
```

`GameRun` → `games_runs` (scope `counted()` = not flagged), `GameAdDaily` → `games_ad_daily`. games_settings keys for `tupad`: `ads` (JSON), `adsSavedAt`.

**Writes into e-commerce**: completed/refunded, non-test game orders become `ecom_orders` rows (`orderNumber` = `SAL-{remoteOrderId}`, unique, so never twice; `usersId` 0 = "System"; `shippingStatus` `not_applicable`; `paymentMethod` `online_payment`; `paymentVerificationStatus` `not_required`; `created_at` = when paid) with one `ecom_order_items` row (`productStore` = "Salpakan Tactics!", `productType` `access`), an `ecom_order_audit_logs` entry, the store row in `ecom_product_stores` (made once), and for refunds a processed full `ecom_refund_requests` + `ecom_refund_items` pair.

### 2.5c Streamr Module (`streamr_*`, 2026-11-20; removed 2026-12-22, tables kept)

Streamr was removed on 2026-12-22 (codebase-architect §10.6; Meetly is the SaaS kept). Every table below was kept with its data, but nothing reads or writes them any more: the models, services, API and pages were removed. Its orders stay in `ecom_orders` as ordinary `STR-` orders (no Dashboard > Reports section counts them; their receipt pictures pointed at the removed `/streamr-proofs`, the bytes are still in `streamr_payment_proofs.bytes`). What follows is how they were written.

Tables of the Streamr module (Streamr itself has its own database and never reads these; it calls `/api/streamr/v1`). One migration, `2026_11_20_100000_create_streamr_module_tables.php`, every create behind `hasTable`; `streamr_payment_proofs.bytes` is widened to LONGBLOB on MySQL/MariaDB only. Times are Asia/Manila wall-clock (Streamr sends ISO 8601 with an offset; `StreamrTime` converts). Shared by all admins: no `usersId`.

```
streamr_clients                          ← one row per Streamr user; the snapshot Streamr pushes (newest snapshotAt wins)
├── id, streamrUserId (UNIQUE), email (index), firstName, lastName, phone, role, accountStatus
├── storeId, storeName, storeHandle (index), storeUrl, customDomain
├── planKey, planName, planPrice (15,2), subscriptionState ('active','grace','expired','suspended','none'),
│   startsAt, expiresAt, graceUntil, isLifetime     ← INDEX (subscriptionState, expiresAt) streamr_clients_state_idx
├── planCredits, purchasedCredits, availableCredits, planCycleEndsAt
├── totalPaid, ordersCount, lastOrderNumber, livesCount, liveMinutes, leadsCount, productsCount, openTickets, notesCount, storageBytes
├── recentNotes (json, ≤ 3), snapshot (json, the full snapshot), crmClientId (→ clients_all_database.id)
├── registeredAt, lastLoginAt, lastLiveAt, snapshotAt, syncedAt
└── delete_status enum, timestamps        ← INDEX (delete_status, registeredAt) streamr_clients_list_idx

streamr_client_actions                   ← actions sent to Streamr from Streamr > Clients
├── id, uuid (UNIQUE, the Idempotency-Key), streamrUserId, action, payload (json; payload.retry_of on a retry)
├── requestedBy (users.id), requestedByName, status ('sent','applied','failed'), httpStatus, result (json), error
└── durationMs, attempts, delete_status, timestamps

streamr_orders                           ← Streamr's identity of each /ecom-orders order
├── id, uuid (UNIQUE), orderNumber (UNIQUE, STR-…), ecomOrderId (UNIQUE → ecom_orders.id), streamrUserId
├── kind ('plan','credits'), itemKey, sku, variantName, total, method ('manual_gcash','manual_maya','manual_bank')
└── crmClientId, aiVerdict, aiScore, autoApproved, decidedBy ('ai','streamr_admin'), proofsCount, delete_status, timestamps

streamr_payment_proofs                   ← each receipt sent (n = 1..3), UNIQUE (orderNumber, n)
├── id, uuid (UNIQUE), streamrOrderId, orderNumber, n, ecomPaymentId (→ ecom_order_payments.id)
├── kind ('image','pdf','ref'), name, mime, size, sha256 (index), bytes (LONGBLOB — never on a public disk)
├── reference, refKey (normalised, index), aiVerdict, aiScore, aiReport (json + rechecks[]), aiCheckedAt
└── submittedAt, delete_status, timestamps

streamr_desk_tickets                     ← UNIQUE uuid, UNIQUE ticketNumber (SR-YYYY-NNNN, from Streamr)
├── streamrUserId, clientName, clientEmail, storeName, subject, category, priority, status ('open','answered','closed')
├── lastMessageAt, lastMessageBy, adminUnread, clientUnread, adminReadAt, statusChangedAt, statusChangedBy
└── origin, delete_status, timestamps     ← INDEX (status, lastMessageAt)

streamr_desk_messages                    ← id is the cursor of GET /support/updates
├── uuid (UNIQUE), ticketId, ticketUuid, kind ('message','status'), authorType, authorId, authorName
├── origin ('streamr','mother'), body (mediumtext), bodyFormat ('text','html'), attachments (json), isInternal, meta (json)
└── pulledAt (mother rows: when Streamr received it), delete_status, timestamps

streamr_settings                         ← UNIQUE settingKey; key "pay" (JSON). Never secrets.
streamr_api_requests                     ← request log for Link status: direction, method, path, status, errorCode,
                                           durationMs, requestId, idempotencyKey, ip, note, created_at (no bodies; 30 days)
```

**Model Mapping**: none (`StreamrClient`, `StreamrClientAction`, `StreamrOrder`, `StreamrPaymentProof`, `StreamrDeskTicket`, `StreamrDeskMessage`, `StreamrSetting`, `StreamrApiRequest` were removed 2026-12-22)

**Wrote into e-commerce** (`StreamrOrderWriter`, removed, per Streamr purchase): `ecom_orders` (`orderNumber` `STR-…`, `usersId` 0, `orderStatus` pending, `shippingStatus` `not_applicable`, `paymentMethod` `manual_gcash`/`manual_maya`/`manual_bank`, `paymentVerificationStatus` pending, `paymentScreenshot` NULL), one `ecom_order_items` row (`productStore` = "Streamr", `productType` `access`, `variantSku` `streamr:plan:…` / `streamr:pack:…`), one `ecom_order_payments` row (pending, `screenshot` = `streamr-proofs?order=…&n=…`, `verificationNotes` = the AI's reading), audit rows `order_created`, `payment_details_submitted`, `ai_receipt_check`, the CRM client (`clients_all_database`, by email) and the store row (made once). When Streamr approved it: the payment verified with an invoice number/token and the order verified + complete (guarded query-builder updates; audit `payment_verified` + `status_change`).

---

### 2.5d LinkedIn Module (`linkedin_*`, 2026-11-28)

The admin's own LinkedIn marketing (see codebase-architect §10.7). One migration, `2026_11_28_100000_create_linkedin_module_tables.php`, every create behind `hasTable`. Per admin: every table has `usersId`; camelCase columns; `delete_status` enum. Times are Asia/Manila wall-clock.

```
linkedin_settings      ← one row per admin (usersId unique): agentTokenHash (sha256 of the extension key) + agentTokenHint,
                         agentLastSeenAt/Version/State/Message, me* (own profile as the extension read it), outreachEnabled,
                         commentsEnabled(+At), limits (daily/weekly invites, messages, replies, searches, withdraws, min/maxDelaySeconds),
                         activeDays "1,2,3,4,5" + activeFrom/To "HH:MM", withdrawAfterDays, check intervals, nextActionAt, pausedUntil +
                         pauseReason, invitesPausedUntil, notesBlockedUntil, engage* (engageEnabled, dailyCommentMin/Max, dailyPostChecks,
                         engageMaxPostAgeDays, engageApproval auto|review, engageLike, engageInstructions, engageServices text, engageMention always|fits|off), dayOffChance, dailyPlan JSON, last*CheckAt, li* (UNUSED since posting was removed 2026-12-02: liClientId, liClientSecret
                         ENCRYPTED, liAccessToken ENCRYPTED, liTokenExpiresAt, liMemberId, liApiVersion "YYYYMM"), ai* (aiApiKey ENCRYPTED)
linkedin_templates     ← kind invite_note | message | comment_reply; body with merge fields
linkedin_campaigns     ← status draft|active|paused|done; searchUrl (LinkedIn people / Sales Navigator search), searchKeywords/Title/
                         Network, excludeKeywords, maxProspects, nextSearchPage, searchExhausted, invite/message/followupTemplateId,
                         sendWithoutNote, messageDelayHours, followupDelayDays, engageMode off|before|after|both, lastInviteAt;
                         2026-12-15 (migration 2026_12_14_170200): a campaign row is now the SEARCH RECORD of a search flow:
                         flowId (index linkedin_campaigns_flow_idx; status active only while that flow is on and searching),
                         engageWhileOff bool (the comment flow keeps commenting on its people while the flow is off;
                         LinkedinCampaign::scopeCommentable). The campaigns page is gone; rows with no flowId are moved by
                         LinkedinFlowConversion
linkedin_prospects     ← unique (usersId, profileId "ACoAA…"); status new|invited|connected|messaged|followed_up|replied|skipped|
                         failed|withdrawn; invitedAt, connectedAt, messagedAt, followedUpAt, repliedAt, conversationUrn, attempts,
                         lastError, lockedUntil (held by a leased step), postsCheckedAt / lastEngagedAt (Engage)
linkedin_posts         ← source linkedin (synced own posts; axis = written here before 2026-12-02); status draft|scheduled|publishing|published|failed; media JSON [{path,name,mime,size}]
                         on the public disk; postUrn (official API), activityUrn (feed), socialDetailUrn (where comments are read);
                         stats; commentsSeenCount/commentsDirty; autoReply
linkedin_reply_rules   ← priority (lowest first), matchType any|keywords, replyMode template|ai, approval review|auto, likeComment, dmBody
linkedin_comments      ← unique (usersId, commentUrn); status new|held|queued|replied|skipped|failed; ruleId, replyText, replyUrn,
                         likeIt, dmText/dmStatus (queued|sent|skipped|failed)
linkedin_engagements   ← Engage: unique (usersId, activityUrn); a target customer's post (postText, postedAt, authorName) and the
                         comment made on it; status held|queued|commented|skipped|failed, commentText, commentUrn, likeIt/liked;
                         prospectId (a campaign person) or contactId (one of the admin's connections, 2026-12-02);
                         2026-12-08 replies under the comment: repliesCheckAt, repliesCheckedAt, repliesChecks, repliesMissed, replyCount
linkedin_engage_replies← 2026-12-08: a reply under the admin's Engage comment; engagementId, commentUrn, threadUrn, author
                         (ProfileId/PublicId/Name/Headline), body, repliedAt; status held|queued|replied|skipped|failed, statusNote,
                         replyText (the answer), likeOnly (emoji), likeIt/liked, dueAt, answeredAt, answerUrn, attempts, lastError,
                         lockedUntil. Settings: engageReplies (default on)
linkedin_contacts      ← 2026-12-02: the admin's own 1st-degree connections read by the extension; unique (usersId, profileId);
                         publicId, firstName, lastName, headline, connectedAt, postsCheckedAt, lastEngagedAt, lockedUntil, delete_status.
                         Settings: engageContacts (default on), contactsStart (next page offset), contactsSyncedAt
linkedin_activity      ← one row per thing done/seen (type, summary, meta JSON, occurredAt): the reports and the limit counters
linkedin_agent_tasks   ← each step handed to the extension: type, subjectType/Id, payload, status leased|done|failed|expired,
                         result (lists summarised as counts), errorCode/error
linkedin_flows         ← 2026-12-14 Flows (migration 2026_12_14_170000_create_linkedin_flows): name, status off|on (OFF by default),
                         graph (longText, the shared builder's JSON v1), aboutMe, replyRule continue|stop|goto + replyTarget,
                         source (starter key), switchedOnAt; index (usersId, status);
                         2026-12-15 kind people|posts (posts = the one "Comment on people's posts" flow per admin, what Engage was:
                         its steps are built from linkedin_settings.engage* each time, no runs). Settings: flowsConvertedAt
                         (when this admin's campaigns and Engage were moved into flows; the move's marker)
linkedin_flow_runs     ← one person's way through one flow: flowId, profileId, activeKey (UNIQUE "usersId:profileId" while live, null
                         when finished: one live flow per person), source campaign|search|contact|commenter, prospectId, contactId, publicId,
                         name, headline, status active|approval|needs_you|done|stopped, currentNodeId/currentKind, nodeEnteredAt,
                         waitUntil, nextAt, visits (loop guard), attempts, invitedAt, connectedAt, conversationUrn, lastSentAt,
                         sentCount, replyText/replyAt/replyPending, postUrn/postText/postAt + finds, engagementId, commentId, stage,
                         note, endReason, startedAt, finishedAt
linkedin_flow_events   ← the per-person timeline and the per-step numbers: flowId, runId, nodeId, kind, type enter|step|wait|done|
                         sent|reply|branch|approval|skipped|notice|error|end, branch, summary, detail JSON, seenAt (notices)
linkedin_flow_actions  ← one LinkedIn step per visit, never twice: visitKey UNIQUE, runId, nodeId, kind view_profile|follow|find_post|
                         like_post|comment_post|connect|withdraw|message|ai_reply|reply_comment, status approval|ready|leased|done|
                         unknown (answer lost: most likely done, never handed out again)|skipped|failed|cancelled, text, aiWritten,
                         reason (the AI's choice), activityUrn, engagementId, commentId, taskId, dueAt, leasedAt, approvedAt, doneAt,
                         attempts, lastError, note. Also: linkedin_prospects.flowRunId, linkedin_engagements.flowRunId,
                         linkedin_settings.flowRepliesCheckAt
linkedin_my_stats      ← 2026-12-14 (migration 2026_12_14_170100_create_linkedin_my_stats): the admin's own follower / connection
                         counts, one row per day (unique usersId+statDate), via api|page, readAt. Settings: myFollowers,
                         myConnections, myStatsAt, myStatsTriedAt, myStatsNote. Each read also fills today's studio_account_stats row
                         (followers) of every Studio "linkedin" account of the same admin (Page growth)
```

### 2.5e Studio Module (`studio_*`, 2026-11-29)

Record / upload / AI-make, edit and schedule social videos and photos (see codebase-architect §10.8). One migration, `2026_11_29_100000_create_studio_module_tables.php`, every create behind `hasTable`; it seeds the 3 brands and 4 themes the first time. camelCase columns, `delete_status` enum, Asia/Manila wall-clock times. **Shared** (company infrastructure, `usersId` = who added): settings, themes, brands, accounts. **Per admin** (`usersId`, `forUser`): media, uploads, projects, AI jobs, posts (targets scope through their post).

```
studio_settings      ← key/value: settingKey unique, settingValue (ENCRYPTED when isSecret). Keys: app.{meta|google|tiktok|linkedin|x}.id
                       / .secret, app.meta.version (v27.0), app.linkedin.version (YYYYMM), ai.{openai|gemini|claude}.key,
                       ai.text.provider / ai.text.model, ai.openai.imageModel, ai.gemini.imageModel, ai.gemini.videoModel
studio_themes        ← themeKey unique (anee, dragonscale, salpakan, johntugare), colors JSON (primary, accent, text, card, cardText,
                       label, labelText, stroke), headingFont/bodyFont (config studio.fonts), triviaLabel, radius, logoPath,
                       style JSON (card classic|glass|pop|pro|arcade|facets, emoji, shadow, glow, showLogo, cardOpacity), sortOrder
                       (salpakan = arcade, Lilita One/Fredoka, logo studio-app/brands/sal-emblem.png: 2026_12_01_100000)
                       (johntugare = facets since 2026-12-24, Playfair Display/Inter, AI INSIGHT, navy #171a37 card, sun #ffd84d, pink
                       #ff7aa5: 2026_12_24_700000; was pro, Raleway, logo studio-app/brands/jt-plane.png: 2026_11_30_600000)
                       (dragonscale = pop, Lilita One/Fredoka, logo studio-app/brands/dsg-mark.png: 2026_11_30_500000)
                       (anee = glass, Instrument Sans/Nunito Sans: migration 2026_11_30_200000_anee_glass_theme;
                       logoPath may name a file shipped in public/, "studio-app/brands/anee-mark.png": 2026_11_30_300000/400000)
studio_brands        ← brandKey unique (aneeio, johntugare, dragonscalegames; fridaytechtambayan 2026_12_09_400000), name, website, themeId, logoPath, description (for
                       the AI), defaultHashtags, sortOrder, platforms JSON (2026-12-09: the platforms the company posts to; null =
                       config studio.brand_platforms: personal_keys [johntugare] → fbprofile, instagram, linkedin; others → facebook,
                       instagram, youtube, tiktok, linkedin (the admin's own profile, since 2026_12_09_500000), pinterest, reddit;
                       read with StudioBrand::platformKeys(), which drops platforms turned off, X and linkedin_page). Migration
                       2026_12_09_300000_studio_platforms_per_company (also cancels X's scheduled/draft targets, and posts left with
                       nothing else); 2026_12_09_500000_studio_linkedin_profile_for_all (linkedin_page -> linkedin in own lists,
                       cancels waiting LinkedIn Page targets, copies the connected profile to every company on LinkedIn)
studio_accounts      ← brandId + platform facebook|instagram|youtube|tiktok|linkedin (profile; the SAME sign-in copied to a row per
                       company, StudioPlatforms::shareAccount)|linkedin_page (off)|pinterest (one row per
                       board)|fbprofile|reddit (one row per subreddit; these two have no token: the Sharer extension posts them)|x
                       (off), externalId (Page id, IG user id, channel id, open_id, member sub, organization id, board id, X user
                       id), name/username/avatarUrl/profileUrl, accessToken + refreshToken ENCRYPTED, tokenExpiresAt /
                       refreshExpiresAt, scopes, meta JSON (IG/FB: pageId, pageName; app = the app that signed it in when not
                       its platform's own, e.g. "instagram" for Instagram Login; Pinterest: boardName, privacy, public, userId,
                       sandbox, boardOwner, note; reddit: subreddit, username, postAs, gapDays, flair, notes), status connected|expired|error,
                       lastError, lastUsedAt, connectedAt. A fbprofile/reddit target waits in processing {via: extension, step, tries}
studio_media         ← kind video|image|audio, source record|upload|ai|export|library|voiceover, name, path (public disk,
                       studio/{usersId}/Y/m/<random>.<ext>), mime, sizeBytes, width/height/durationMs, thumbPath, status
                       uploading|ready|generating|failed, projectId (exports/voiceovers), meta JSON (prompt, provider, model,
                       license, attribution (CC BY credit line, or one typed in: action credit), openverseId | kevinId (Kevin MacLeod's
                       ISRC), beat {style, seed, bpm, key} (music written in the browser), attributions[] on exports, presetKey, originalName, purgedAt (the bytes were removed by studio:media-purge 30 days
                       after a delete; a deleted row's updated_at is its deletion time))
studio_uploads       ← a chunked upload: uploadKey unique, driver s3|local, path, s3UploadId, parts JSON [{PartNumber, ETag}],
                       chunkSize (5 MiB), totalBytes, receivedBytes, nextPart, status open|done|aborted, expiresAt (24 h)
studio_projects      ← name, presetKey (config studio.presets or custom), width/height/fps/maxSeconds, timeline LONGTEXT JSON
                       (≤ 2 MB; the editor's tracks/items, see codebase-architect §10.8), durationMs, thumbPath, brandId, themeId,
                       lastExportId, lastOpenedAt, kind video|design (migration 2026_11_29_200000; a design keeps its layers in timeline)
studio_ai_jobs       ← kind image|video, provider openai|gemini, model, prompt, params JSON (width, height, seconds, resolution),
                       externalId, status queued|running|done|failed (claimed queued→running by one conditional update),
                       progress, error, attempts, startedAt/finishedAt, mediaId (the "generating" media row)
studio_posts         ← brandId, mediaId, title (internal), caption, scheduledAt, status draft|scheduled|publishing|published|partial|
                       failed|canceled (StudioPost::refreshStatus() sums the targets), publishedAt
studio_post_targets  ← postId + accountId + platform, status draft|scheduled|publishing|processing|published|failed|canceled,
                       caption (own, else the post's), options JSON (per platform: see StudioSchedulerController::OPTIONS),
                       scheduledAt (COPIED from the post: the publisher reads only this), externalId/externalUrl, processing JSON
                       (what an unfinished publish waits on), attempts, lastError, nextCheckAt, publishedAt,
                       metrics JSON {views, reach, likes, comments, shares, saves} + metricsAt, metricsNextAt, metricsNote
                       (migration 2026_12_02_810000; read back by StudioInsights)
                       Best time / Priority: studio_posts.autoTime, autoDay, priority and studio_post_targets.autoTime,
                       priority, timeReason; `priority` (bool, default 0) = a "Priority (AI picks)" post (migration
                       2026_12_17_500000_studio_posts_priority, hasColumn-guarded): its time stays (the daily re-pick skips it)
studio_account_stats ← 2026-12-09 Page growth: one row per account per statDate (unique accountId+statDate); usersId, brandId,
                       platform, followers, pageLikes (FB Page likes / TikTok likes received), following, posts, totalViews
                       (YouTube), insightsDate + dayViews/dayReach/dayEngagements (the day before), note, attempts, readAt,
                       nextTryAt, delete_status. Migration 2026_12_09_100000_create_studio_account_stats. LinkedIn (profile)
                       rows are written by the LinkedIn extension's daily read since 2026-12-14 (LinkedinMyStats::toStudio)
studio_share_settings ← one per admin (usersId unique): enabled, reviewFirst, brandIds JSON (null = all), delayMin/delayMax
                       (minutes after the Page post), dayStart/dayEnd ('HH:MM' Manila), dailyMax, voice (for the AI),
                       activeSince (older Page posts are never shared), agentTokenHash (sha256 of fbs_…)/Hint, agentSeenAt,
                       agentVersion, agentState ok|logged_out|challenge, agentMessage, testUrl/testRequestedAt/testStartedAt/
                       testResult JSON ("try it without posting") (migration 2026_12_02_800000)
studio_profile_shares ← usersId, postId, targetId (the Facebook Page target, UNIQUE), brandId, postUrl, caption (AI words),
                       status writing|review|ready|sharing|shared|failed|unsure|skipped, dueAt, startedAt, sharedAt,
                       attempts, aiAttempts, lastError
```

### 2.6 System/Legacy Tables

```
customers (Skote Demo - may be unused)
├── id (PK, bigint unsigned)
├── username (varchar 250, nullable)
├── email (varchar 250, nullable)
├── phone (varchar 250, nullable)
├── address (varchar 250, nullable)
├── rating (double, nullable)
├── balance (double, nullable)
├── joining_date (date, nullable)
├── created_at (timestamp)
└── updated_at (timestamp)

access-token (Legacy - hyphenated name; only /api/check-process read it, removed 2026-12-15: kept, unread)
├── id (PK, int)
├── userid (int) ← FK to users.id
└── token (text)

main-account (Legacy - hyphenated name)
├── [structure unavailable - legacy table]

domain_access
├── id (PK, int)
└── domainName (int) ← Domain identifier

failed_jobs (Laravel Queue)
├── id (PK, bigint)
├── uuid (varchar, unique)
├── connection (text)
├── queue (text)
├── payload (longtext)
├── exception (longtext)
├── failed_at (timestamp)

migrations (Laravel)
├── id (PK, int)
├── migration (varchar)
└── batch (int)
```

### 2.5e+ Studio groups, links and flows (2026-12-04)

Migration `2026_12_04_100000_create_studio_groups_and_links`: `studio_fb_groups` (usersId, brandId, name, url, fbGroupId, notes, status active|paused, membership unknown|member|not_member|requested, needsApproval, privacy, memberCount, checkedAt, checkError, lastSharedAt, sharesCount, sortOrder), `studio_group_shares` (usersId, brandId, groupId, postId, targetId, postUrl, text, linkId, status writing|review|ready|sharing|pending|published|declined|failed|unsure|skipped, dueAt, startedAt, sharedAt, publishedAt, permalink, attempts, aiAttempts, lastError, nextCheckAt, checks, metrics {reactions, comments, shares, views, day: {N: {...}}}, metricsAt, nextMetricsAt, metricsReads), `studio_short_links` (code unique, usersId, brandId, postId, targetId, groupShareId, profileShareId, channel, originalUrl, targetUrl, utm, clicks, uniqueClicks, lastClickAt), `studio_link_clicks` (linkId, clickedAt, ipHash, country, device, os, browser, referrerHost, isBot, isUnique; no timestamps). Columns added: `studio_share_settings` groupsEnabled/groupsDailyMax/groupsGapDays/groupsReviewFirst/groupsLink/groupsMinGapMinutes/metricsDays; `studio_profile_shares` permalink/linkId/metrics/metricsAt/nextMetricsAt/metricsReads; `studio_post_targets.publishedCaption`. Settings keys `links.enabled`, `links.utm`, `links.base` in `studio_settings`.

Migration `2026_12_08_300000_create_studio_group_finder` (finding and joining groups; guarded with hasTable/hasColumn): `studio_group_searches` (usersId, brandId, term ≤120, status active|paused, lastSearchedAt, searches, found, lastFound, lastSeen, lastError ≤500, delete_status). `studio_fb_groups` gains source (manual|finder, default manual), searchId, postsWeek, joinStatus (indexed; null = never handled by the finder, else queued|joining|unsure|requested|joined|skipped|failed|unjoinable), joinStartedAt, joinRequestedAt, joinAttempts, joinError ≤500, joinAnswers json [{q,a}], unjoinableAt. `studio_share_settings` gains joinEnabled (true), joinDailyMax 3, joinSearchesPerDay 2, joinGapMin 45, joinGapMax 150, joinMinMembers 1000, joinMaxMembers null, joinPrivacy 'any', joinMinPostsWeek 1, joinSkipWords ≤500, joinAnswer (true), joinAbout text, joinNextAt.

Migration `2026_12_27_100000_studio_group_finder_batches` (Group finder in batches per company; guarded): `studio_group_finder_batches` (usersId, brandId, name ≤120, status draft|running|paused|done (indexed, default draft), dailyMax 3, searchesPerDay 2, gapMin 45, gapMax 150, minMembers 1000, maxMembers null, privacy any|public|private, minPostsWeek 1, skipWords ≤500, answer (true), about text, repeatDays 7 (0 = once), nextAt, startedAt, pausedAt, finishedAt, lastRunAt, finishReason ≤255, delete_status). `studio_group_searches.batchId` and `studio_fb_groups.finderBatchId` (nullable, indexed). Its `up()` moves every earlier search word into one anee.io batch "Earlier search words" per admin (settings from the old `studio_share_settings.join*`, kept), sets their brandId to anee.io, and points the finder's groups at it (their brandId unchanged); idempotent (only rows with no batch). `studio_share_settings.joinNextAt` is now the account-wide gap between any two finder steps.

Migration `2026_12_16_200000_create_studio_group_campaigns` (hasTable/hasColumn-guarded): `studio_group_campaigns` (usersId, brandId, name ≤120, status draft|running|paused|ended (string 10), groupMode auto|pick, groupIds json, autoCount tinyint (5), postMode newest|pick, targetIds json (studio_post_targets ids, in order), postDays smallint (14), dailyMax tinyint (3), gapDays tinyint (2), brief text, endsAt, startedAt, pausedAt, endedAt, delete_status; index usersId+status, brandId) and `studio_group_shares.campaignId` (nullable, indexed; the campaign that planned the share). Shares a campaign took back are `skipped` with `errorCode` = `campaign_held`.

Migration `2026_12_23_600000_create_studio_share_engagements` (hasTable-guarded): `studio_share_engagements` (usersId, shareType group|profile (string 8: studio_group_shares / studio_profile_shares), shareId, kind comment|reaction|share (string 8), itemKey string 64 (`c<comment id>`, `p<person key>`, else `h<sha1>`), personKey ≤ 80, name ≤ 190, profileUrl ≤ 500, reaction like|love|care|haha|wow|sad|angry (nullable), text (a comment's words), isReply, hasMedia, likes (a comment's reactions), whenText ≤ 40 (as Facebook showed it), url ≤ 500 (the comment's own link), firstSeenAt, lastSeenAt, delete_status, timestamps; unique shareType+shareId+kind+itemKey `studio_share_eng_item`, index usersId+shareType+shareId). What the Sharer extension 1.11.0 reads under a share besides its numbers (`StudioShareEngagements`). A share's `metrics` json also gets `kinds` ({like: n, …}), `detailsAt` (when the comments were last read) and, while a "Read again" waits, `asked`.

### 2.5e++ Studio Post library (2026-12-07)

Migration `2026_12_07_100000_create_studio_post_library` (hasTable-guarded): `studio_post_pillars` (shared: usersId nullable = who added it, pillarKey unique, name, description, icon (boxicons), color, sortOrder; seeded educational, critical_opinion, amazing_share, quotes, tips, stories, questions, myth_fact), `studio_library_posts` (per admin: usersId, brandId, pillarId, title, template (a `lib*` design template), words JSON {label, headline, sub, quote, name, quoteType, points[]}, thinking, sources JSON, alt, photoMediaId → studio_media, photo JSON (provider, url, pageUrl, title, creator, license by|cc0|pdm, licenseVersion, licenseUrl, credit, attribution, status pending|fetching|ready|failed|replaced, tries, nextAt, error), source starter|manual|copy, seedKey (the ready-made post's key; never loaded twice per admin), timesScheduled, lastScheduledAt), `studio_library_files` (one per platform: postId, platform, sizeKey, caption, projectId → the design project once opened in the Post designer, mediaId + lastPostId + lastScheduledAt from the last schedule). `studio_media.source` gains `stock` ("Free photo"; meta sourceUrl, sourceHash, provider, pageUrl, creator, license, credit, attribution only for CC BY). Ready-made posts live in `database/data/studio-library/<brandKey>/batch-NN.json` and `celebrations-N.json`; fingerprints of their earlier versions in `database/data/studio-library-history/<brandKey>.json`. Migration `2026_12_08_100000_add_studio_post_celebrations` (guarded) adds the `ph_celebrations` pillar ("PH celebrations", bx-party, #fd7e14) and `studio_library_posts.occasion` (string 30, nullable: a key of `config('studio.library.occasions')`).

### 2.5e+++ Studio swipe file (2026-12-16)

Migration `2026_12_16_300000_create_studio_swipe_file` (hasTable-guarded): `studio_swipe_categories` (usersId, name ≤60, color string 7 (#RRGGBB), sortOrder, delete_status; index usersId+delete_status), `studio_swipes` (usersId, categoryId nullable (a deleted category leaves it null), platform ≤20 (facebook, instagram, linkedin, x, tiktok, youtube, reddit, pinterest, threads, web), url ≤1000 (cleaned: `StudioSwipes::cleanUrl`), urlKey char 64 (sha256 of the address, or of the words when there is none; cleared when the save is removed, so the post can be saved again), pageUrl ≤1000, authorName ≤190, authorUrl ≤1000, title ≤300, text mediumtext, note text, mediaType ≤20 (text, image, photos, video, link), mediaUrl ≤1500 (https only), shotPath ≤300 (the screenshot, `StudioStorage` under `swipes/`), shotWidth / shotHeight smallint, postedAt, stats json (likes, comments, shares, reposts, views, saves, score), savedFrom ≤12 (button, menu, popup, shortcut, page), delete_status, timestamps; indexes usersId+delete_status+created_at, usersId+categoryId, usersId+urlKey) and `studio_swipe_settings` (usersId unique, agentTokenHash char 64 unique (sha256 of the `sws_` key), agentTokenHint (last 4), agentSeenAt, agentVersion, delete_status). Models `StudioSwipe`, `StudioSwipeCategory`, `StudioSwipeSetting`.

### 2.5e++++ Studio link posts and My writing (2026-12-18)

Migration `2026_12_18_100000_studio_link_posts_and_custom_writing` (hasTable/hasColumn-guarded): `studio_posts.link` json nullable after caption (a link post: {url, title, description, image, site, kind page|youtube, videoId}, read by `StudioLinkPreview`; `StudioPost::linkData()`), `studio_posts.custom` boolean default 0 after priority (the admin wrote it), `studio_library_posts.custom` boolean default 0 after format, and `studio_voice_samples` (the AI writer's library of the admin's own posts: usersId (index), brandId nullable, platform string 30 nullable (null = the post's main caption / any platform), text mediumtext, textHash char 40 nullable (sha1 of the lowercased words, spaces collapsed: kept once per admin), source string 20 default 'manual' (post | library | manual: `StudioVoiceSample::SOURCES`), sourceId nullable (the studio_posts / studio_library_posts id), words unsigned int, delete_status, timestamps; indexes usersId+delete_status, source+sourceId, usersId+textHash). Model `StudioVoiceSample`; the notes the AI writes from them are `studio_settings` keys `voice.notes`, `voice.notesAt`, `voice.notesFrom`, `voice.stale`. See codebase-architect §10.8 "Link posts, Text only, styled letters, emoji, Custom / My writing".

### 2.5f Meet Module (`meet_*`, removed)

Meet was removed on 2026-12-14; its meet_* tables were kept with their data (no models or code read them; migrations `2026_12_02_900000_create_meet_tables` and `2026_12_05_100000_add_edit_to_meet_recordings` stay): meet_rooms, meet_participants, meet_signals, meet_messages, meet_captions, meet_recordings, meet_clips. Its recordings and clips are still `studio_media` rows with `source = 'meet'` ("Meeting" in `StudioMedia::SOURCES`; new uploads can no longer use that source), and its settings stay unread in `studio_settings` under `meet.*`.

### 2.5g Lead Finder AI Flows (`outreach_flow*`, 2026-12-14)

Module migrations in `app/Modules/OutreachEngine/Database/Migrations` (hasTable/hasColumn-guarded). `2026_12_14_160000_create_outreach_ai_flows`:

- `outreach_flows` (usersId, name, status off|on, graph longText = the flow JSON v1, aboutOffer text (facts every AI step may use), replyRule stop|goto + replyTarget (step id) = what a reply at a step that does not handle replies does, weekends run|nosend|pause string(10) default run (Saturday and Sunday, Philippine time: run = as usual, nosend = its emails wait until Monday, pause = nothing runs; migration 2026_12_17_200000), sendTimes reading|hours string(10) default reading (reading = first emails and follow-ups go in the lead's reading time, `Services/Flows/SendTime`; hours = any time in the sending hours; migration 2026_12_17_300000), source (starter key / sequence / blank), switchedOnAt, delete_status).
- `outreach_flow_runs` (one lead in one flow: usersId, flowId, leadId, **activeLeadId UNIQUE** = the lead id while live, NULL once ended → one live run per lead, enforced by the DB; status active|approval|needs_you|done|stopped, currentNodeId, currentKind, nodeEnteredAt, waitUntil, nextAt, replyId (unhandled reply), lastReplyId, sentCount, lastSentAt, steps (loop guard), attempts, note ≤500, endReason, startedAt, finishedAt, delete_status).
- `outreach_flow_events` (per-lead timeline + per-step numbers: usersId, flowId, runId, leadId, nodeId, kind, type enter|step|sent|wait|reply|branch|draft|approved|skipped|mark|notify|blocked|error|end|opened (first open of a flow email, written by `OpenTracker`), branch, summary ≤500, detail JSON text (ai flag, reason, text), emailLogId, inboundId, draftId, seenAt (notices), delete_status).
- `outreach_flow_drafts` (every email a flow wants to send, before it goes: usersId, flowId, runId, leadId, nodeId, kind send|ai_reply, purpose first|followup|reply, templateId, replyToId (inbound it answers), threadMode reply|new, subject, body HTML, bodyText, aiWritten, branch / branchLabel / branchReason, status approval|ready|sending|sent|skipped|cancelled|failed, sendAfter, approvedAt, sentAt, emailLogId, attempts, error, delete_status).
- Columns added: `outreach_email_logs.flowId / flowRunId (indexed) / flowNodeId / flowDraftId` (which flow step sent it; after 160020 every sent / bounced log of a lead with a run is attached to its run; NULL = a deleted lead's old email, or an email an old release sent in the minute of the deploy, which `FlowSender` adopts or flags), `outreach_leads.flowStage` (string 60, set by a "Mark the lead" step).

`2026_12_14_160010_import_email_sequences_into_flows` (data only, ran on production with eafa1ee6): each account with enabled `outreach_email_templates` and no flow got an OFF flow "My Email Flow emails" built from its sequence (source `sequence`).

`2026_12_14_160020_fold_email_flow_into_flows` (data only, `Services/Flows/EmailFlowConversion`; idempotent; adds and drops no table or column; `down()` does nothing). Per account with settings and at least one switched-on template:
- the flow "Email Flow" (source `email_flow`): the untouched 160010 copy (still OFF, `created_at = updated_at`, no runs) is rebuilt from today's templates and renamed; an edited copy is left alone and a new flow is inserted. status `on` when `outreach_settings.outreachEnabled` was on. Its Start has `newLeads = false` when another flow was already on (that one keeps the new leads), `onlyVerified = false` (Settings decide, as before).
- every active lead with sent / bounced logs and no flow run gets one run in it: k emails sent → `sentCount = k`, at the step after its k-th Send (`FlowGraph::mainSends()`), `nodeEnteredAt` / `waitUntil` / `nextAt` from the last sentAt (an overdue follow-up goes at the next run), its logs get flowId / flowRunId / flowNodeId, and timeline events are written with the old dates. replied → `done` (+ a `reply` event); unsubscribed / bounced / failed / bad address / do-not-email list → `stopped`; k at the last email → waits "no reply after" days, then ends. A live lead still `uncontacted` / `queued` becomes `contacted`.
- Production check after deploy: one log line "[OutreachEngine] Email Flow moved into Flows" per account (usersId, flowId, flow none|found|reused|made, on, waiting, finished).

### 2.5h Lead Finder companies, mailboxes and the Inbox (2026-12-16)

Migration `2026_12_16_100000_add_companies_mailboxes_and_inbox` (module folder; every step guarded with `hasTable` / `hasColumn`):
- `outreach_companies` (usersId, businessKey ≤30 nullable (a key of `config/outreach.php` `businesses`; index usersId+businessKey; one active row per business per account, enforced in `CompaniesController::save`; migration 2026_12_17_000000 matched rows typed in before by name / website via `Businesses::guess`, NULL = none of ours), name ≤120, website, color #rrggbb (name, website and colour copied from the business), autoTag words|all|off, autoTagWords text, mailboxMode own|main, fromName, fromEmail, smtpHost / smtpPort / smtpUsername / smtpPassword (text, `Crypt` encrypted) / smtpEncryption tls|ssl|none, imapHost / imapPort / imapUsername / imapPassword (encrypted) / imapEncryption / imapFolder, dailySendCap (≤50, default 20), warmupEnabled, warmupStartCap, warmupIncrementPerDay, warmupStartedOn (set at the mailbox's first email), signature, smtpTestStatus / smtpTestError / smtpTestedAt, imapTestStatus / imapTestError / imapTestedAt, lastFetchAt / lastFetchError, sortOrder, delete_status, timestamps). Model `OutreachCompany`.
- `outreach_batch_companies` (usersId, batchId char 36 = `outreach_batches.batchId`, companyId, source auto|manual; unique (batchId, companyId)). Model `OutreachBatchCompany`; written only through `CompanyTagger`.
- `outreach_conversations` (one per lead per mailbox: usersId, leadId, companyId, mailbox `main` | `c{companyId}`, status open|done|moved, source handoff|reply|skip|manual, flowId / runId (the run that handed over), note ≤300, handedAt, lastMessageAt, movedToFlowId / movedRunId / movedAt, doneAt, delete_status; indexes (usersId, status, mailbox), (usersId, leadId)). Model `OutreachConversation`; opened / re-opened through `Services/Inbox/Conversations::open`. Migration 2026_12_17_100000 (`replied_paths_hand_over`) rewrote `outreach_flows.graph` End steps named "Replied (in your Inbox)" / "Handed to you" into `handoff` steps (same id) and added `reply` conversations for leads whose reply such an End had taken (in no live run, none for that mailbox yet).
- `outreach_flows.companyId` (nullable, indexed): the company the flow emails for (its mailbox). NULL = the main mailbox.
- `outreach_flow_runs.entry` new|moved, `movedFromRunId` (the run a lead was moved out of from the Inbox).
- `outreach_email_logs.mailbox` + `companyId`, `outreach_inbound_messages.mailbox` + `companyId` (mailbox default `main`, index (usersId, mailbox)): which mailbox sent / read it; the per-mailbox daily count reads the logs. IMAP UIDs of a company mailbox carry its prefix (`Mailbox::uidPrefix`), so two mailboxes' UID 5 never collide. Inbox replies I write are `outreach_inbound_messages` rows with direction outbound and no UID.
- Inbox as a mailbox (migration 2026_12_17_400000_inbox_folders_and_mail): `outreach_inbox_folders` (usersId index, name ≤60, color char 7 default #556ee6, sortOrder, delete_status, timestamps; model `OutreachInboxFolder`, `MAX_FOLDERS` 50, `COLORS`); `outreach_conversations.folderId` (nullable, index (usersId, folderId) `outreach_conversations_folder_idx`), `starred` (bool default false), `trashedAt` (nullable datetime: in the Trash; forgetting sets delete_status deleted), source also `composed` (a new email written in the Inbox); `outreach_inbound_messages.outKind` (string 10, outbound only: reply | new | forward; NULL on older rows = reply), `toEmail` (string 255: a forward's address), `ccEmails` (string 1000, ", "-separated). Contacts written to from the Inbox (or answered from Other mail) are `outreach_leads` with placeId `inbox:{usersId}:{sha1(email)}` and emailSource `inbox`.
- `outreach_sender_domains` (migration 2026_12_17_600000_create_outreach_sender_domains; Settings > DNS & DMARC): one row per sending domain per account (usersId, domain ≤190, unique (usersId, domain) `outreach_sender_domains_user_domain_unique`), mailProvider ≤20 (a `SenderDns::PROVIDERS` key), dnsHost ≤20 (a `SenderDns::DNS_HOSTS` key), dkimSelector ≤63 nullable (blank = the provider's), dmarcPolicy ≤10 none|quarantine|reject default none, dmarcPct tinyint default 100, dmarcReportEmail ≤190 nullable, checkedAt, checkResult longText JSON (spf / dkim (+selector) / dmarc / mx results, dmarcRecords and spfRecords: the TXT values there, null when they could not be read), delete_status, timestamps. Model `OutreachSenderDomain` (`POLICIES`, `PERCENTS` 10/25/50/100 offered, `tableExists()`). Shared by every mailbox on the domain.
- `outreach_email_logs.openTracked` (boolean default false, after openCount; migration 2026_12_17_210000): the email carried the open tracker's 1x1 picture (Settings > Sending `outreach_settings.trackOpens`, default on). `openedAt` (first open) / `lastOpenedAt` / `openCount` (from 2026_08_22_000080) are now written by `OpenTracker::record` from `GET /outreach-open?t={trackingId}`, only for sent logs with openTracked; open rates are out of delivered emails with openTracked.
- The sent and opened lists of a flow (2026-12-21, no schema change) read `outreach_email_logs` (subjectUsed, bodyUsed, mailbox, flowNodeId, openCount, openedAt, lastOpenedAt). The address an email went to is not stored: the lead's current one is shown.
- Data: leads that wrote back before and are not live in a flow each got one conversation in `main` (open if anything is unread or unanswered, else done); logged once as "[OutreachEngine] Inbox: N conversation(s) made from earlier replies."

- 2026-12-20: `outreach_settings.aiResearchBudgetUsd` (decimal 10,2 nullable: null = no budget of its own) and `aiResearchResetDay` (tinyint default 15); `outreach_api_usage.purpose` (≤20, '' or `research`; in the unique key `outreach_api_usage_purpose_unique` (usersId, usageDate, api, model, purpose, isEstimate), which replaced `outreach_api_usage_day_unique`; older web-search rows were marked research). Migration `2026_12_20_400000_ai_research_budget`. `2026_12_20_300000_dmarc_reports_to_the_trash` is data only: DMARC reports in the Inbox go to the Trash under hidden `outreach_leads` (emailSource `dmarc`, delete_status deleted); nothing is deleted.

- 2026-12-24 Sender health (migration `2026_12_24_700000_sender_health`, module folder, every step guarded; codebase-architect §10.11c): `outreach_sender_health` (usersId, mailbox ≤20 `main` | `c{companyId}`, address, day DATE (kept a `Y-m-d` string in the model, no cast), score tinyint nullable (null = not enough to go on), grade ≤12 good|watch|risk|bad|unknown, action ≤10 none|slow|half|pause, actionSince, actionWhy ≤500, parts / notes longText JSON, checkedAt, resumeUntil (the owner's "full pace anyway"), delete_status, timestamps; unique (usersId, mailbox, day) `osh_user_mailbox_day`; model `OutreachSenderHealth`); `outreach_dmarc_reports` (usersId, inboundId, mailbox, state ≤12 read|none|missing, reporter ≤190 default '', reportId ≤190, domain ≤190, beginAt / endAt, policy ≤20, messages, passed, dkimAligned, spfAligned, sources longText JSON [{ip, count, dkim, spf, disposition, from}], delete_status, timestamps; unique (usersId, reporter, reportId) `odr_user_reporter_report`; an email with no report is noted as reporter '' + reportId `inbound:{id}`; model `OutreachDmarcReport`); `outreach_seed_tests.mailbox` (≤20 nullable: null = main, from before) and `auto` (bool, started by itself); `outreach_settings.healthOptions` (text JSON {autoSlow, autoTests, testsPerWeek}) and `spamhausKey` (text, `Crypt::encryptString`, in `$hidden`).

### 2.5i Facebook > Friend finder (`fbf_*`, 2026-12-17)

Migrations `2026_12_17_970000_create_fb_friend_finder` and `2026_12_18_200000_fb_friend_finder_batches` (each table / column guarded; camelCase columns, `usersId`, `delete_status`, timestamps; models `App\Models\Fbf*` on `BaseModel`). Read and written by `App\Services\FbFriends\*` and `FbFriendsController` (see codebase-architect §10.13).
- `fbf_settings` (one row per admin, usersId unique; `FbfSetting::for($uid)` makes it): enabled (default false), dailyMin 8, dailyMax 15, dayStart '08:30', dayEnd '21:30', gapMin 7, gapMax 28, restDays 1, warmupDays 14, cancelAfterDays 14, pendingMax 50, scoreMin 70, minFollowers 1000, scansPerDay 3, looksPerDay 30, checksPerDay 25 (all clamped by `FbFriendPace::cfg`), currentIndustryId, startedAt (the warm-up counts from it; set to the end of a limit pause), nextRequestAt, nextReadAt, pausedUntil, pauseReason ≤500, lastLimitAt, selfKey ≤120 / selfName / selfCheckedAt (the admin's own profile, read once a day).
- `fbf_industries` (usersId, brandId nullable = `studio_brands.id`, name, lookFor text (who the AI looks for), groupIds json nullable (NULL = all of the company's joined `studio_fb_groups`), status active|paused, sortOrder, poolDoneAt (every group read and nobody left: on to the next), lastUsedAt).
- `fbf_scans` (one group read: usersId, industryId, groupId = `studio_fb_groups.id`, status scanning|done|failed, startedAt, finishedAt, peopleSeen, peopleAdded, error).
- `fbf_people` (usersId, industryId, groupId, fbKey ≤120 (numeric id or lower-case username; unique (usersId, fbKey)), profileUrl, name, postsSeen, commentsSeen, seenText, seenAt, followers, friendsCount, creator bool, category, bio, work, location, recentPosts json (≤6 {text, reactions, comments, shares}), avgEngagement float, relation (none|friends|pending|incoming|follow_only|self), status (found|looking|looked|skipped|queued|requesting|requested|unsure|accepted|cancelled|declined|failed), skipReason, score / scoreInfluence / scoreFit (0-100), scoreReason, scoredAt, lookedAt, stepAt (a step handed to the extension; stale after 15 min), requestedAt, nextCheckAt, checkedAt, checks, acceptedAt, cancelledAt, endedAt, attempts, lastError; indexes on (usersId, status), (usersId, industryId, status)).
- `fbf_self_stats` (usersId, day date, followers, friendsCount; unique (usersId, day)): the admin's own followers by day (Reports).
- `fbf_log` (usersId, batchId nullable, kind (batch|run|pause|resume|done|scan|ai|limit|settings ...), message ≤500, personId, at): the "Lately" lists (all, and a batch's own page by batchId).
- `fbf_batches` (2026-12-18, migration `2026_12_18_200000_fb_friend_finder_batches`; model `FbfBatch`): usersId, name ≤120 (one per admin among active batches), goalKind friends|requests|reach|none (`FbfBatch::GOALS`: new friends / friend requests sent / followers of new friends / no number), goalTarget unsigned nullable (null for none), lookFor text (who the AI looks for), groupIds json (`studio_fb_groups.id`, any company), scoreMin / minFollowers nullable (null = the Settings value), status draft|running|paused|done (at most one running per admin), startedAt, lastRunAt, pausedAt, finishedAt, finishReason ≤300, delete_status; index (usersId, status). The same migration adds a nullable `batchId` (index (usersId, batchId)) to `fbf_people`, `fbf_scans` and `fbf_log`, makes `fbf_scans.industryId` nullable, and turns each industry that has people or scans into a paused batch (goal none, its words and groups; its people and scans get the batchId; guarded, can run twice). `fbf_industries` and `fbf_settings.currentIndustryId` are kept but nothing reads them any more.

- **Two divisions (2026-12-20, migration `2026_12_20_500000_fb_friend_finder_influencers_and_friends`)**. `fbf_settings` adds needPro (true), minPostsWeek decimal 4,1 (1), activeWeeks (8), fofMinFollowers (5000), fofMinFriends (3000), fofNeedPro (false), fofMinPostsWeek (0), fofScoreMin (70), listsPerDay (2), myFriendsReadAt; minFollowers now defaults to 15000 and cancelAfterDays to 15. `fbf_batches` adds source groups|friends, topics json, needPro / minPostsWeek / minFriends (null = the Settings'). `fbf_scans` adds kind group|friend|mine and friendId; groupId nullable. `fbf_people` adds friendId, mutualFriends, hint, postsWeek, weeksPosted, lastPostAt, topics json, skipCode (relation|pro|reach|posts|unread|score|admin|missing|self, or `forced` on a queued person), adoptedFrom. The same migration put people not asked yet under the new rules: under 15,000 followers → skipped, the rest of the waiting ones → read again.
- `fbf_friends` (2026-12-20, model `FbfFriend`): the admin's own friends whose lists can be read: usersId, fbKey (unique with usersId), profileUrl, name, about, personId / score (when the finder made the friend), listState null|open|hidden|missing, listReadAt, listPeople, seenAt, delete_status.

### 2.5k Facebook > Marketplace manager (`fbm_*`, 2026-12-23)

Migration `2026_12_23_820000_create_fb_marketplace_tables` (guarded, camelCase, `delete_status` on all but settings / log; models `FbmListing`, `FbmThread`, `FbmMessage`, `FbmFlow`, `FbmSetting`, `FbmLog`; all scoped by `usersId`):
- `fbm_listings`: title ≤150, price decimal 15,2, category ≤80, condition ≤30 (`FbmListing::CONDITIONS` key), description, location ≤120, photos json [{path, mime, name, sizeBytes}] (≤10), aiNotes, flowId nullable, status ≤20 draft|queued|posting|listed|needs_you|sold|removed|failed, listingUrl ≤500, fbListingId ≤40, queuedAt, stepAt, listedAt, soldAt, tries tinyint, lastError ≤500; index (usersId, delete_status, status), (usersId, fbListingId).
- `fbm_threads`: threadKey ≤60 (unique with usersId), threadUrl, buyerName, role selling|buying, listingId, listingTitle, snippet ≤300, lastMessageAt, unread, needsRead, readAt, stepAt, readTries, status open|needs_you|ignored|closed, handoffReason ≤300, label ≤60; flow: flowId, runStatus active|waiting|done|stopped, stepId ≤40, stepSince, nextAt, tries, outcome ≤200, context json, trail json; index (usersId, status), (runStatus, nextAt).
- `fbm_messages`: threadId, direction in|out, body, fingerprint char 40, status ≤12 read|review|queued|sending|sent|unsure|failed|cancelled, author flow|admin|facebook, stepId, dueAt, stepAt, sentAt, tries, error ≤500; index (threadId, id), (usersId, status, dueAt), (threadId, fingerprint).
- `fbm_flows`: name ≤160, graph longText (FlowTree JSON v1), isOn, isDefault. `fbm_settings`: usersId unique, values json (`FbMarketplace::DEFAULTS`), inboxReadAt, pausedUntil, pauseReason ≤500. `fbm_log`: kind ≤20, message ≤500, threadId, listingId.

### 2.5l Email flows (`mailflow_*`, 2026-12-23)

Migration `2026_12_23_800000_create_mailflow_tables` (guarded; models `MailFlow`, `MailFlowContact`, `MailFlowRun`, `MailFlowSend`, `MailFlowEvent`, `MailFlowSetting`); every row carries `audience` (touristguide | salpakan), so another business is a new audience, not new tables:
- `mailflow_flows`: usersId, audience, name, trigger, graph longText, isOn, startedAt, lastEnrollAt, delete_status.
- `mailflow_contacts`: audience, email, name, sourceType / sourceId (where they came from), data json (the {tokens}), label, unsubscribedAt, bouncedAt, lastEmailAt, delete_status.
- `mailflow_runs`: flowId, contactId, audience, cycleKey (one run per idle spell / event), status, stepId, stepSince, nextAt, tries, enteredAt, endedAt, outcome, context json, trail json, delete_status.
- `mailflow_sends`: runId, flowId, contactId, audience, stepId, toEmail, subject, html, status, error, via, messageId, token char (open / click / unsubscribe links), sentAt, openedAt, clickedAt, opens, clicks, delete_status.
- `mailflow_events`: audience, type, uuid (once per event, e.g. `rg:<uuid>` from TouristGuide.ph), email, payload json, receivedAt, handledAt, note.
- `mailflow_settings`: audience, values json.
- Since 2026-12-29 the audiences also include `sales_lemonjuice`, `sales_anee`, `sales_touristguide`, `sales_salpakan` and `sales_store` (Sales & Orders > Email flows): their contacts are buyers (`sourceType` `sale`, `sourceId` the `sales_orders` id) and their runs' `cycleKey` is `sale:{id}`.

### 2.5m Sales & Orders and Settings > Payments (`sales_*`, `pay_*`, 2026-12-29)

- `pay_accounts` / `pay_settings` (migration `2026_12_29_200000_create_pay_settings`): the GCash and bank accounts buyers pay into (method, label, bankName, accountName, accountNumber, nameOnReceipt, branch, qrPath, note, enabled, sortOrder, delete_status) and one JSON row `main` (`PaySettings::DEFAULTS`).
- `sales_orders` (migration `2026_12_29_300000_create_sales_orders`): one row per sale of every business, unique `source` + `sourceId`; orderNo, businessKey, company, product, itemType, itemTitle, buyer, amount, currency, amountPhp decimal(15,2), method, payAccountId / payAccountLabel, reference, channel, status, sourceStatus, aiVerdict, isTest, orderedAt, paidAt, decidedAt, delete_status. `sales_sources`: each source's last read and last error.
- Migration `2026_12_29_400000_sales_orders_ignore` adds `ignoredAt` (indexed), `ignoredBy` (users id), `ignoredStatus` (string 20, the status when it was ignored) and `ignoreNote` (300), all nullable. They are written only by `SalesLedger::ignore` / `unignore` / `bringBack`, never by a read of the sources.

Migration `2026_12_23_810000_salpakan_generals_name` renames the game's e-commerce store (and the store name on its orders / refunds) from "Salpakan Tactics!" to "Salpakan Generals" (down() renames back).

### 2.5n Facebook > Comments manager and Invite people (`fbc_*`, 2026-12-29)

Migration `2026_12_29_500000_create_fb_comments_tables` (hasTable/hasColumn-guarded; models `FbcSetting`, `FbcComment`, `FbcInvite`, `FbcLog`, all on BaseModel with `scopeActive` / `scopeForUser`; tests in the Studio suite, `FbCommentsTest`):
- `fbc_settings`: usersId unique, values json (`FbComments::DEFAULTS`: enabled, dayStart, dayEnd, readEvery, repliesPerDay, gapMin, gapMax, perHour, about, aiPace, invites, invitesPerDay, perVisit, addFriends, friendsPerDay; also `pageWords` / `pageWordsAt` / `pageWordsFirst` while the AI has the Comments manager's words to read, `meKey` / `meName`), plan json (today's pace, `FbcPace`: replies, gapMin, gapMax, perHour, windows [{from, to}], invites, perVisit, visitGapMin, visitGapMax, friends, why, by ai|rules, date, at, aiTried) + planDate date, pausedUntil + pauseReason ≤500 (a limit or security message from Facebook: 48 to 96 hours), nextReadAt, readStepAt, lastReadAt, lastReadNote ≤500, readAsked, nextReplyAt, nextInviteAt, inviteStepAt, lastInviteAt, lastInviteNote ≤500, delete_status.
- `fbc_comments`: commentKey ≤64 (unique with usersId: `c` + Facebook's comment id, else `h` + sha1 of author, words and post), fbCommentId ≤40, commentUrl / postUrl ≤600 (facebook.com only), postKey ≤64 (the post, the same for a comment's address), postText mediumtext, postAuthor, authorName, authorKey ≤80, authorUrl ≤300, text, hasMedia, whenText ≤60, foundAt, thread json (≤30 comments around it: name, text, mine, reply, id), contextAt, contextStepAt, contextTries, status ≤20 (`FbcComment::STATUSES`: new, context, drafting, review, queued, replying, done, answered, skipped, unsure, failed; `TABS` review / queued / done / skipped), draft (the AI's), aiWhy ≤400, aiSkip, aiNote ≤400 (the admin's note for Write again), draftTries, draftedAt, reply (approved), edited (differs from the AI's: kept in My writing), approvedAt, stepAt, tries, replyVia ≤10 (null under its post, `manager` from the Comments manager), repliedAt, replyUrl ≤600, skippedAt, lastError ≤500, delete_status; index (usersId, status, delete_status), (usersId, postKey).
- `fbc_invites`: personKey ≤80 (Facebook's id, else `n:` + sha1 of the name), name, url ≤300, kind ≤10 invite|friend, state ≤10 done|already|failed, doneAt; index (usersId, kind, doneAt), (usersId, personKey). The friend rows done today count in the Friend finder's day (`FbFriendPace::sentToday`).
- `fbc_log`: kind ≤20 (read, replied, approved, answered, error, limit, plan, invite, on), message ≤500, commentId nullable; index (usersId, id).
- `studio_voice_samples.context` text nullable after text: for source `comment` (`StudioVoiceSample::SOURCES`, sourceId = fbc_comments id, platform `fbprofile`, brandId the personal brand), the post and comment the reply answered. The AI's notes on how the admin answers comments are `studio_settings` keys `voice.commentNotes`, `voice.commentNotesAt`, `voice.commentNotesFrom`, `voice.commentStale`. See codebase-architect §10.20.

### 2.5j SEO Manager (`seo_*`, 2026-12-18)

One migration, `app/Modules/SeoManager/Database/Migrations/2026_12_18_000001_create_seo_manager_tables.php` (each table guarded with `hasTable`). camelCase columns; `delete_status` on settings / sites / keywords / issues; models in `App\Modules\SeoManager\Models` extend BaseModel. Day columns are plain `Y-m-d` strings in the models (no `date` cast: SQLite would store `00:00:00` and break `updateOrCreate` by day).

- `seo_settings` (one per admin, `SeoSetting::for($uid)` makes it): googleCredentials longText (the service account JSON, `Crypt`-encrypted, hidden), googleEmail, aiKey text (Claude key, encrypted, hidden), aiModel, aiEffort (default medium), extTokenHash (sha256 of the extension key `seo_` + 40), extTokenHint, extSeenAt, extVersion, extJobsOn (not used since 2026-12-20), the Ubersuggest connection (migration `2026_12_20_100000_seo_manager_ubersuggest_connection`): ubAuth text ({clientId, tokens, expiry}, `Crypt`-encrypted, hidden), ubEmail, ubConnectedAt, ubError; dailyAnalyze (default true), crawlLimit (default 30).
- `seo_sites` (usersId, businessKey = a key of `config/outreach.php` businesses, name, url (scheme + host, no trailing slash), host (lower case, no `www.`; one per admin), sitemapUrl, gscProperty, ga4PropertyId (digits), gscStatus / gaStatus (ok|error) + gscError / gaError + gscCheckedAt / gaCheckedAt, score 0-100, lastRunId, lastAnalyzedAt, notes).
- `seo_keywords` (usersId, siteId, keyword (cleaned lower case), targetUrl, volume, difficulty 0-100, cpc, source manual|csv|paste|anee|touristguideph|ubersuggest|gsc, position / previousPosition (Search Console average, last 28 days / the 28 before), clicks, impressions, rankingUrl, positionAt).
- `seo_keyword_positions` (keywordId, siteId, day, position, clicks, impressions; unique (keywordId, day)): the history chart.
- `seo_daily` (siteId, day; gscClicks / gscImpressions / gscCtr / gscPosition; gaSessions / gaUsers / gaEngagedSessions / gaEngagementRate / gaAvgEngagementSec / gaViews / gaKeyEvents; unique (siteId, day)): what Reports draws.
- `seo_runs` (usersId, siteId, status queued|running|done|failed, trigger manual|daily, startedAt, finishedAt, steps json {key: {label, state, note}}, summary, actions json (not written since 2026-12-21: the action plan is the list), stats json (counts, GSC / GA totals, top queries / pages, landing pages, channels, keyword ↔ behaviour rows), score, aiSource, error).
- `seo_pages` (siteId, runId, url, urlHash sha1 (unique (siteId, urlHash)), httpStatus, title, metaDescription, h1, h1Count, canonical, noindex, words, imagesNoAlt, brokenLinks json, loadMs, bytes, codes json, checkedAt).
- `seo_issues` (usersId, siteId, runId (first found), lastSeenRunId, fingerprint sha1(code|url|lower(subject)) (unique (siteId, fingerprint)), code, category technical|content|schema|social|search|visitors|keywords|links|growth (growth = ideas from the research / Goals, not counted in the score), severity critical|high|medium|low, title, detail, url, subject, evidence json, fixType auto|manual, fixer (`touristguideph.rg_seo_pages`, `anee.as_site_pages` ...), fixField title|description, currentValue, proposedValue, proposedBy rule|ai|you, instructions, status open|manual|applied|done|dismissed|gone, appliedAt, doneAt, plannedAt (when the action plan first knew it; null = new, `PlanIntake` puts it in the plan; index (status, plannedAt); migration `2026_12_21_100000_seo_manager_problems_in_the_action_plan`)).
- `seo_fix_log` (usersId, siteId, issueId, fixer, target json {fixer, table, id, column, label, url, field}, before, after, appliedBy, appliedAt, undoneAt): every change Approve made on a page, for Undo.
- `seo_ub_captures` (usersId, siteId, jobId, kind keyword_ideas|keyword_overview|domain_overview|domain_keywords|competitors|top_pages|backlinks|backlink_opportunities|site_audit|unknown, query, pageUrl, apiUrl, payload longText (the raw JSON, ≤ 2 MB), rows).
- `seo_ub_items` (usersId, siteId, captureId, kind keyword|competitor|backlink|opportunity|top_page, query, keyword, domain, url, volume, difficulty, cpc, traffic, authority, extra json): the rows read from a capture.
- `seo_ext_jobs` (usersId, siteId, researchId (the automatic research it belongs to, nullable, indexed), kind, query, url, status queued|sent|done|failed, sentAt, doneAt, captured, error, tries, nextAt (not asked again before)): the Ubersuggest look-ups, asked by `UbLookups` over the official connection (the name is from when the extension opened them).
- `seo_research` (usersId, siteId, trigger manual|auto, status collecting|analyzing|done|failed, plan json {seeds, competitors, chained}, collectedAt, analyzedAt, summary, report json {summary, strengths, weaknesses, competitors, keywordGaps (with Ubersuggest's volume / difficulty / cpc), contentPlan, linkBuilding (with authority), quickWins, trackKeywords}, stats json (lookups, answered, rows, ideas, competitors, opportunities, backlinks, todos, tracked, aiError), aiSource, error, delete_status): one automatic Ubersuggest research (migration `2026_12_18_200000_seo_manager_deeper_checks_and_research`, which also adds `seo_pages.facts` json, `seo_settings.psiKey` (PageSpeed key, encrypted) / `autoResearch` (default true) / `researchDays` (default 7)).
- The action plan (migrations `2026_12_20_200000_seo_manager_action_plans`, `2026_12_20_600000_seo_manager_one_batch_per_analysis`, `2026_12_21_600000_seo_manager_note_for_the_ai`; camelCase, usersId, `delete_status`): `seo_plans` (businessKey, status collecting|analyzing|done|failed, siteIds, batchSize (not used any more), waits / work json while it is made, stats, summary, aiSource, error, collectedAt, finishedAt); `seo_plan_batches` (one per analysis, or made by `PlanIntake` (planId 0) when problems are found and none is open; businessKey, planId, number per company, status open|done, startedAt (the first thing done), doneAt, doneBy, baseline json (the 28 days before), records json (days after → the numbers then), nextRecordAt); `seo_plan_items` (planId (0 = put in by `PlanIntake`), batchId, siteId, itemOrder, taskGroup (`TaskGroups::ALL`), title, area, what, why, url, keyword, impact, effort, issueIds json (`seo_issues.id`), sources, writtenBy ai|rule, checkRule {type, value}, before json, status todo|done|skipped, doneAt, doneBy, resultUrl, note (said at Mark done / Skip), aiNote (text: the admin's instruction for the AI on this thing, `PlanNotes`), checkState waiting|ok|changed|missing|back|unseen, checkNote, checkDetails, checks, checkedAt, confirmedAt, nextCheckAt, history).

- The desktop app (migration `2026_12_21_700000_seo_manager_desktop_app`, every column guarded): `seo_plan_batches.readyToFix` (default false) / `readyAt` / `readyBy`; `seo_plan_items.agentState` (fixed|not_possible|failed|held|person) / `agentNote` / `agentAt` / `agentTries` / `agentCommit`; `seo_settings.appTokenHash` (sha256, indexed, hidden) / `appTokenHint` / `appPairedAt` / `appSeenAt` / `appVersion` / `appMachine` / `appSites` json (sites with a folder in the app) / `autoFix` (default true) / `fixDays` ("2,5", null = the default) / `fixTime` / `fixRequestedAt` (Fix now) / `readyNew` / `autoAnalyze` (default true) / `analyzeDays` / `analyzeTime` / `lastAutoAnalyzeAt`; `seo_sites.sitemapDueAt` (indexed) / `sitemapTries` / `sitemapSentAt` / `sitemapError`; `seo_app_runs` (usersId, trigger schedule|now, status running|done|failed|stopped, machine, appVersion, startedAt, beatAt, finishedAt, stats json {texts, fixed, notPossible, failed, held, person, pushed}, log mediumText (≤ 200 KB), error). `seo_plan_items.note` holds 1,000 characters and `seo_fix_log.appliedBy` 80: cut before writing (SQLite in the tests does not complain, MySQL does).

- The admin's own things in the plan (migration `2026_12_22_400000_seo_manager_own_things_in_the_plan`): `seo_plan_batches.madeBy` (who made the batch; null = an analysis or `PlanIntake`) and `label` (its name); `seo_plan_items.writtenBy` is ai | rule | you.
- Work in the admin's accounts (migration `2026_12_22_500000_seo_manager_work_in_your_accounts`, every column guarded): `seo_plan_items.acctState` (asked|working|done|person|failed|undone|not_mine; null = not looked at) / `acctNote` / `acctSteps` json {steps, open} / `acctAt` / `acctTries`; `seo_account_changes` (`SeoAccountChange`; usersId, siteId, itemId, service ga|axis|ubersuggest, op (one of `AccountWork::OPS`), target (the Google resource name / the project), label, before / after json, appliedBy, appliedAt, undoneAt, undoneBy, delete_status; indexes (usersId, itemId), (siteId, service)): every change DS AXIS made in Google Analytics, its own tracked keywords (`seo_keywords`) or the Ubersuggest project, for Undo.
- `seo_anee_refits` (migration `2026_12_23_600000_seo_manager_anee_refits`, `SeoAneeRefit`; usersId, siteId, pageId (as_site_pages), url, title, state waiting|ok|queued|writing|done|failed|undone|gone, problems json, direct json (the ready answers Claude quoted), tool, pageV (the page's version when read), jobId (anee.io's writer job), tries, polls, changeId (seo_page_changes), itemId (seo_plan_items), error, judgedAt, startedAt, doneAt, delete_status; unique siteId + pageId): each anee.io post (blog, Farmers' questions) read against "anee.io is the answer" and rewritten by anee.io's writer when it does not lead to anee.io (`Services\Growth\AneeRefit`). `seo_settings.growth` json gains `refits` (posts a day, default 10).
- `seo_page_changes` (migration `2026_12_22_300000_seo_manager_page_changes`, `SeoPageChange`; usersId, siteId, runId, itemIds json (the things to do), store (anee), pageId, url, title, isNew, before / after longText (the whole page as JSON), sources json, appliedBy, appliedAt, undoneAt, undoneBy, delete_status): every page text the desktop app wrote, for Undo. The migration also lets the app try again what it called "not possible" on anee.io because the text is in the database.

Written by SEO Manager outside its own tables (Approve / Undo, after reading the row back; since 2026-12-22 also whole anee.io pages by the desktop app: `as_site_pages` title, metaTitle, metaDescription, focusKeyword, keywords, excerpt, heroImage, blocks, and new rows): TouristGuide.ph `rg_blog_posts` / `rg_static_pages` / `rg_seo_pages` `.meta_title` / `.meta_description` (through `RgDb`), anee.io `as_site_pages.metaTitle` / `.metaDescription` (+ `editedAt`, `editedBy`). Read: `rg_keywords`, `rg_seo_pages.keyword_id/slug`, `as_seo_keywords` (keyword imports).

---

## 3. Relationship Diagram

### 3.1 Entity Relationships

```
                                    users
                                      │
         ┌──────────────┬─────────────┼─────────────┬──────────────┐
         ▼              ▼             ▼             ▼              ▼
       task        income_logger  notification  difference    threshold
         │              │          history       history         task
         │              │             │                           │
         ▼              │             │                           │
   threshold_task ◄─────┘             │                           │
         │                            │                           │
         └────────────────────────────┴───────────────────────────┘
                              (All scoped by usersId)
          (crypto tables: kept with their data, unread since the
           Crypto Checker was removed on 2026-12-15)

                    ecom_products
                         │
                         ▼
              ecom_products_variants
                    │    │    │
         ┌──────────┘    │    └──────────┐
         ▼               ▼               ▼
    variants_images  variants_tags  variants_shipping
                         │               │
                         ▼               ▼
                    axis_tags     ecom_products_shipping
                                        │
                                        ▼
                              shipping_options

                    ecom_orders
                    │    │    │
         ┌──────────┘    │    └──────────┐
         ▼               ▼               ▼
   orders_client   orders_products  orders_shipping

                    as_courses
                         │
                         ▼
               as_courses_chapters
                         │
                         ▼
                as_courses_topics
                         │
                         ▼
               as_topics_resources
```

### 3.2 Foreign Key Patterns (Application-Level)

**No database-level foreign keys are defined.** All relationships are enforced at the application (Laravel) level.

| Parent Table | Child Table | FK Column | Parent Column |
|--------------|-------------|-----------|---------------|
| `users` | `task` | `usersId` | `id` |
| `users` | `income_logger` | `usersId` | `id` |
| `users` | `notification_history` | `usersId` | `id` |
| `users` | `difference_history` | `usersId` | `id` |
| `users` | `threshold_task` | `usersId` | `id` |
| `users` | `notification_email` | `usersId` | `id` |
| `users` | `notification_receiver` | `usersId` | `id` |
| `task` | `notification_history` | `taskId` | `id` |
| `task` | `threshold_task` | `taskId` | `id` |

The `task`, `income_logger`, `notification_*`, `difference_history` and `threshold_task` rows above are the removed Crypto Checker's (2026-12-15): the tables are kept, nothing reads them.
| `ecom_products` | `ecom_products_variants` | `ecomProductsId` | `id` |
| `ecom_products_variants` | `*_images` | `ecomVariantsId` | `id` |
| `ecom_products_variants` | `*_videos` | `ecomVariantsId` | `id` |
| `ecom_products_variants` | `*_shipping` | `ecomVariantId` | `id` |
| `ecom_products_variants` | `*_tags` | `ecomVariantsId` | `id` |
| `ecom_products_shipping` | `*_options` | `shippingId` | `id` |
| `ecom_orders` | `orders_*` | `ordersId` | `id` |
| `as_courses` | `as_courses_chapters` | `asCoursesId` | `id` |
| `as_courses_chapters` | `as_courses_topics` | `chapterId` | `id` |
| `as_courses_topics` | `as_topics_resources` | `asTopicsId` | `id` |
| `axis_tags` | `*_variants_tags` | `axisTagId` | `id` |

---

## 4. Soft Delete Conventions

**CRITICAL: Different modules use DIFFERENT soft delete patterns!**

| Module | Column | Type | Active Value | Deleted Value |
|--------|--------|------|--------------|---------------|
| **Users (and the kept Crypto tables, unread since 2026-12-15)** | `delete_status` | text | `'active'` | `'deleted'` |
| **E-commerce** | `deleteStatus` | int | `1` | `0` |
| **anee.io (Ani-Senso code)** | `deleteStatus` | varchar(5)/int | `'true'`/`1` | `'false'`/`0` |

### Recommended Pattern for NEW Tables

Use the Users `delete_status` pattern for consistency (as Studio and Meetly do):
```sql
delete_status ENUM('active', 'deleted') NOT NULL DEFAULT 'active'
```

Query pattern:
```php
Model::where('delete_status', 'active')->get();
// Or use scope:
Model::active()->get();
```

---

## 5. Index Analysis

### 5.1 Current Indexes

| Table | Index Name | Column(s) | Type |
|-------|------------|-----------|------|
| All tables | `PRIMARY` | `id` | Unique |
| `failed_jobs` | `failed_jobs_uuid_unique` | `uuid` | Unique |
| `password_resets` | `password_resets_email_index` | `email` | Non-unique |
| `personal_access_tokens` | `*_tokenable_type_tokenable_id_index` | `tokenable_type`, `tokenable_id` | Composite |
| `personal_access_tokens` | `*_token_unique` | `token` | Unique |

### 5.2 Recommended Missing Indexes

For optimal query performance, consider adding:

```sql
-- E-commerce
ALTER TABLE ecom_products ADD INDEX idx_productStore_deleteStatus (productStore(50), deleteStatus);
ALTER TABLE ecom_products_variants ADD INDEX idx_ecomProductsId_deleteStatus (ecomProductsId, deleteStatus);
ALTER TABLE ecom_orders ADD INDEX idx_paymentStatus_created (paymentStatus(20), created_at);

-- General pattern for user-scoped tables
ALTER TABLE [table_name] ADD INDEX idx_usersId (usersId);
```

---

## 6. Data Type Reference

### 6.1 Column Type Conventions

| Data Type | MySQL Type | Laravel Cast | Example |
|-----------|------------|--------------|---------|
| Primary Key | `int(11)` or `bigint unsigned` | (none) | `id` |
| Foreign Key | `int(11)` | (none) | `usersId`, `taskId` |
| Currency (PHP) | `decimal(10,2)` or `decimal(8,2)` | `'decimal:2'` | `paymentAmount` |
| Crypto Values | `decimal(18,8)` | `'decimal:8'` | `currentCoinValue` |
| Boolean Flags | `int(11)` | `'boolean'` | `isActive` |
| Short Text | `varchar(191)` or `varchar(250)` | (none) | `name`, `email` |
| Long Text | `text` | (none) | `productDescription` |
| Soft Delete | `text` or `int(11)` | (none) | `delete_status` |
| Dates | `datetime` or `timestamp` | `'datetime'` | `created_at` |

### 6.2 Naming Conventions

| Element | Convention | Example |
|---------|------------|---------|
| Table names | snake_case, often with prefix | `ecom_products`, `as_courses` |
| Column names | camelCase | `usersId`, `productName`, `isActive` |
| Primary keys | `id` | All tables |
| Foreign keys | `{parent}Id` | `usersId`, `ecomProductsId`, `ordersId` |
| Order columns | `{item}Order` | `chapterOrder`, `topicsOrder`, `imageOrder` |

---

## 7. Integration with Codebase

### 7.1 Model-Database Alignment

| Model (app/Models/) | Table | Extends | Soft Delete |
|---------------------|-------|---------|-------------|
| `User` | `users` | Model | `delete_status='active'` |
| `EcomProduct` | `ecom_products` | Model | `deleteStatus=1` |
| `EcomProductVariant` | `ecom_products_variants` | Model | `deleteStatus=1` |
| `EcomOrder` | `ecom_orders` | Model | None |
| `AsCourse` | `as_courses` | Model | `deleteStatus='true'` |

### 7.2 Query Patterns by Module

**`delete_status` modules (Recommended Pattern; the crypto models that first used it were removed 2026-12-15)**
```php
// User-scoped with soft delete
$data = Model::active()
    ->forUser(Auth::id())
    ->orderBy('created_at', 'desc')
    ->get();
```

**E-commerce Module (Legacy Pattern)**
```php
// Different soft delete check
$products = EcomProduct::where('deleteStatus', 1)
    ->where('isActive', 1)
    ->get();
```

**Ani-Senso Module (Mixed Pattern)**
```php
// Boolean as string!
$courses = AsCourse::where('deleteStatus', 'true')
    ->where('isActive', 'true')
    ->get();
```

**RSS Feeds Module (`axis_rss_*`, 2026-10-16)**
- `axis_rss_sources`: one source; `sourceType` enum(`rss`, `google_news`, `webpage`, `page_watch`), `sourceUrl` or `searchQuery`, `sourceSettings` JSON, `includeKeywords`/`excludeKeywords`, `refreshMinutes`, `isActive`, last-read status columns, `delete_status`
- `axis_rss_items`: one story per source, unique (`sourceId`, `guidHash`); `linkHash` (canonical link) dedupes a story across sources; `detailsFetchedAt` null = picture/summary not looked up yet; `delete_status='deleted'` hides a story from every combined feed; rows older than 45 days are pruned
- `axis_rss_bundles`: a combined feed; `bundleToken` (unique, random) is its public address `/rss/{bundleToken}.xml`; own keyword filters, `maxItems`, `maxAgeDays`
- `axis_rss_bundle_sources`: pivot, unique (`bundleId`, `sourceId`)
- `axis_rss_bundles.bundleType` enum(`combined`, `compilation`) + `usedFor`; `axis_rss_bundle_members` (`bundleId` = compilation, `memberBundleId` = combined feed, `memberOrder` = its section's place, unique pair). Only combined feeds can be members, so compilations cannot loop
- Not user-scoped: every admin manages every feed; `usersId` (nullable) is only the creator

**Games Module (`games_*`, 2026-10-27)** — see Section 2.5b
- Tupad Run rankings and totals leave out flagged runs: `GameRun::forGame('tupad')->active()->counted()`; its players are written by its app (`TupadGame`), never synced
- Scope by game, not by user: `GamePlayer::forGame('salpakan')->active()`
- Join players to their activity/orders on (`gameKey`, `remotePlayerId`), not on `games_players.id`
- Revenue = `GameOrder::forGame(...)->counted()` (completed, not a store test purchase), in the game's currency (`config('games.salpakan.currency')`, USD)
- Reports group by `DATE(...)` in SQL and gather into weeks/months in PHP, so the same queries run on MySQL and SQLite (no `DATE_FORMAT`, no `||`)
```php
$inactive = GamePlayer::forGame('salpakan')->active()->inactiveFor(30)->reachable()->get();
```
```php
$sources = RssSource::active()->where('isActive', true)->get();
```

---

## 8. Performance Considerations

### 8.1 High-Volume Tables

These tables accumulate data rapidly and need special attention:

| Table | Records | Growth Rate | Optimization |
|-------|---------|-------------|--------------|
| `historical_price` | ~31K | None since 2026-12-15 (Crypto Checker removed; kept, unread) | None needed |
| `historical_ladder` | ~31K | None since 2026-12-15 (kept, unread) | None needed |
| `difference_history` | ~31K | None since 2026-12-15 (kept, unread) | None needed |

### 8.2 Query Optimization Tips

1. **Always index `usersId`** on user-scoped tables
2. **Index `delete_status`** alongside `usersId` for filtered queries
3. **Use `created_at` indexes** for date-range queries on historical tables
4. **Consider pagination** (limit 100-200 rows) for large result sets
5. **Avoid `SELECT *`** on tables with `text` columns

---

## 9. Migration Guidelines

### 9.1 Creating New Tables

```php
Schema::create('new_feature', function (Blueprint $table) {
    // Primary key
    $table->id(); // Uses bigint unsigned

    // User scoping (required for user-specific data)
    $table->unsignedBigInteger('usersId');

    // Business columns (camelCase)
    $table->string('fieldName', 255);
    $table->text('description')->nullable();
    $table->decimal('priceValue', 10, 2)->default(0);

    // Soft delete (use enum for new tables)
    $table->enum('delete_status', ['active', 'deleted'])->default('active');

    // Timestamps
    $table->timestamps(); // created_at, updated_at

    // Indexes
    $table->index(['usersId', 'delete_status']);
});
```

### 9.2 Adding Columns to Existing Tables

```php
Schema::table('existing_table', function (Blueprint $table) {
    $table->string('newColumn', 255)->nullable()->after('existingColumn');
});
```

---

## 10. Quick Reference

### 10.1 Common Query Patterns

```php
// Get active records for current user
Model::where('usersId', Auth::id())
    ->where('delete_status', 'active')
    ->orderBy('created_at', 'desc')
    ->get();

// Soft delete
$record->update(['delete_status' => 'deleted']);

// With relationships
EcomProduct::with(['variants' => function($q) {
    $q->where('deleteStatus', 1);
}])->where('deleteStatus', 1)->get();
```

### 10.2 Database Validation Checklist

When creating new database structures, verify:

- [ ] Table name uses snake_case with appropriate prefix
- [ ] Column names use camelCase
- [ ] Primary key is `id` (auto-increment)
- [ ] Foreign keys follow `{parent}Id` pattern
- [ ] `usersId` column exists for user-scoped data
- [ ] Soft delete uses `delete_status` enum (preferred)
- [ ] `created_at` and `updated_at` timestamps exist
- [ ] Appropriate indexes are defined
- [ ] Decimal precision matches data type (10,2 for PHP, 18,8 for crypto)

---

## 11. Legacy Table Warnings

### Tables to AVOID modifying:

| Table | Issue | Recommendation |
|-------|-------|----------------|
| `access-token` | Hyphenated name (non-standard); unread since `/api/check-process` was removed 2026-12-15 | Create new `access_tokens` if needed |
| `main-account` | Hyphenated name (non-standard) | Create new `accounts` if needed |
| `customers` | Skote demo table | Use `clients_all_database` instead |
| `domain_access` | Minimal structure | Expand or replace |

### Inconsistencies to be aware of:

1. `as_courses.isActive` is varchar(5) storing 'true'/'false' strings
2. E-commerce uses integer `deleteStatus` (1/0) instead of enum
3. Some tables lack `usersId` for multi-user support
4. No database-level foreign key constraints

---

## 12. Related Skills & Agent Harmony

### 12.1 Skill Ecosystem

This skill is part of the DS AXIS architect skill system:

| Skill | Purpose | When to Reference |
|-------|---------|-------------------|
| **codebase-architect** | System structure, patterns | Model patterns, naming conventions |
| **database-architect** (this) | Database schema, relationships | WHAT data exists, data types |
| **logic-architect** | Business logic, data flows | HOW queries are used, data processing |
| **ds-axis-agent-harmony** | Agent collaboration rules | Multi-agent development |
| **pact-skills-updater** | Keep skills synchronized | After schema changes |

### 12.2 Cross-References

- For model implementation → See `codebase-architect.md`
- For query usage patterns → See `logic-architect.md`
- For agent workflows → See `ds-axis-agent-harmony.md`

---

*This document should be referenced alongside `codebase-architect.md` to ensure database implementations align with both application patterns and DS AXIS data structure conventions. For multi-agent development, also reference `ds-axis-agent-harmony.md`.*
