# Logic Architect - DS AXIS Logic & Data Flow Map

> **Purpose**: This skill provides a comprehensive map of all logic flows, data flows, processing workflows, and external integrations in the DS AXIS (Dragon Scale Axis) application. It synthesizes information from `codebase-architect.md` (system structure) and `database-architect.md` (data schema) to document how data moves through the system and how business logic is executed.
>
> **System Context**: DS AXIS is the centralized admin dashboard for Dragon Scale Web Company. As the parent system managing multiple sub-ventures, the logic flows documented here represent administrative operations across all business modules.

---

## 1. System Architecture & Skill Harmony

### 1.1 DS AXIS Purpose

DS AXIS serves as the **centralized admin backend** for Dragon Scale Web Company, managing:
- **Crypto Investment** (Dragon Scale Crypto)
- **E-commerce** (Dragon Scale Store(s))
- **Courses & Memberships** (Ani-Senso Academy)
- **CRM & Client Management** (Cross-Venture)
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

### 2.2 API Token Authentication Flow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                      API TOKEN AUTHENTICATION                           │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  External Request                                                       │
│    │                                                                    │
│    ▼                                                                    │
│  [GET /api/check-process?token=xxx]                                    │
│                │                                                        │
│                ▼                                                        │
│  ┌──────────────────────────────┐                                      │
│  │  CheckProcessController      │                                      │
│  │  checkProcess()              │                                      │
│  └──────────────┬───────────────┘                                      │
│                 │                                                       │
│                 ▼                                                       │
│  ┌──────────────────────────────────────┐                              │
│  │  $token = $request->get('token')     │                              │
│  └──────────────┬───────────────────────┘                              │
│                 │                                                       │
│                 ▼                                                       │
│  ┌──────────────────────────────────────┐                              │
│  │  AccessToken::where('token', $token) │                              │
│  │  ->first()                           │                              │
│  └──────────────┬───────────────────────┘                              │
│                 │                                                       │
│      ┌──────────┴──────────┐                                           │
│      ▼                     ▼                                            │
│  [Token Valid]        [Token Invalid]                                  │
│      │                     │                                            │
│      ▼                     ▼                                            │
│  Continue                401 JSON Response                             │
│  Processing              "Invalid token"                               │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

**Table**: `access-token` (legacy hyphenated name)

---

## 3. Crypto Module Logic Flows

### 3.1 Main API Processing Flow (CheckProcessController)

This is the **core business logic** that runs periodically to check crypto prices and trigger notifications.

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    CRYPTO CHECK PROCESS FLOW                            │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  [GET /api/check-process?token=xxx]                                    │
│                │                                                        │
│                ▼                                                        │
│  ┌─────────────────────────────┐                                       │
│  │    Validate Token           │                                       │
│  │    (access-token table)     │                                       │
│  └──────────────┬──────────────┘                                       │
│                 │                                                       │
│                 ▼                                                       │
│  ┌─────────────────────────────┐                                       │
│  │  Task::current()->get()     │                                       │
│  │  Get all active tasks       │                                       │
│  └──────────────┬──────────────┘                                       │
│                 │                                                       │
│                 ▼                                                       │
│  ┌─────────────────────────────┐                                       │
│  │  foreach ($currentTasks)    │◄────────────────┐                     │
│  │     processTask($task)      │                 │                     │
│  └──────────────┬──────────────┘                 │                     │
│                 │                                │                     │
│                 ▼                                │                     │
│     ┌───────────────────────┐                   │                     │
│     │ Is taskCoin == 'btc'? │                   │                     │
│     └───────────┬───────────┘                   │                     │
│           Yes   │   No                          │                     │
│          ┌──────┴──────┐                        │                     │
│          ▼             ▼                        │                     │
│    processBtc()   Log & Return                  │                     │
│          │                                      │                     │
│          ▼                                      │                     │
│  ┌───────────────────────┐                     │                     │
│  │ Check taskType        │                     │                     │
│  └───────────┬───────────┘                     │                     │
│        ┌─────┴─────┐                           │                     │
│        ▼           ▼                           │ Loop                │
│  'to buy'     'to sell'                        │                     │
│        │           │                           │                     │
│        ▼           ▼                           │                     │
│  toBuyProcess() toSellProcess()                │                     │
│        │           │                           │                     │
│        └─────┬─────┘                           │                     │
│              │                                 │                     │
│              ▼                                 │                     │
│      $processedTasks[]────────────────────────►┘                     │
│                                                                       │
│  ┌────────────────────────────────────────────────────────────┐      │
│  │                    POST-PROCESSING                          │      │
│  │                                                              │      │
│  │  saveCryptoPrice($processedTasks)   ──► historical_price    │      │
│  │  saveCryptoLadder($processedTasks)  ──► historical_ladder   │      │
│  │  saveDifferenceHistory($processedTasks) ──► difference_history │   │
│  │                                                              │      │
│  └──────────────────────────────────────────────────────────────┘      │
│                                                                         │
│  Return JSON Response with all processed task results                  │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

**Key File**: `app/Http/Controllers/Api/CheckProcessController.php`

### 3.2 "To Buy" Logic Flow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                         TO BUY PROCESS FLOW                             │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Input: Task with taskType = 'to buy'                                  │
│                                                                         │
│  Task Fields Used:                                                     │
│  • toBuyCurrentCashValue (PHP amount to invest)                        │
│  • toBuyStartingCoinValue (BTC baseline)                               │
│  • toBuyMinThreshold (minimum PHP difference to notify)                │
│  • toBuyIntervalThreshold (interval for notification grouping)         │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │                    CALCULATION FLOW                              │   │
│  │                                                                   │   │
│  │  1. Get BTC Price from CoinGecko API                             │   │
│  │     ──► btcToPhpRate = PHP price per 1 BTC                       │   │
│  │                                                                   │   │
│  │  2. Calculate potential BTC purchase                              │   │
│  │     toBuyCoinAmount = toBuyCurrentCashValue / btcToPhpRate       │   │
│  │                                                                   │   │
│  │  3. Calculate CoinsPH fee (0.5%)                                  │   │
│  │     coinsChargeInBtc = (toBuyCurrentCashValue * 0.005) / rate    │   │
│  │                                                                   │   │
│  │  4. Calculate final BTC after fee                                 │   │
│  │     finalBtcAmount = toBuyCoinAmount - coinsChargeInBtc          │   │
│  │                                                                   │   │
│  │  5. Calculate difference from starting value                      │   │
│  │     btcDifference = finalBtcAmount - toBuyStartingCoinValue      │   │
│  │                                                                   │   │
│  │  6. Convert difference to PHP                                     │   │
│  │     differenceInPhp = btcDifference * btcToPhpRate               │   │
│  │                                                                   │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │                    THRESHOLD CHECK                               │   │
│  │                                                                   │   │
│  │  if (differenceInPhp > toBuyMinThreshold) {                      │   │
│  │      thresholdQuotient = floor(differenceInPhp / intervalThreshold) │
│  │                                                                   │   │
│  │      // Check if already notified today at this level            │   │
│  │      ThresholdTask::where([                                      │   │
│  │          'usersId' => task.usersId,                              │   │
│  │          'taskId' => task.id,                                    │   │
│  │          'thresholdQuotient' => thresholdQuotient,               │   │
│  │          'date' => today                                         │   │
│  │      ])->first()                                                 │   │
│  │                                                                   │   │
│  │      if NOT exists:                                              │   │
│  │          - Create ThresholdTask record                           │   │
│  │          - sendNotificationToBuy() ──► Send Email                │   │
│  │  }                                                               │   │
│  │                                                                   │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### 3.3 "To Sell" Logic Flow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                         TO SELL PROCESS FLOW                            │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Input: Task with taskType = 'to sell'                                 │
│                                                                         │
│  Task Fields Used:                                                     │
│  • currentCoinValue (BTC amount held)                                  │
│  • startingPhpValue (PHP baseline)                                     │
│  • minThreshold (minimum PHP difference to notify)                     │
│  • intervalThreshold (interval for notification grouping)              │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │                    CALCULATION FLOW                              │   │
│  │                                                                   │   │
│  │  1. Get BTC Price from CoinGecko API                             │   │
│  │     ──► btcToPhpRate = PHP price per 1 BTC                       │   │
│  │                                                                   │   │
│  │  2. Calculate potential PHP value                                 │   │
│  │     potentialValue = currentCoinValue * btcToPhpRate             │   │
│  │                                                                   │   │
│  │  3. Calculate CoinsPH fee (0.5%)                                  │   │
│  │     coinsCharge = potentialValue * 0.005                         │   │
│  │                                                                   │   │
│  │  4. Calculate final PHP after fee                                 │   │
│  │     finalAmount = potentialValue - coinsCharge                   │   │
│  │                                                                   │   │
│  │  5. Calculate difference from starting value                      │   │
│  │     difference = finalAmount - startingPhpValue                  │   │
│  │                                                                   │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │                    THRESHOLD CHECK                               │   │
│  │                                                                   │   │
│  │  if (difference > minThreshold) {                                │   │
│  │      thresholdQuotient = floor(difference / intervalThreshold)   │   │
│  │                                                                   │   │
│  │      // Check if already notified today at this level            │   │
│  │      ThresholdTask::where([...same as buy...])->first()          │   │
│  │                                                                   │   │
│  │      if NOT exists:                                              │   │
│  │          - Create ThresholdTask record                           │   │
│  │          - sendNotificationToSell() ──► Send Email               │   │
│  │  }                                                               │   │
│  │                                                                   │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### 3.4 Historical Data Saving Flow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    HISTORICAL DATA PERSISTENCE                          │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  After all tasks processed:                                            │
│                                                                         │
│  ┌────────────────────────────────────────────────────────────────┐    │
│  │  saveBTCPrice()                                                 │    │
│  │                                                                  │    │
│  │  • Fetch BTC price from CoinGecko                               │    │
│  │  • INSERT INTO historical_price (coinType, valueInPhp)          │    │
│  │                                                                  │    │
│  │  Result: New row every 5 minutes (via cron)                     │    │
│  └────────────────────────────────────────────────────────────────┘    │
│                                                                         │
│  ┌────────────────────────────────────────────────────────────────┐    │
│  │  saveBTCLadder()                                                │    │
│  │                                                                  │    │
│  │  • Get last 72 historical_price records                         │    │
│  │  • Calculate percentage changes from current price              │    │
│  │  • Build ladder structure with diffs                            │    │
│  │  • INSERT INTO historical_ladder (data JSON)                    │    │
│  │                                                                  │    │
│  │  Ladder Data Structure:                                         │    │
│  │  {                                                              │    │
│  │    "id": "btc-2024-01-15T10:30:00Z",                           │    │
│  │    "values": [0.00123, 0.00234, ...],  // 72 pct changes       │    │
│  │    "metadata": {                                                │    │
│  │      "asset": "BTC",                                           │    │
│  │      "interval_min": 5,                                        │    │
│  │      "ts": "2024-01-15T10:30:00Z",                             │    │
│  │      "close": 6490512.70,                                      │    │
│  │      "diffs": {                                                │    │
│  │        "5": {"ts": "...", "abs": 1234.56, "pct": 0.0012},     │    │
│  │        "10": {...},                                            │    │
│  │        ...                                                     │    │
│  │      }                                                         │    │
│  │    }                                                           │    │
│  │  }                                                              │    │
│  └────────────────────────────────────────────────────────────────┘    │
│                                                                         │
│  ┌────────────────────────────────────────────────────────────────┐    │
│  │  saveDifferenceHistory()                                        │    │
│  │                                                                  │    │
│  │  • For each processed task result:                              │    │
│  │  • Extract task data and calculate cash difference              │    │
│  │  • INSERT INTO difference_history:                              │    │
│  │    - usersId                                                    │    │
│  │    - taskType ('to buy' or 'to sell')                          │    │
│  │    - toSellCurrentCoinValue / toBuyCurrentCashValue            │    │
│  │    - toSellStartingPhpValue / toBuyStartingCoinValue           │    │
│  │    - cashDifference                                            │    │
│  └────────────────────────────────────────────────────────────────┘    │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

---

## 4. External API Integrations

### 4.1 CoinGecko API Integration

```
┌─────────────────────────────────────────────────────────────────────────┐
│                      COINGECKO API INTEGRATION                          │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Endpoint: https://api.coingecko.com/api/v3/simple/price               │
│                                                                         │
│  Parameters:                                                           │
│  • ids=bitcoin                                                         │
│  • vs_currencies=php                                                   │
│  • x_cg_demo_api_key={API_KEY}                                        │
│                                                                         │
│  API Key: CG-k3ZFMjdtUQf6a1XNNAA4ajc2 (Demo tier)                     │
│                                                                         │
│  Response Format:                                                      │
│  {                                                                     │
│    "bitcoin": {                                                        │
│      "php": 6490512.70                                                │
│    }                                                                   │
│  }                                                                     │
│                                                                         │
│  Usage in Code:                                                        │
│  ┌──────────────────────────────────────────────────────────────────┐ │
│  │  private function getBtcPriceFromCoinGecko(): array              │ │
│  │  {                                                                │ │
│  │      $response = file_get_contents($url);                        │ │
│  │      $data = json_decode($response, true);                       │ │
│  │      return [                                                    │ │
│  │          'btc_to_php_rate' => $data['bitcoin']['php'],          │ │
│  │          'coingecko_data' => $data                               │ │
│  │      ];                                                          │ │
│  │  }                                                                │ │
│  └──────────────────────────────────────────────────────────────────┘ │
│                                                                         │
│  Error Handling:                                                       │
│  • Catches exceptions from file_get_contents                          │
│  • Returns error array if API fails                                   │
│  • Logs errors to Laravel log                                         │
│                                                                         │
│  Call Frequency: Every API request (5-minute cron interval)           │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### 4.2 CoinsPH Fee Calculation

```
┌─────────────────────────────────────────────────────────────────────────┐
│                      COINSPH FEE CALCULATIONS                           │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Fee Rate: 0.5% (0.005)                                                │
│                                                                         │
│  For BUYING:                                                           │
│  ┌──────────────────────────────────────────────────────────────────┐ │
│  │  chargeInPhp = cashValue * 0.005                                 │ │
│  │  chargeInBtc = chargeInPhp / (cashValue / btcAmount)            │ │
│  │                                                                   │ │
│  │  Final BTC = purchasedBtc - chargeInBtc                          │ │
│  └──────────────────────────────────────────────────────────────────┘ │
│                                                                         │
│  For SELLING:                                                          │
│  ┌──────────────────────────────────────────────────────────────────┐ │
│  │  charge = potentialValue * 0.005                                 │ │
│  │                                                                   │ │
│  │  Final PHP = potentialValue - charge                             │ │
│  └──────────────────────────────────────────────────────────────────┘ │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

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

## 5. Notification System Flow

### 5.1 Email Notification Architecture

```
┌─────────────────────────────────────────────────────────────────────────┐
│                      EMAIL NOTIFICATION SYSTEM                          │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  PER-USER SMTP CONFIGURATION                                    │   │
│  │                                                                   │   │
│  │  notification_email table:                                       │   │
│  │  • usersId ──► Links to users.id                                │   │
│  │  • email ──► SMTP sender email                                  │   │
│  │  • password ──► SMTP password (stored plain!)                   │   │
│  │  • smtp_host ──► e.g., "smtp.gmail.com"                         │   │
│  │  • smtp_port ──► e.g., 587                                      │   │
│  │                                                                   │   │
│  │  notification_receiver table:                                    │   │
│  │  • usersId ──► Links to users.id                                │   │
│  │  • emailRecipient ──► Where to send alerts                      │   │
│  │                                                                   │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  NOTIFICATION SEND FLOW                                         │   │
│  │                                                                   │   │
│  │  1. Get NotificationEmail for task's usersId                    │   │
│  │  2. Get NotificationReceiver for task's usersId                 │   │
│  │  3. Validate SMTP configuration exists                          │   │
│  │  4. Dynamically configure Laravel mailer:                       │   │
│  │                                                                   │   │
│  │     config(['mail.mailers.smtp' => [                            │   │
│  │         'transport' => 'smtp',                                  │   │
│  │         'host' => $notificationEmail->smtp_host,                │   │
│  │         'port' => $notificationEmail->smtp_port,                │   │
│  │         'username' => $notificationEmail->email,                │   │
│  │         'password' => $notificationEmail->password,             │   │
│  │         'encryption' => 'tls',                                  │   │
│  │     ]]);                                                        │   │
│  │                                                                   │   │
│  │  5. Send email via Mail::raw()                                  │   │
│  │  6. Save to notification_history table                          │   │
│  │                                                                   │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  Email Templates:                                                      │
│                                                                         │
│  BUY Alert:                                                            │
│  ┌──────────────────────────────────────────────────────────────┐     │
│  │ Subject: Buy Crypto To Earn - {difference}                   │     │
│  │ Body: The earning you will get if you buy now is {diff} PHP. │     │
│  └──────────────────────────────────────────────────────────────┘     │
│                                                                         │
│  SELL Alert:                                                           │
│  ┌──────────────────────────────────────────────────────────────┐     │
│  │ Subject: Sell Your Crypto To Earn - {difference}             │     │
│  │ Body: The earning you will get if you sell now is {diff} PHP.│     │
│  └──────────────────────────────────────────────────────────────┘     │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

### 5.2 Threshold Deduplication Logic

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    THRESHOLD DEDUPLICATION                              │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Purpose: Prevent sending duplicate notifications for the same         │
│           threshold level on the same day.                             │
│                                                                         │
│  threshold_task table:                                                 │
│  • usersId                                                             │
│  • taskId                                                              │
│  • thresholdQuotient ──► floor(difference / intervalThreshold)        │
│  • date                                                                │
│                                                                         │
│  Logic:                                                                │
│  ┌──────────────────────────────────────────────────────────────────┐ │
│  │  Example: intervalThreshold = 100 PHP                            │ │
│  │                                                                   │ │
│  │  If difference = 250 PHP:                                        │ │
│  │  • thresholdQuotient = floor(250 / 100) = 2                     │ │
│  │                                                                   │ │
│  │  If difference = 350 PHP:                                        │ │
│  │  • thresholdQuotient = floor(350 / 100) = 3                     │ │
│  │                                                                   │ │
│  │  Notification sent only when:                                    │ │
│  │  • New quotient level reached today                              │ │
│  │  • No existing record for (usersId, taskId, quotient, date)     │ │
│  │                                                                   │ │
│  └──────────────────────────────────────────────────────────────────┘ │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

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

## 8. Income Logger Flow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    INCOME LOGGER FLOW                                   │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  Purpose: Manual logging of crypto trading income                      │
│                                                                         │
│  CREATE INCOME LOG                                                     │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Route: POST /crypto-income-logger-add                          │   │
│  │  Controller: CryptoIncomeLoggerController@store                 │   │
│  │                                                                   │   │
│  │  Input Fields:                                                   │   │
│  │  • taskCoin: required|string|max:10                             │   │
│  │  • taskType: required|in:to buy,to sell                         │   │
│  │  • transactionDate: required|date                               │   │
│  │  • transactionTime: required|date_format:H:i                    │   │
│  │  • originalPhpValue: required|numeric|min:0|regex:/^\d+(\.\d{1,2})?$/ │
│  │  • newPhpValue: required|numeric|min:0|regex:/^\d+(\.\d{1,2})?$/│   │
│  │                                                                   │   │
│  │  Processing:                                                     │   │
│  │  • Combine date + time into transactionDateTime                 │   │
│  │  • Set usersId = Auth::user()->id                               │   │
│  │  • Set delete_status = 'active'                                 │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
│  LIST WITH FILTERS                                                     │
│  ┌─────────────────────────────────────────────────────────────────┐   │
│  │  Route: GET /crypto-income-logger                               │   │
│  │                                                                   │   │
│  │  Available Filters:                                              │   │
│  │  • start_date, end_date (date range)                            │   │
│  │  • task_type ('to buy' or 'to sell')                            │   │
│  │  • coin_type (BTC, ETH, etc.)                                   │   │
│  │                                                                   │   │
│  │  Aggregations Calculated:                                        │   │
│  │  • totalToBuyDifference (all time, all buy transactions)       │   │
│  │  • totalToSellDifference (all time, all sell transactions)     │   │
│  │  • filteredToBuyDifference (filtered buy transactions)         │   │
│  │  • filteredToSellDifference (filtered sell transactions)       │   │
│  │                                                                   │   │
│  │  Formula: sum(newPhpValue - originalPhpValue)                   │   │
│  └─────────────────────────────────────────────────────────────────┘   │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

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

**Safety rules (always, whatever the flow says)**: a reply that asks to stop (`FlowText::looksLikeOptOut`, checked before any AI) or that the AI marks `optOut` → address suppressed, lead unsubscribed, run stopped, waiting drafts cancelled. Bounces stop the run. One live run per lead (unique `activeLeadId`); a lead enters flows once. A reply that lands at a step that is not waiting for one follows the flow's rule: `stop` (default: cancel drafts, notify, stop) or `goto` a step. AI replies wait for the owner's OK unless the step says "send on its own". AI calls go through `LlmService` (spend limits; no temperature for Claude); when the AI spend cap is hit the step retries in 30 min. Draft claim (`ready → sending`) and a per-run cache lock stop double sends.

**The old Email Flow, moved (migration 160020, `EmailFlowConversion`)**: each account's switched-on templates in send order became the flow "Email Flow": Send T1 → Wait for a reply (T2.waitDays) → Send T2 → … → Wait for a reply (noReplyAfterDays) → End, weekdays not skipped, ON when sending was on. Each lead the old sequence emailed (k sent / bounced emails) carries on after its k-th Send, its wait counted from its last email, so the next email goes when the old sequence would have sent it (overdue → at once), as "Re: first subject" in the same thread (its old logs joined the run). Replied → done; unsubscribed / bounced / failed / do-not-email → stopped. Same rules as before: stop on reply / bounce / unsubscribe, a status set by hand on the Leads page stops the run (`LeadsController::stopFlowFor`), Settings decide whether only checked emails get mail. Not kept: the old "failed after 3 failures in a row" status (a flow draft goes to needs_you after its tries).

**Controls**: Flows page = sending switch (needs SMTP; says when no flow is on), sent today / cap, slow start, hours, pipeline with the Reoon check, spam check (Email 1 of the ON flow: its template, or its written subject / body), activity. Settings = hours, days, cap, delays, slow start, the email check. Flow Start = let new leads in, only checked emails, kinds of business, searches, a day. Send step = template / written / AI, thread, "Edit this template". Saving a flow that removes steps leads are on asks first (409), then stops those runs. Switching a flow on checks SMTP, a valid graph and (if it uses AI) the AI key.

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

**My follower count** (`LinkedinMyStats`): due once a day inside the active hours (also with outreach and comments off), retried after 3 h when a read fails; the extension (1.8.0) reads LinkedIn's `networkinfo` API, else my own profile page; `store()` keeps settings + `linkedin_my_stats` (day row) + today's `studio_account_stats` row for every Studio `linkedin` account of the same admin; Studio's Page growth (`StudioAccountStats`) reads LinkedIn through `LinkedinMyStats::forStudio()` with a plain note when there is no number yet.

## 9. Data Flow Diagrams

### 9.1 Crypto Module Data Flow

```
┌─────────────────────────────────────────────────────────────────────────┐
│                    CRYPTO MODULE DATA FLOW                              │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│  External                Internal                   Storage             │
│  ┌─────────┐            ┌─────────────────────┐    ┌─────────────────┐ │
│  │CoinGecko│───────────►│CheckProcessController│───►│historical_price │ │
│  │   API   │ BTC Price  │                     │    │                 │ │
│  └─────────┘            │ ┌─────────────────┐ │    ├─────────────────┤ │
│                         │ │Process Buy/Sell │ │───►│historical_ladder│ │
│  ┌─────────┐            │ │Calculate Diff   │ │    │                 │ │
│  │  task   │───────────►│ │Check Threshold  │ │    ├─────────────────┤ │
│  │ table   │ Task Data  │ └────────┬────────┘ │───►│difference_history│
│  └─────────┘            │          │          │    │                 │ │
│                         │          ▼          │    ├─────────────────┤ │
│  ┌─────────┐            │ ┌─────────────────┐ │───►│threshold_task   │ │
│  │threshold│◄───────────│ │Send Notification│ │    │                 │ │
│  │  _task  │ Dedup Check│ └────────┬────────┘ │    ├─────────────────┤ │
│  └─────────┘            │          │          │───►│notification_    │ │
│                         │          ▼          │    │     history     │ │
│  ┌─────────┐            │ ┌─────────────────┐ │    └─────────────────┘ │
│  │notif_   │───────────►│ │Configure SMTP   │ │                        │
│  │ email   │ SMTP Config│ │Send Email       │ │                        │
│  └─────────┘            │ └─────────────────┘ │                        │
│                         │          │          │                        │
│  ┌─────────┐            │          ▼          │                        │
│  │notif_   │───────────►│   [Email Sent]     │                        │
│  │receiver │ Recipient  └─────────────────────┘                        │
│  └─────────┘                                                           │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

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

### 10.1 User-Scoped Queries (Crypto/Income)

```php
// Standard pattern for user-specific data
$data = Model::active()
    ->forUser(Auth::id())
    ->orderBy('created_at', 'desc')
    ->get();

// With date filtering
$data = Model::active()
    ->forUser(Auth::id())
    ->whereBetween('transactionDateTime', [$start, $end])
    ->get();

// Aggregation with filters
$total = Model::active()
    ->forUser($userId)
    ->byTaskType('to buy')
    ->get()
    ->sum(fn($item) => $item->newPhpValue - $item->originalPhpValue);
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

### 11.1 Crypto Module Rules

| Rule | Implementation | Location |
|------|---------------|----------|
| Notify only on new threshold level | ThresholdTask deduplication check | `CheckProcessController::checkToBuyThresholdTask()` |
| One notification per quotient per day | date + quotient uniqueness | `threshold_task` table |
| CoinsPH fee is 0.5% | Hardcoded constant | `getCoinsCharge()`, `getCoinsChargeForBuy()` |
| Per-user SMTP configuration | Dynamic mail config | `sendNotificationToBuy()`, `sendNotificationToSell()` |
| All crypto data is user-scoped | `usersId` filter | All crypto queries |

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
| API `/check-process` | Token-based via `access-token` table | No expiration |
| File uploads | Auth middleware + validation | Size/type limits |

### 12.2 Authorization Gaps (Known Issues)

1. **No role-based access control** - All authenticated users have same permissions
2. **No ownership validation in some e-commerce routes** - Products not user-scoped
3. **API token has no expiration** - Security risk
4. **SMTP passwords stored in plain text** - `notification_email.password`

### 12.3 Input Validation

- Controllers use `Validator::make()` with custom messages
- File uploads have MIME type and size validation
- Decimal values use regex for precision: `/^\d+(\.\d{1,2})?$/`

---

## 13. Integration Dependencies

### 13.1 External Services

| Service | Purpose | Failure Handling |
|---------|---------|------------------|
| CoinGecko API | BTC price data | Returns error array, logged |
| User SMTP servers | Email notifications | Catches exception, logs error |
| Salpakan Tactics! game server (`/api/axis/v1`) | Players, activity, orders, analytics codes | `SalpakanApiException`; step marked failed in `games_sync_states`, next sync carries on from its cursor |
| Acumbamail API | Adds game players to list 1571430 (games_salpakan) | `AcumbamailException`; 400 counted per player, 401/429/unreachable stop the batch |

### 13.2 Internal Dependencies

```
CheckProcessController depends on:
├── Task model (data source)
├── AccessToken model (authentication)
├── ThresholdTask model (deduplication)
├── NotificationEmail model (SMTP config)
├── NotificationReceiver model (recipients)
├── NotificationHistory model (logging)
├── HistoricalPrice model (persistence)
├── HistoricalLadder model (persistence)
├── DifferenceHistory model (persistence)
└── CoinGecko API (external)
```

---

## 14. Troubleshooting Guide

### 14.1 Common Issues

| Symptom | Likely Cause | Solution |
|---------|--------------|----------|
| No notifications sent | Missing `notification_email` record | Check user has SMTP config |
| Duplicate notifications | `threshold_task` not being created | Check date format matches |
| Wrong soft delete behavior | Module uses different pattern | Check codebase-architect for correct pattern |
| Empty product list | `deleteStatus` value mismatch | Use `1` not `'active'` for e-commerce |
| Chapters not ordered | Missing `orderBy('chapterOrder')` | Add to query |

### 14.2 Debugging Points

```php
// Enable query logging
DB::enableQueryLog();
// ... execute queries
Log::info(DB::getQueryLog());

// Check notification flow
Log::info("Task usersId: {$task->usersId}");
Log::info("Notification email found: " . ($notificationEmail ? 'YES' : 'NO'));
Log::info("SMTP config: " . json_encode($notificationEmail->toArray()));
```

---

## 15. Quick Reference

### Controller → Logic Mapping

| Controller | Primary Logic | Key Methods |
|------------|---------------|-------------|
| `CheckProcessController` | Crypto price checking, notifications | `checkProcess()`, `toBuyProcess()`, `toSellProcess()` |
| `CryptoIncomeLoggerController` | Income logging CRUD | `index()`, `store()`, `destroy()` |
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
| `/api/check-process` | GET | Trigger crypto price check (cron) |
| `/api/user` | GET | Get authenticated user (Sanctum) |
| `/api/streamr/v1/*` | GET/POST/PUT | Streamr only (StreamrApiToken: bearer + timestamp + HMAC; 120/min) — see Section 8c |

### Cron Jobs (Expected)

| Schedule | Endpoint | Purpose |
|----------|----------|---------|
| Every 5 min | `/api/check-process?token=xxx` | Update prices, check thresholds |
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
