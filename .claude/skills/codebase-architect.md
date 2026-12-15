# Codebase Architect - DS AXIS System Map

> **Purpose**: This skill provides a comprehensive architectural map of the DS AXIS (Dragon Scale Axis) Laravel application to help agents deeply understand the system structure, data workflows, UI patterns, and established conventions when creating new tasks or modules.

---

## 1. System Overview

### 1.1 Project Identity

| Property | Value |
|----------|-------|
| **Project Name** | DS AXIS (Dragon Scale Axis) |
| **Company** | Dragon Scale Web Company |
| **Project Type** | Centralized Admin Dashboard / Parent System |
| **Framework** | Laravel 12 on PHP 8.2+ |
| **UI Template** | Skote Admin Template v4.3.0 (Bootstrap 5) |
| **Database** | MySQL (Remote Production / XAMPP Local) |
| **Build Tool** | Vite with laravel-vite-plugin |
| **Timezone** | Asia/Manila (Philippines) |

### 1.2 System Purpose & Architecture

DS AXIS is the **main centralized admin system** for Dragon Scale Web Company. It serves as the **parent system** that manages all sub-business ventures and partner systems under the Dragon Scale umbrella.

```
┌─────────────────────────────────────────────────────────────────────────┐
│                         DS AXIS ARCHITECTURE                            │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                         │
│                    ┌─────────────────────────┐                         │
│                    │       DS AXIS           │                         │
│                    │  (This Admin System)    │                         │
│                    │                         │                         │
│                    │  • Centralized Control  │                         │
│                    │  • Multi-Venture Admin  │                         │
│                    │  • Unified Dashboard    │                         │
│                    └───────────┬─────────────┘                         │
│                                │                                        │
│           ┌────────────────────┼────────────────────┐                  │
│           │                    │                    │                  │
│           ▼                    ▼                    ▼                  │
│  ┌─────────────────┐  ┌─────────────────┐  ┌─────────────────┐        │
│  │  Sub-Venture 1  │  │  Sub-Venture 2  │  │  Sub-Venture N  │        │
│  │  (E-commerce    │  │  (Courses/      │  │  (Future        │        │
│  │   Stores)       │  │   Memberships)  │  │   Ventures)     │        │
│  └────────┬────────┘  └────────┬────────┘  └────────┬────────┘        │
│           │                    │                    │                  │
│           ▼                    ▼                    ▼                  │
│  ┌─────────────────────────────────────────────────────────────┐      │
│  │              SEPARATE FRONTEND SYSTEMS                       │      │
│  │         (Customer-facing apps - NOT this system)            │      │
│  └─────────────────────────────────────────────────────────────┘      │
│                                                                         │
└─────────────────────────────────────────────────────────────────────────┘
```

**Key Understanding**: DS AXIS is the ADMIN BACKEND. Separate frontend systems will be built for customer-facing interfaces. This system handles:
- All administrative operations
- Business logic and data management
- Multi-venture/multi-partner management
- CRM and business tools
- Access control and memberships

### 1.3 Current Business Modules (Sub-Ventures)

| Module | Sub-Venture | Purpose | Table Prefix | Namespace |
|--------|-------------|---------|--------------|-----------|
| **Crypto Investment** (removed 2026-12-15) | Dragon Scale Crypto | Was the Crypto Checker: prices, thresholds, income logging. Its pages, sidebar group, `/api/check-process`, controllers and models were removed on 2026-12-15; its tables were kept with their data and nothing reads them | `task`, `income_logger`, `historical_*` (kept, unread) | none |
| **E-commerce** | Dragon Scale Store(s) | Products, Orders, Shipping, Discounts | `ecom_*` | `App\Http\Controllers\Ecommerce\*` |
| **anee.io Courses** | anee.io (was Ani-Senso Academy) | Educational content, memberships | `as_*` | `App\Http\Controllers\aniSensoAdmin\*` |
| **Access & Memberships** | Cross-Venture | Access tags, triggers, client management | `axis_tags`, `clients_*` | Various |
| **Affiliates** | Cross-Venture | Affiliate tracking (planned expansion) | `ecom_affiliates` | `App\Http\Controllers\Ecommerce\*` |
| **Games** | Dragon Scale games (Salpakan Tactics! first) | Players, play, sales and analytics codes synced from each game server | `games_*` (rows keyed by `gameKey`) | `App\Http\Controllers\Games\*` |
| **Streamr** | Streamr (livestream-selling SaaS, its own app) | Sales in /ecom-orders, client registry, payment reviews, support desk, link status — a signed API both ways | `streamr_*` | `App\Http\Controllers\Streamr\*`, `Api\StreamrApiController` |
| **LinkedIn** | Cross-venture (the admin's own LinkedIn) | Outreach campaigns (search → connect → message on accept), saved messages with merge fields, comment auto-replies, Engage comments on prospects' posts, reports — LinkedIn steps done by a Chrome extension (posts are made in Studio) | `linkedin_*` | `App\Http\Controllers\Linkedin\*`, `Api\LinkedinAgentController` |
| **Studio** | Cross-venture (anee.io, John Tugare, Dragon Scale Games) | Record/upload/AI media, browser video editor with brand-themed trivia texts, MP4 export, multi-platform scheduler (Facebook, Instagram, YouTube, TikTok, LinkedIn, X) | `studio_*` | `App\Http\Controllers\Studio\*` |
| **Meetly** | Meetly (video-meeting SaaS, its own app) | Client registry with live usage, plan / hour-pack checkouts priced here (GCash + AI receipt check, PayPal), payment reviews, signed events back to Meetly, support desk | `meetly_*` | `App\Http\Controllers\Meetly\*`, `Api\MeetlyApiController` |
| **User Management** | Core DS AXIS | Admin user accounts | `users` | `App\Http\Controllers\UsersController` |

### 1.4 Growth & Evolution Principles

DS AXIS is designed to **continuously grow and evolve**. When developing:

1. **Modular Design**: Each sub-venture should be self-contained with clear boundaries
2. **Shared Services**: Use common patterns for cross-venture features (auth, access control)
3. **Scalable Patterns**: Follow established conventions to ensure consistency as system grows
4. **Multi-Tenancy Ready**: Design with multiple partners/businesses in mind
5. **API-First Consideration**: Build with future frontend integrations in mind

---

## 2. Directory Structure

```
ds-axis/  (btc-check folder - legacy name)
├── app/
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── Auth/                    # Authentication (Laravel UI)
│   │   │   ├── aniSensoAdmin/           # Course management
│   │   │   ├── Ecommerce/               # E-commerce module
│   │   │   │   ├── ProductsController.php
│   │   │   │   ├── OrdersController.php
│   │   │   │   ├── ShippingController.php
│   │   │   │   ├── DiscountsController.php
│   │   │   │   └── TriggersController.php
│   │   │   ├── Api/                     # API endpoints
│   │   │   ├── Games/                   # Games module (Salpakan* controllers)
│   │   │   └── [Core controllers]
│   │   └── Middleware/
│   └── Models/
│       ├── BaseModel.php                # IMPORTANT: Extend this for new models
│       ├── Ecom*.php                    # E-commerce models
│       ├── As*.php                      # Ani-Senso models
│       ├── Game*.php                    # Games models (games_* tables)
│       └── User.php
├── resources/
│   └── views/
│       ├── layouts/
│       │   ├── master.blade.php         # PRIMARY layout (sidebar)
│       │   ├── master-layouts.blade.php # Horizontal layout
│       │   ├── sidebar.blade.php        # Navigation menu
│       │   ├── topbar.blade.php         # Top navigation bar
│       │   ├── vendor-scripts.blade.php # Core JS includes
│       │   └── head-css.blade.php       # Core CSS includes
│       ├── components/
│       │   └── breadcrumb.blade.php     # Reusable breadcrumb
│       ├── ecommerce/                   # E-commerce views
│       │   ├── products/
│       │   │   ├── index.blade.php
│       │   │   ├── create.blade.php
│       │   │   ├── edit.blade.php
│       │   │   └── variants/
│       │   ├── orders/
│       │   ├── discounts/
│       │   └── shipping.blade.php
│       ├── aniSensoAdmin/               # Course views
│       └── [template demo pages]        # Skote template examples
├── routes/
│   ├── web.php                          # All web routes
│   └── api.php                          # API routes
├── public/
│   └── build/
│       ├── libs/                        # Third-party libraries
│       ├── js/app.js                    # Main app JS
│       ├── css/                         # Compiled CSS
│       └── images/                      # Static images
└── database/
    └── migrations/                      # Laravel migrations
```

---

## 3. Model Architecture

### 3.1 BaseModel Pattern (RECOMMENDED)

**File**: `app/Models/BaseModel.php`

All new models SHOULD extend `BaseModel` for consistent timezone handling:

```php
<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class BaseModel extends Model
{
    // Timestamps in Asia/Manila timezone
    protected $casts = [
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    // Automatic timezone conversion
    public function getCreatedAtAttribute($value) {
        return $value ? Carbon::parse($value)->timezone('Asia/Manila') : $value;
    }

    public function freshTimestamp() {
        return Carbon::now('Asia/Manila');
    }
}
```

### 3.2 Standard Model Template

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;

class NewFeature extends BaseModel
{
    use HasFactory;

    protected $table = 'table_name';

    protected $fillable = [
        'usersId',           // User ownership
        'fieldName',         // Business fields (camelCase)
        'delete_status',     // Soft delete status
    ];

    protected $casts = [
        'decimalField' => 'decimal:2',
        'cryptoValue' => 'decimal:8',
        'booleanField' => 'boolean',
        'dateField' => 'datetime',
    ];

    // REQUIRED: Active scope for soft deletes
    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    // REQUIRED: User scoping for multi-tenant data
    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    // Relationship to owner
    public function user()
    {
        return $this->belongsTo(User::class, 'usersId');
    }
}
```

### 3.3 Soft Delete Conventions

**CRITICAL WARNING**: The codebase has INCONSISTENT soft delete patterns!

| Module | Column | Active Value | Deleted Value |
|--------|--------|--------------|---------------|
| **`delete_status`** (Recommended; users, Streamr, Studio, Meetly, and the kept Crypto tables) | `delete_status` | `'active'` | `'deleted'` |
| E-commerce | `deleteStatus` | `1` (true) | `0` (false) |
| anee.io (Ani-Senso code) | `deleteStatus` | `true` | `false` |

**For NEW features**: Use the `delete_status` pattern:
- Column: `delete_status` (enum)
- Values: `'active'` or `'deleted'`
- Scope: `->where('delete_status', 'active')` or `Model::active()`

---

## 4. Controller Patterns

### 4.1 Standard CRUD Controller

```php
<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use App\Models\Feature;

class FeatureController extends Controller
{
    // LIST - Index with filters and pagination
    public function index(Request $request)
    {
        $userId = Auth::user()->id;
        $query = Feature::active()->forUser($userId);

        // Apply filters
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }

        $data = $query->orderBy('created_at', 'desc')->paginate(100);
        return view('feature.index', compact('data'));
    }

    // CREATE - Show form
    public function create()
    {
        return view('feature.create');
    }

    // STORE - Save with validation
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'fieldName' => 'required|string|max:255',
        ], [
            'fieldName.required' => 'Field name is required.',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        Feature::create([
            'usersId' => Auth::user()->id,
            'fieldName' => $request->fieldName,
            'delete_status' => 'active',
        ]);

        return redirect()->route('feature.index')
            ->with('success', 'Created successfully!');
    }

    // DESTROY - Soft delete with ownership check
    public function destroy($id)
    {
        try {
            $userId = Auth::user()->id;
            $item = Feature::where('id', $id)
                ->where('usersId', $userId)
                ->where('delete_status', 'active')
                ->first();

            if (!$item) {
                return response()->json([
                    'success' => false,
                    'message' => 'Not found or unauthorized.'
                ], 404);
            }

            $item->update(['delete_status' => 'deleted']);

            return response()->json([
                'success' => true,
                'message' => 'Deleted successfully.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error occurred.'
            ], 500);
        }
    }

    // AJAX DATA - For DataTables
    public function getData(Request $request)
    {
        $userId = Auth::user()->id;
        $data = Feature::active()
            ->forUser($userId)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $data
        ]);
    }
}
```

### 4.2 JSON Response Format

```php
// Success
return response()->json([
    'success' => true,
    'message' => 'Operation completed.',
    'data' => $result
]);

// Error
return response()->json([
    'success' => false,
    'message' => 'Error description.',
    'error' => $e->getMessage()
], 500);
```

---

## 5. View/Template Architecture

### 5.1 Master Layout Structure

**Primary Layout**: `resources/views/layouts/master.blade.php`

```blade
<!doctype html>
<html>
<head>
    @include('layouts.head-css')    <!-- Core CSS -->
    @yield('css')                    <!-- Page-specific CSS -->
</head>
<body data-sidebar="dark">
    <div id="layout-wrapper">
        @include('layouts.topbar')    <!-- Top navigation -->
        @include('layouts.sidebar')   <!-- Left sidebar menu -->
        <div class="main-content">
            <div class="page-content">
                <div class="container-fluid">
                    @yield('content')  <!-- Page content -->
                </div>
            </div>
            @include('layouts.footer')
        </div>
    </div>
    @include('layouts.vendor-scripts') <!-- Core JS -->
    @yield('script')                   <!-- Page-specific JS -->
    @yield('script-bottom')            <!-- Bottom scripts -->
</body>
</html>
```

### 5.2 Standard Page Template

```blade
@extends('layouts.master')

@section('title') Page Title @endsection

@section('css')
<!-- DataTables CSS (if using) -->
<link href="{{ URL::asset('build/libs/datatables.net-bs4/css/dataTables.bootstrap4.min.css') }}" rel="stylesheet" />
<!-- Toastr (if using) -->
<link href="{{ URL::asset('build/libs/toastr/build/toastr.min.css') }}" rel="stylesheet" />
@endsection

@section('content')

{{-- Breadcrumb --}}
@component('components.breadcrumb')
    @slot('li_1') Category @endslot
    @slot('title') Page Title @endslot
@endcomponent

{{-- Flash Messages --}}
@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        <i class="bx bx-check-circle me-2"></i>{{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

{{-- Main Content Card --}}
<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h4 class="card-title">Title</h4>
                    <a href="#" class="btn btn-primary">
                        <i class="bx bx-plus"></i> Add New
                    </a>
                </div>

                <!-- Content here -->
            </div>
        </div>
    </div>
</div>

{{-- Delete Modal --}}
<div class="modal fade" id="deleteModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">
                    <i class="bx bx-trash text-danger me-2"></i>Confirm Delete
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>Are you sure you want to delete <strong id="deleteItemName"></strong>?</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmDelete">Delete</button>
            </div>
        </div>
    </div>
</div>

@endsection

@section('script')
<script src="{{ URL::asset('build/libs/datatables.net/js/jquery.dataTables.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/datatables.net-bs4/js/dataTables.bootstrap4.min.js') }}"></script>
<script src="{{ URL::asset('build/libs/toastr/build/toastr.min.js') }}"></script>
<script>
$(document).ready(function() {
    // Page-specific JavaScript
});
</script>
@endsection
```

### 5.3 Form Patterns

```blade
<form method="POST" action="{{ route('feature.store') }}">
    @csrf

    <div class="mb-3">
        <label for="fieldName" class="form-label">
            Label <span class="text-danger">*</span>
        </label>
        <input type="text"
               class="form-control @error('fieldName') is-invalid @enderror"
               id="fieldName"
               name="fieldName"
               value="{{ old('fieldName') }}"
               required>
        <div class="invalid-feedback">
            @error('fieldName'){{ $message }}@enderror
        </div>
    </div>

    <button type="submit" class="btn btn-primary">
        <i class="bx bx-save me-1"></i>Save
    </button>
</form>
```

---

## 6. JavaScript Patterns

### 6.1 Core Libraries Available

| Library | Path | Purpose |
|---------|------|---------|
| jQuery | `build/libs/jquery/jquery.min.js` | DOM manipulation, AJAX |
| Bootstrap 5 | `build/libs/bootstrap/js/bootstrap.bundle.min.js` | UI components |
| DataTables | `build/libs/datatables.net/js/jquery.dataTables.min.js` | Data tables |
| Select2 | `build/libs/select2/js/select2.min.js` | Enhanced selects |
| Toastr | `build/libs/toastr/build/toastr.min.js` | Notifications |
| SweetAlert2 | `build/libs/sweetalert2/sweetalert2.min.js` | Alert dialogs |
| TinyMCE | `build/libs/tinymce/tinymce.min.js` | Rich text editor |
| ApexCharts | `build/libs/apexcharts/apexcharts.min.js` | Charts |
| Moment.js | `build/libs/moment/moment.min.js` | Date handling |
| Dragula | `build/libs/dragula/dragula.min.js` | Drag & drop |
| Dropzone | `build/libs/dropzone/dropzone.min.js` | File uploads |
| AxisCharts | `axis-charts/axis-charts.js` + `.css` (after ApexCharts) | Shared chart look for report pages (2026-12-15; used by the LinkedIn, Lead Finder and Studio Flows > Reports tabs and Dashboard > Reports): `AxisCharts.base(type, extra)` defaults (one y-axis, 2px lines, 4px bar ends, quiet grid, hover tooltips), `render(el, opts)` (replaces an earlier chart in the same element and cancels ApexCharts' queued resize redraw first), `clear(el)` (the same clean-up on its own: destroy the element's chart and its queued redraw, before an empty state replaces it), a fixed 8-colour series order with `colorsFor(fixedKeys, shown)` so an entity keeps its colour, `ramp(n)` for one-hue stages, reserved status colours (always with an icon and words). CSS: `.axc-filters` / `.axc-range`, `.axc-kpis` / `.axc-tile`, `.axc-meters`, `.axc-table-toggle` (every chart has a table view), `.axc-empty`. Horizontal bars need `xaxis.min: 0`; never put a `data-icon` attribute on a card (a global rule prints it) |

**Dashboard > Reports tab** (2026-12-15, every business at a glance on the home page): `/` and `/dashboard` (`DashboardController@index`, view `dashboard.blade.php`) have two tabs, Overview (everything that was on the page, the default; its data now loads only when Overview is shown) and Reports (`?tab=reports` opens it; switching rewrites `?tab=` with `history.replaceState`). Reports is `dashboard/_reports.blade.php` (header card: range 7 / 30 / 90 / All, "Updated" time + Refresh, four KPI tiles) and `dashboard/_reports-script.blade.php` (loads `axis-charts/axis-charts.js` the first time Reports opens, then draws everything; `axis-charts.css` is linked in the page). One JSON endpoint: GET `/dashboard-reports-data?range=7|30|90|all[&refresh=1]` (`dashboard.reports-data`, `DashboardController::reportsData`, auth; a bad range → 422, an error → 500 "Could not load the report." and a log line) → `App\Services\Dashboard\DashboardReports::cached()` (kept 5 minutes per admin and range in the cache, `refresh=1` skips it) → `build()`. It shows: tiles (money in, paid orders + average, new sign-ups, waiting for you, with the change against the same number of days before and gray sparklines), "Money in by business" (stacked columns by day, by week past 90 days, one peso axis) and "Money in, largest first" (ranked horizontal bars), then one section per business in sidebar order (anee.io, TouristGuidePh, Games, Streamr, Meetly, LinkedIn, Studio, Lead Finder, E-commerce): its icon (`public/images/ventures/*.svg` or a boxicon), an "Open (business)" link, 3-4 tiles and one chart over time. Colours: the six businesses that take money (`DashboardReports::MONEY`, sidebar order) get `AxisCharts.colorsFor(colorOrder, keys)` in both money charts, their own chart and the swatch by their name; LinkedIn, Studio and Lead Finder never share a chart, so their chart is navy (`palette.seq`), and they carry a "Your numbers" badge. Each business is built in its own try/catch with its tables checked first (one table list per connection); a failure shows "Could not load this part" in that section, logs it, and the rest loads (money from a failed business is left out of the totals with a note). TouristGuidePh's tables go through `RgDb`. Every chart has "Show as table" and a "No results yet" empty state; "All" starts at the first record of any business (at most 730 days). Where each number comes from: logic-architect "Dashboard > Reports". Tests: `tests/Feature/Dashboard` (`vendor/bin/phpunit -c phpunit.dashboard.xml`, in-memory SQLite, `RG_DB_HOST` emptied).

### 6.2 AJAX Pattern with CSRF

```javascript
$.ajax({
    url: '/api/endpoint/' + id,
    type: 'DELETE',  // Or POST, PUT, PATCH
    data: {
        _token: '{{ csrf_token() }}',
        field: value
    },
    success: function(response) {
        if (response.success) {
            toastr.success(response.message, 'Success!');
            location.reload();
        }
    },
    error: function(xhr) {
        let message = 'An error occurred.';
        if (xhr.responseJSON && xhr.responseJSON.message) {
            message = xhr.responseJSON.message;
        }
        toastr.error(message, 'Error!');
    }
});
```

### 6.3 Modal Delete Pattern

```javascript
let itemToDelete = null;

// Show modal
$('.delete-btn').on('click', function() {
    itemToDelete = {
        id: $(this).data('item-id'),
        name: $(this).data('item-name'),
        row: $(this).closest('tr')
    };
    $('#deleteItemName').text(itemToDelete.name);
    $('#deleteModal').modal('show');
});

// Confirm delete
$('#confirmDelete').on('click', function() {
    if (!itemToDelete) return;

    const $btn = $(this);
    $btn.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin"></i> Deleting...');

    $.ajax({
        url: '/api/delete/' + itemToDelete.id,
        type: 'DELETE',
        data: { _token: '{{ csrf_token() }}' },
        success: function(response) {
            if (response.success) {
                $('#deleteModal').modal('hide');
                toastr.success('Deleted successfully!');
                itemToDelete.row.fadeOut(400, function() { $(this).remove(); });
            }
        },
        complete: function() {
            $btn.prop('disabled', false).html('<i class="bx bx-trash"></i> Delete');
            itemToDelete = null;
        }
    });
});
```

### 6.4 Toastr Configuration

```javascript
toastr.options = {
    closeButton: true,
    progressBar: true,
    positionClass: "toast-top-right",
    timeOut: 3000,
    extendedTimeOut: 1000,
    preventDuplicates: true
};
```

### 6.5 DataTables Initialization

```javascript
$('#dataTable').DataTable({
    processing: true,
    serverSide: false,  // Or true for server-side processing
    responsive: true,
    ajax: {
        url: "{{ route('feature.data') }}",
        dataSrc: 'data'
    },
    columns: [
        { data: 'fieldName', name: 'fieldName' },
        { data: 'createdAt', name: 'createdAt' },
        {
            data: 'id',
            orderable: false,
            searchable: false,
            render: function(data, type, row) {
                return `
                    <button class="btn btn-sm btn-danger delete-btn"
                            data-item-id="${data}"
                            data-item-name="${row.fieldName}">
                        <i class="bx bx-trash"></i>
                    </button>
                `;
            }
        }
    ],
    order: [[1, 'desc']]
});
```

---

## 7. Route Conventions

### 7.1 Standard CRUD Routes

```php
// In routes/web.php

// List
Route::get('/features', [FeaturesController::class, 'index'])
    ->name('features')
    ->middleware('auth');

// Create form
Route::get('/features-add', [FeaturesController::class, 'create'])
    ->name('features.create')
    ->middleware('auth');

// Store
Route::post('/features-add', [FeaturesController::class, 'store'])
    ->name('features.store')
    ->middleware('auth');

// Edit form
Route::get('/features-edit', [FeaturesController::class, 'edit'])
    ->name('features.edit')
    ->middleware('auth');

// Update
Route::put('/features/{id}', [FeaturesController::class, 'update'])
    ->name('features.update')
    ->middleware('auth');

// Delete
Route::delete('/features/{id}', [FeaturesController::class, 'destroy'])
    ->name('features.destroy')
    ->middleware('auth');

// AJAX data endpoint
Route::get('/features/data', [FeaturesController::class, 'getData'])
    ->name('features.data')
    ->middleware('auth');
```

### 7.2 Naming Conventions

- List page: `features` (plural, no suffix)
- Create: `features.create` or `features-add`
- Store: `features.store`
- Edit: `features.edit` or `features-edit`
- Update: `features.update`
- Delete: `features.destroy`
- AJAX Data: `features.data`

---

## 8. Database Conventions

### 8.1 Naming Rules

| Element | Convention | Example |
|---------|------------|---------|
| Table names | snake_case, plural | `income_logger`, `ecom_products` |
| Column names | camelCase | `usersId`, `taskCoin`, `originalPhpValue` |
| Primary key | `id` | bigint unsigned, auto-increment |
| Foreign keys | `{model}Id` | `usersId`, `taskId`, `productId` |
| Soft delete | `delete_status` | enum('active', 'deleted') |
| Status flags | `isActive` | boolean or tinyint |
| Ordering | `{item}Order` | `chapterOrder`, `topicsOrder` |

### 8.2 Data Type Conventions

| Purpose | MySQL Type | Laravel Cast |
|---------|------------|--------------|
| Currency (PHP) | decimal(15,2) | `'decimal:2'` |
| Crypto values | decimal(20,8) | `'decimal:8'` |
| Dates | datetime | `'datetime'` |
| Booleans | tinyint(1) | `'boolean'` |
| Large text | text/longtext | (no cast needed) |

### 8.3 Standard Migration

```php
Schema::create('feature_name', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('usersId');
    $table->string('fieldName', 255);
    $table->decimal('priceValue', 15, 2)->default(0);
    $table->enum('delete_status', ['active', 'deleted'])->default('active');
    $table->timestamps();

    $table->foreign('usersId')->references('id')->on('users');
    $table->index(['usersId', 'delete_status']);
});
```

---

## 9. Legacy Areas and Patterns to AVOID

### 9.1 Inconsistent Patterns (Existing but NOT recommended for new code)

1. **E-commerce Models**: Extend `Model` instead of `BaseModel`
   - Missing timezone handling
   - Uses boolean `deleteStatus` instead of enum `delete_status`

2. **Ani-Senso Module**: Mixed patterns
   - Uses `deleteStatus = true/false`
   - No user scoping in some controllers
   - Some controllers lack proper ownership validation

3. **Test Routes in Production**: Exposed debugging routes
   - `/test/users`, `/test/password/{email}` (security risk)

### 9.2 Patterns to Always Use for New Code

1. **Always extend `BaseModel`** for timezone consistency
2. **Always use `delete_status` with enum values** (`'active'`, `'deleted'`)
3. **Always scope queries by `usersId`** for user-specific data
4. **Always check ownership** before update/delete operations
5. **Always use `Validator::make()`** with custom messages
6. **Always return JSON responses** for AJAX endpoints with `success` boolean

### 9.3 Template Pages (Skote Demo)

The following views are Skote template demos and should NOT be modified:
- `charts-*.blade.php`
- `form-*.blade.php`
- `icons-*.blade.php`
- `ui-*.blade.php`
- `tables-*.blade.php`
- Most auth pages except custom implementations

---

## 10. Module-Specific Reference

### 10.1 Crypto Module (removed 2026-12-15)

The Crypto Checker was removed on 2026-12-15 (DS AXIS no longer does crypto): the sidebar group, every `/crypto-*` page, the `/api/check-process` price checker (called by an outside cron with an `access-token` token), the 14 `Crypto*Controller`s, `Api\CheckProcessController`, the models `Task`, `ThresholdTask`, `HistoricalPrice`, `HistoricalLadder`, `DifferenceHistory`, `IncomeLogger`, `NotificationHistory`, `NotificationEmail`, `NotificationReceiver`, `AccessToken`, and Skote's demo crypto pages (`crypto-wallet`, `crypto-exchange`, `crypto-lending`, `crypto-orders`, `crypto-kyc-application`, `crypto-buy-sell`, `crypto-ico-landing`, `dashboard-crypto`) with their `js/pages/crypto-*.init.js`.

**Tables kept with their data, nothing reads them**: `task`, `threshold_task`, `income_logger`, `historical_price`, `historical_ladder`, `difference_history`, `notification_history`, `notification_email`, `notification_receiver`, `access-token`. Do not drop them without asking.

### 10.2 E-commerce Module

**Tables**: `ecom_products`, `ecom_products_variants`, `ecom_orders`, `ecom_products_shipping`, `ecom_products_shipping_options`, `ecom_products_discounts`

**Key Models**:
- `EcomProduct`: Main products
- `EcomProductVariant`: Product variations with pricing
- `EcomOrder`: Customer orders
- `EcomProductsShipping`: Shipping methods

**Note**: E-commerce is multi-store, filtered by `productStore` column

### 10.3 anee.io Module (Ani-Senso code)

Shown to people as **anee.io** since 2026-12-14 (sidebar section, page titles, breadcrumbs, "anee.io AI", "anee.io Clients"); URLs (`/anisenso-*`), route names, `aniSensoAdmin` controllers/views, `as_*` / `anisystem_*` tables, config keys and the mail group key `AniSystem` keep the old names. Write "anee.io" in lowercase.

**Admin pages kept** (sidebar anee.io): Schedule Manager, Clients, anee.io AI, Learned by Anee, Ads, Orders, Landing page, Website pages (`AnisystemSitePagesController`, anee.io's guides and blog in `as_site_pages`), Latest in Agriculture, Newsletter, SEO keywords, Search indexing, Mail Settings, Mail Log, Community (Shared Plans, Co-farmers, Groups, Reports, Members, Announcements, Reels & Stories, Technician's Blog, How-to Guides, Legal & Info Pages), App Reviews. Reels & Stories (`/anisenso-media-reels*`) sits under Community; `AnisystemMediaController` also keeps `roomShow` / `roomMessagePost` / `roomMessageDestroy` / `roomRecordingDestroy` (`/anisenso-media-rooms-*`), which Schedule Manager's Collab tab calls. How-to Guides saves back to `anisenso-help-guides.index?module=&device=`. Its "Copy from …" and "Remove this guide" forms sit after the guide's `#tbForm`, never inside it: a form inside a form is dropped by the browser, which made "Save guide" send the DELETE. Their buttons open the `#tbConfirm` Bootstrap box.

**Removed 2026-12-14** (routes, controllers, views, sidebar items; every table kept with its data): Course (`AniSensoCourse*Controller`, `views/aniSensoAdmin/course*`, `certificate-designer`, `/upload-image`), the old anisenso.com website (Website > Pages `AniSensoWebsitePagesController`, Homepage Settings `AniSensoHomepageSettingsController`, Blog `BlogsController`, Testimonials `TestimonialsController`, Chat Support `AniSensoChatSupportController`), Tutorials (`AniSensoTutorialController`), Email Layouts (`AniSensoEmailBuilderController`; Mail Settings edits the same templates), AI Answers (`CommunityAiAnswersController`; `CommunityAiAnswerService` stays for its `PERSONA_EMAIL`, used by AI settings), the DS AXIS Support copy (`AniSensoSupportController`; anee.io's own /admin/support is the real one), Member Media Gallery / Drawings / Notes / Maps / Collab Rooms lists, the "Anee chat guide" link, and Knowledgebase > Crop Breeds (`Knowledgebase\CropBreedsController`, `PhilippineCropVarietiesSeeder`; model `RecomCropBreed` kept). The old blog's posts were copied into anee.io's blog as drafts by migration `2026_12_14_150000_old_anisenso_blog_posts_become_anee_drafts` (see database-architect §2.4).

**Course data stays for e-commerce**: the models (`AsCourse`, `AsCourseChapter`, `AsTopic`, `AsTopicResource`, `AsCourseEnrollment`, ...) and `Api/AniSensoApiController`'s routes in `routes/api.php` stay: `Ecommerce/ProductsController` joins `as_courses`, `TriggersController` + `TriggerFlowProcessorService` enroll people (`AsCourse`), `DashboardController` and `Ecommerce/ClientsController` read `AsCourseEnrollment`.

**Tables**: `as_courses`, `as_course_chapters`, `as_topics`, `as_topic_resources`, `as_image_library`

**Key Models**:
- `AsCourse`: Course definitions
- `AsCourseChapter`: Course chapters with ordering
- `AsTopic`: Topics within chapters
- `AsTopicResource`: Resources attached to topics

**Ordering**: Uses `chapterOrder` and `topicsOrder` for drag-and-drop sorting

### 10.4 RSS Feeds Module (cross-venture, DS AXIS's own RSS.app)

**Tables**: `axis_rss_sources`, `axis_rss_items`, `axis_rss_bundles`, `axis_rss_bundle_sources`, `axis_rss_bundle_members`

**Key Models**: `RssSource` (types: `rss`, `google_news`, `webpage`, `page_watch`), `RssItem`, `RssBundle` (`bundleType` `combined` = a combined feed of sources; `compilation` = a feed of combined feeds, grouped by `usedFor`, each story tagged with its combined feeds as `<category>`)

**Services** (`app/Services/RssFeeds/`): `RssSourceReader` (reads a source, turns Google News links into publisher links), `RssRefresher` (keeps new stories, fills pictures/summaries from article pages), `RssBundleOutput` (filters + RSS 2.0 output in RSS.app's shape), `RssHttp` (every fetch; refuses private addresses), `RssHtml`, `RssKeywordFilter` (whole-word keywords, `farm*` prefixes)

**Flow**: `rss:refresh` runs every 5 minutes and reads the sources that are due (each has `refreshMinutes`). When the scheduler is not running, a cron service can call `/rss-cron?key=...` (key in `axis_rss_settings`, `RssSetting`); it answers at once and reads after the response. The admin page shows the last automatic read. Combined feeds are public at `/rss/{bundleToken}.xml` (`RssOutputController`, no login). The same address gives browsers a page (`rss-feeds.public`, stories laid out by section; told apart by `Sec-Fetch-Dest: document`, or an `Accept` led by text/html over plain http) and everything else the RSS; `?raw=1` forces the RSS. A compilation's RSS is grouped by section in `memberOrder`. Admin pages (sidebar RSS Feeds > Feeds / Sources): `/rss-feeds` (feeds) and `/rss-feeds-sources` (sources and automatic reading); shared bits are partials `rss-feeds/_styles`, `_delete-modal`, `_script-helpers`, `_script-shared`.

**Wording on screen**: both kinds are just "feeds": a feed *from sources* (`combined`) or a feed *with sections* (`compilation`). The admin page shows one Feeds list, each feed with sections followed by its sections (`rss-feeds._feed-row`). Don't bring back separate "Compilations"/"Combined feeds" lists: the user found them redundant.

### 10.5 Games Module (Salpakan Tactics!, 2026-10-27)

**Purpose**: The games Dragon Scale publishes. AXIS mirrors each game's players, daily play and real-money orders from the game server, logs the sales into `/ecom-orders`, adds players to Acumbamail, and edits the game's analytics codes. The first game is **Salpakan Tactics!**, game key `salpakan`; every `games_*` row carries `gameKey`, so a second game is a new `config/games.php` entry plus its own pages, not new tables.

**Tables**: `games_players`, `games_player_activity`, `games_orders`, `games_sync_states`, `games_settings` (see database-architect)

**Models** (`app/Models/`, all extend `BaseModel`, `delete_status` + `scopeActive()`, `scopeForGame($gameKey)` instead of `forUser`, since the data is shared by every admin): `GamePlayer` (scopes `inactiveFor($days)`, `reachable()`; `isRealEmail()` treats `@steam.invalid` as no email), `GamePlayerActivity`, `GameOrder` (scope `counted()` = completed and not a store test purchase; `money($cents, $currency)`), `GameSyncState` (`for($game, $type)`, `markRunning/markDone/markFailed/markSkipped`), `GameSetting` (key/value per game: `getValue/setValue/getJson/setJson/getTime/touchTime`).

**Services**:
- `app/Services/Games/SalpakanApiClient` (+ `SalpakanApiException`): the game server's `/api/axis/v1` API (players, activity, orders, analytics GET/PUT), Bearer `SALPAKAN_SYNC_TOKEN`
- `app/Services/Games/SalpakanSyncService`: the sync (`run($only, $seconds, $by)`), `pushAnalytics()`, `refreshAnalytics()`, `usdToPhpRate()`, `recomputeTotals()`
- `app/Services/Games/GameEcomOrderLogger`: writes game orders into `ecom_orders` / `ecom_order_items` (+ processed `ecom_refund_requests` for refunds)
- `app/Services/Acumbamail/AcumbamailClient` (+ `AcumbamailException`): `addSubscriber`, `unsubscribeSubscriber`; reusable by any venture

**Command & schedule**: `games:sync {game=salpakan} {--only=} {--seconds=600} {--by=console}` (`app/Console/Commands/GamesSyncCommand`), scheduled in `App\Console\Kernel` every 15 minutes with `--seconds=720 --by=scheduler` and `withoutOverlapping(30)`.

**Controllers** (`app/Http/Controllers/Games/`, all extend `SalpakanController`, which holds the shared filters, `period()`, `csv()` and `countries()`): `SalpakanPlayersController` (index, data, export, show), `SalpakanUsageController` (index, data, inactive, inactiveData, inactiveExport), `SalpakanSalesController` (index, data, totals, export), `SalpakanReportsController` (index, sales, usage, location — JSON for ApexCharts), `SalpakanSettingsController` (index, saveAnalytics, refreshAnalytics, syncNow, saveRate, retryAcumbamail).

**Routes** (single-level URLs, ids after `?id=`, all `->middleware('auth')`, route names `games-salpakan-{page}.{action}`): `/games-salpakan-players` (+ `-data`, `-export`, `-show?id=`), `/games-salpakan-usage` (+ `-data`), `/games-salpakan-inactive` (+ `-data`, `-export`), `/games-salpakan-sales` (+ `-data`, `-totals`, `-export`), `/games-salpakan-reports` (+ `-sales`, `-usage`, `-location`), `/games-salpakan-settings` (+ POST `-analytics`, `-analytics-refresh`, `-sync`, `-rate`, `-acumbamail-retry`).

**Views**: `resources/views/games/salpakan/` — `players`, `player`, `usage`, `inactive`, `sales`, `reports`, `settings`, shared partials `_styles` (stat tiles, DataTables CSS when `$tables`, includes `aniSensoAdmin.partials.dark`) and `_script-helpers` (toastr, `esc`, badges, `filterValues`). DataTables are server-side Yajra with `->escapeColumns([])`; every value is escaped in JS with `esc()`.

**Sidebar**: top-level **Games** (`bx-joystick`, active on `games-*`) with a nested sub-menu per game; **Salpakan Tactics!** (`bx-crown`, `games-salpakan*`) lists Players, Usage History, Inactive Players, Sales & Orders, Reports, Settings. A new game adds its own nested sub-menu under Games.

**Config & env**: `config/games.php` (`games.salpakan.*`: `api_url` = `SALPAKAN_API_URL`, `sync_token` = `SALPAKAN_SYNC_TOKEN`, `per_page`, `max_pages`, `overlap_seconds`, `activity_start`, `currency`, `usd_to_php_rate` = `SALPAKAN_USD_TO_PHP_RATE`, `acumbamail_list_id` = `ACUMBAMAIL_SALPAKAN_LIST_ID` (1571430), `ecom_order_prefix` `SAL`); `config/services.php` `acumbamail` (`key` = `ACUMBAMAIL_API_KEY`, `double_optin`, `per_run`, `pause_ms`, `max_attempts`). Secrets live only in the environment.

**Tests**: `tests/Feature/Games/*` with their own `phpunit.games.xml` (in-memory SQLite, game server and Acumbamail faked with `Http::fake`, stray requests refused). `GamesTestCase` forces SQLite before anything connects and refuses to run otherwise, because `.env` points at the production database. Run: `vendor/bin/phpunit -c phpunit.games.xml`.

**Scoping**: Shared by all admins (company infrastructure read by anee.io's news roundup); `usersId` records who added a row.

### 10.6 Streamr Module (2026-11-20)

**Purpose**: Streamr (wehelpdigital/streamr) is a separate SaaS with its own database; it never reads this one. It calls AXIS at `/api/streamr/v1` and AXIS calls it at `{STREAMR_APP_URL}/api/mother/*`, both signed with one shared secret. Streamr's plan and credit purchases land in `/ecom-orders` (store **"Streamr"**, order numbers `STR-YYYYMMDD-XXXX`); payment reviews, client actions and support are done in AXIS and applied by Streamr.

**Tables**: `streamr_clients`, `streamr_client_actions`, `streamr_orders`, `streamr_payment_proofs`, `streamr_desk_tickets`, `streamr_desk_messages`, `streamr_settings`, `streamr_api_requests` (one migration, `2026_11_20_100000_create_streamr_module_tables.php`, `hasTable` guards; see database-architect §2.5c). Models `App\Models\Streamr*` (extend `BaseModel`, `delete_status` + `scopeActive()`).

**API** (`routes/api.php`, `App\Http\Middleware\StreamrApiToken` + `throttle:120,1,streamr` — its own counter, the group's `throttle:api` excluded): `GET ping`, `GET config`, `POST orders` (multipart `payload` + `proof`, or JSON), `GET orders?numbers[]=`, `GET orders/{number}`, `POST orders/{number}/proofs`, `POST orders/{number}/ai-check`, `GET references/check`, `PUT clients/{streamrUserId}`, `POST support/tickets`, `POST support/tickets/{uuid}/messages`, `PUT support/tickets/{uuid}/status`, `GET support/updates`. Envelope `{success, data}` / `{success: false, error: {code, message, fields?}}`. Signature: `App\Services\Streamr\StreamrSignature` (HMAC-SHA256 of `"{timestamp}.{canonical}"`; canonical = raw JSON body, the multipart `payload` field, or `"{METHOD} {path}?{sorted query}"` for GET).

**Services** (`app/Services/Streamr/`): `StreamrOrderWriter` (ecom rows + proof bytes + AI notes; auto-approved → verified with invoice, query-builder updates so no self-doorbell), `StreamrAiNotes`, `StreamrOrderState`, `StreamrReferenceChecker`, `StreamrClientRegistry`, `StreamrDesk`, `StreamrCallbacks` (signed calls to Streamr, never throw), `StreamrOrderHookService`, `StreamrConfigBuilder`, `StreamrSettings`, `StreamrSales`, `StreamrBadges`, `StreamrApiLog`, `StreamrTime`, `StreamrApiException`.

**Order hook**: `App\Observers\StreamrEcomOrderObserver` (registered in `EventServiceProvider::boot()`) — on `EcomOrder` `updated` when `orderStatus` / `paymentVerificationStatus` / `deleteStatus` changed; returns at once unless the number starts `STR-` (no query for any other venture); then a signed `POST /api/mother/orders/changed` after the response. Every path that saves an order rings (verify, reject, status, refund, revert, delete); nothing in it can break the save.

**Pages** (`App\Http\Controllers\Streamr\*`, all `->middleware('auth')`, single-segment URLs, ids after `?`): `/streamr-sales` (+ `-data`, `-export`), `/streamr-clients` (+ `-data`, `-show`, `-export`, POST `-action`, `-refresh`), `/streamr-payments` (+ `-data`, `-one`, POST `-settings`, `-qr`), `/streamr-proofs?order=&n=` (receipt bytes, signed-in only, `private, no-store`), `/streamr-support` (+ POST `-reply`, `-status`), `/streamr-health` (+ POST `-ping`, `-retry`). Verify/Reject in Payment reviews call the existing `PUT /ecom-order-payments/{paymentId}/verify`. Views `resources/views/streamr/` (`_styles`, `_script-helpers`, partials for the modals). Sidebar block **Streamr** after Games (badges: payments to review + unread tickets, `StreamrBadges`, cached 60 s, zeros on any error).

**Config & env**: `config/streamr.php` — `STREAMR_APP_URL`, `STREAMR_API_TOKEN` (shared secret = Streamr's `MOTHER_API_TOKEN`; empty → the API answers 503 and nothing is sent), `STREAMR_STORE_NAME` (default `Streamr`, a permanent match key — never rename), `STREAMR_STORE_ID` (optional). Secrets live only in the environment.

**Tests**: `tests/Feature/Streamr/*` with `phpunit.streamr.xml` (in-memory SQLite, the real migration, Streamr faked with `Http::fake`, stray requests refused). `StreamrTestCase` refuses to run on anything but SQLite in memory. Run: `vendor/bin/phpunit -c phpunit.streamr.xml`. Never the default suite, migrations or tinker against `.env` (production).

### 10.7 LinkedIn Module (2026-11-28)

**Purpose**: The admin's own LinkedIn marketing, per admin (`usersId`). Outreach campaigns (a LinkedIn people search → connect request with an optional note → once they accept, wait N hours → message → optional follow-up after N days; stops when they reply), saved messages with merge fields, comment auto-replies (rules, optional DM to 1st-degree commenters), reports with charts. **Posting was removed on 2026-12-02** at the user's request ("it should already be managed in the scheduler in studio"): `LinkedinPostsController`, the posts page, `LinkedinOfficialApi` (OAuth, publishing), `LinkedinAi::writePost` and the OAuth/disconnect routes are gone; Studio's `LinkedinPlatform` posts to LinkedIn (and now owns `littleText()`). `linkedin_posts` stays: `sync_posts` reads the admin's own recent posts (Studio's included) so their comments are answered, and each post's "Answer comments" switch is on Comments > Your posts (`linkedin-comments.autoreply`). The `li*` settings columns are left unused.

**Engage and the random daily plan** (added 2026-11-28 at the user's request: "randomly auto comment posts by target customers" and "scheduled to happen randomly daily"): a campaign's `engageMode` (off | before | after | both connecting) picks whose posts get comments; since 2026-12-02 ("even if not yet connected, i should be able to auto comment on my prospects") new campaigns start on `both` and migration 2026_12_02_200000 moved every `after` campaign to `both`. `fetch_profile_posts` reads a random eligible prospect's recent posts (not one looked at in 5 days or commented on in 10; `dailyPostChecks` a day); `LinkedinEngage::choose()` keeps the newest post within `engageMaxPostAgeDays` with 40+ characters, never one already in `linkedin_engagements`; the AI writes a post-specific comment (`LinkedinAi::commentOnPost`, may answer SKIP for sensitive posts/ads; it is shown the admin's last 5 comments so the wording varies). Since 2026-12-02 ("not sellish, but how it can help") `engageMention` always | fits | off has the comment bring in, in one short line said as a peer's experience, how the admin's work helps (`engageServices`, else `aiVoice`; with neither it is off): no prices, links or call to action. With always, a post that gives no honest way in gets NOFIT and is skipped (`LinkedinEngage::skipNote`), never forced; migration 2026_12_02_100000 added the columns (new rows off, the rows there then always) in `linkedin:run`; `comment_post` likes then comments. Only AI comments go out without approval (`engageApproval` auto); saved `post_comment` messages are always held. `LinkedinDailyPlan` (stored in `linkedin_settings.dailyPlan`) rolls each Manila day: a random day off (`dayOffChance` %), a window = active hours starting up to 45 min late and ending up to 30 min early, connect requests = random 80-100% of what the daily/weekly limits allow (60-100% until 2026-11-29; defaults raised to 25/day, 120/week the same day by migration 2026_11_29_300000, which moved only rows still on the old 15/80), comments = random between `dailyCommentMin`..`Max`, each at a random time; invites and post comments go out only once a planned time has come (`dueCount`). Replies and messages to new connections are not planned (they follow events). Changing limits/hours re-plans the rest of the day (the day's random times again, keeping only those still ahead, so the rest of the day gets its share). A planned time missed by more than 30 minutes (`MISSED_AFTER_MINUTES`: Chrome or the computer was off) is dropped, not caught up, by `LinkedinDailyPlan::current()` (what the planner and screens use): turning on at 3 PM does about the afternoon's share, at its times, never a burst of the morning's; `missed` counts them and the status banner says so. The weekly limit counts by Philippine calendar day, today plus the six days before (`LinkedinDailyPlan::weekStart`), not the last 7x24 hours, so with a few active days a week the same weekday last week does not starve today's plan; the week's last active day plans all that is left (`lastActiveDayOfWeek`), so e.g. Tue-Thu at 40/day and 120/week fills the week on Thursday. Posts can be scheduled at a random time inside a window (`randomTime`, `randomDate`, `windowFrom`, `windowTo`). "Check posts now" on Engage (2026-12-02, `linkedin-engage.check-now`) puts a count in the cache (`LinkedinPlanner::engageNowKey`, at most `ENGAGE_NOW_PROFILES` = 5, never past `dailyPostChecks` or the people eligible per `engageProspects()`): the planner then leases one `fetch_profile_posts` per step at the usual pause, whatever the hours and today's plan; the comments written still go out only at planned times. **Connections fallback and personal comments** (2026-12-02: "if post can't find anything to comment on in the prospect list, then next step is to search for current contacts" and "make sure that ai personalizes the user"): when no campaign person is free, `findPostToComment` looks at one of the admin's own connections (`linkedin_contacts`, `LinkedinContact`; `engageContactsFree()` leaves out anyone who is also a prospect, same 5/10-day rests) if `linkedin_settings.engageContacts` (default on); when none is free either it leases `read_contacts` `{start, count: 40}` to read the next page of the connections list (`contactsStart`; a short page ends a pass and sets `contactsSyncedAt`, no new pass for 7 days; at most `CONTACT_PAGES_A_DAY` = 5). `read_contacts` needs extension 1.2.0+ (`LinkedinPlanner::extensionReadsContacts`, from `agentVersion`; the same `checkConnections` with a `start`); older extensions only get the newest connections, which `check_connections` results now also store. Engagements for connections carry `contactId` (no campaign); the Engage list labels them "Your connection". `LinkedinAi::commentOnPost` sends "About the poster" (name, first name, headline, role, business, location from the prospect or contact via `LinkedinMerge::forProspect`) and who they are to the admin (not connected yet / recently connected / own connection), and asks for the first name once, a specific detail of the post and, where it fits, their role/business/place. **Feed reading and 8-10 comments a day** (2026-12-02: "the goal is to do a comment for at least 8-10 per day. so its not the limit on profiles to look at"): looking at people one by one finds ~2-4% with a fresh post, so `findPostToComment` order is campaign person (profile check) → `read_feed` (extension 1.3.0+, `FEED_VERSION`; opens linkedin.com/feed in the pinned tab, scrolls 4 times, keeps original posts by 1st-degree people only, one per person, max `FEED_POSTS_PER_READ` = 6; `FEED_READS_A_DAY` = 8, `FEED_GAP_MINUTES` = 30, 5 when asked by hand) → one connection's profile → `read_contacts`. `dailyPostChecks` now limits only profile checks. `LinkedinResults::onReadFeed` keeps each author as a contact; a campaign person follows the campaign (none if its engageMode is off); anyone commented on or with a comment waiting in the last 10 days is skipped. Migration 2026_12_02_400000 set dailyCommentMin/Max to 8/10 where Max was under 10. "Check posts now" counts steps (profile checks and feed reads) and shows progress above the Engage list (`round()`); with profile checks used up it reads the feed instead of refusing. **AI connect notes** (2026-12-02: "create a good introduction that is personalized ... using ai for each user to connect"): `linkedin_campaigns.inviteAi` ("A personal note by the AI for each person" in the editor, form value `inviteTemplateId=ai`; migration 2026_12_02_500000 turned it on for campaigns without a saved note). `LinkedinInviteNotes::draftPending` (linkedin:run) writes `LinkedinAi::inviteNote` (first name, role/business/place, the recent post Engage saw, campaign notes; <= 200 chars, whole sentences) into `linkedin_prospects.inviteNote` for the next 3 'new' people per campaign; nothing while `notesBlockedUntil` (free accounts get few notes a month). `LinkedinPlanner::invite` waits for the note (`waitsForNote`) and sends it; an AI failure marks `lastError` 'ai_note_failed:' and the request goes without a note. `linkedin-campaigns.ai-note` writes an example for the editor (not saved). Tests pin the plan with `LinkedinTestCase::openPlan()`.

**How it talks to LinkedIn** (decided with the user 2026-11-28; Unipile was too expensive): LinkedIn's official API cannot search, invite, message or read personal-post comments, so those steps run in the **"DS AXIS LinkedIn Assistant" Chrome extension** (`resources/linkedin-extension/`, MV3) inside the admin's own signed-in LinkedIn tab. AXIS plans every step; the extension only executes (all LinkedIn specifics live in `linkedin.js`). Posting uses the **official API** from the server (developer app with "Share on LinkedIn" + "Sign In with LinkedIn using OpenID Connect"; the token lasts 60 days, no refresh for self-serve apps). The user was told LinkedIn's User Agreement forbids automation and accounts can be restricted; limits are conservative by default.

**AI welcome message** (2026-12-02, asked for by the user): campaign `messageAi` (migration 2026_12_02_700000, which also moved campaigns with no saved message to it and added `linkedin_prospects.welcomeDraft`). `LinkedinWelcomeMessages::draftPending` (run by `linkedin:run`) has `LinkedinAi::welcomeMessage` write the first message for each person who accepted in the last `WINDOW_DAYS` = 7 (thanks by first name, one specific thing, one easy question; what the admin does only as context; at most `WELCOME_MAX` = 600 characters; the connect note is passed so it is not repeated). `LinkedinPlanner::welcomeMessage` sends the draft after the campaign's `messageDelayHours`, like a saved message; candidates in AI campaigns need a draft and a recent acceptance, so old connections never block the queue. A failed draft is `ai_message_failed` and nobody gets a message. The campaign editor offers "A personal message by the AI for each person" with "Write an example" (`linkedin-campaigns.ai-note`, `kind=message`); the prospect panel shows a waiting draft. Test: `LinkedinWelcomeMessagesTest`.

**Check who accepted** (2026-12-02, asked for by the user): a button on Campaigns and Prospects (`linkedin/_check-accepted` + `_check-accepted-script`, which triggers `li:accepted` so the page refreshes) posts `linkedin-check-accepted`; `LinkedinPlanner::acceptedNowKey` makes the next `/next` lease `check_connections` (`manual: true`) whatever the hours and switches (it only reads), page after page of 40 newest connections (at most `ACCEPTED_NOW_PAGES` = 5) while a page is full and still newer than the oldest invite waiting (`waitingInvites`: invited/withdrawn in the last 60 days); `LinkedinResults::acceptedCheckPage` chains the pages and leaves `-result` {found, read, waiting} (or an error) for `linkedin-check-accepted.status`, which the button polls. The automatic hourly check still reads one page. Test: `LinkedinCheckAcceptedTest`.

**Comments on others' posts learn LinkedIn's own way** (extension 1.4.0, 2026-12-02): LinkedIn kept answering "Couldn't comment on this post. Please try again." to the extension's comment (the same `voyagerSocialDashNormComments` body other projects report working) while the admin could comment by hand. `observe.js` (a content script in the page's MAIN world) watches, never alters, LinkedIn's own requests; when the admin posts a comment by hand and LinkedIn answers 2xx, it hands `relay.js` (isolated world) the request's address, headers without csrf/cookies, and body with the words as `{{TEXT}}`, the post id as `{{THREAD}}` (kind kept: activity/ugcPost/share/groupPost), one-time ids as `{{RANDOM:..}}`, mentions emptied and any "as a company page" actor dropped. `background.js` checks it (`usableSample`), keeps it as `learnedComment`, and adds it to `comment_post` tasks; `commentPost` tries it first (same kind of id first), then its own body, on each id; a refusal that names another id (group posts) is tried next; only 400/403/422 move on. The failure message lists the ids tried and LinkedIn's codes, and the skipped note tells the admin to post one comment by hand, then "Comment now". Checked with a Node harness against a fake LinkedIn; not yet against real LinkedIn. **1.4.1** (same day, after a 1.4.0 run still tried only the activity id with nothing learned): `observe.js` reads only while a comment is being typed (or the address says comment), copies a `Request` body before LinkedIn sends it, finds the comment at any same-origin address (e.g. newer `/flagship-web/rsc-action/...` page actions) by the typed words, and posts both a copyable `sample` (path from the site root, `root: true`) and a `seen` record (address, status, body shape with every sentence hidden). `background.js` sends `seen` to `POST /api/linkedin/v1/seen` -> `linkedin_settings.agentCommentSeen` (migration 2026_12_02_600000); LinkedIn > Engage showed learned / seen-but-not-copied / refused boxes until the user had them removed once 1.5.x worked (2026-12-02); `agentCommentSeen` is still kept for diagnosis, and Engage only asks to update when refused comments meet an extension older than 1.5.0. The seen request showed LinkedIn's own comment box posting to `/flagship-web/rsc-action/actions/server-request` (the newer page stack), not `/voyager/api`. A learned page action may answer non-JSON: a 2xx counts as done unless the answer carries an error. Tests: `LinkedinCommentLearningTest`. **1.5.0** (same day: the learned request was refused too on activity:7533296108765360128, the only id found for that post): `comment_post` opens the post's page in the worker tab (`openInWorker`), and `commentViaPage` types the comment into LinkedIn's own comment box (`execCommand('insertText')`, so the page's editor sees typing), waits for its Post button to switch on and presses it. LinkedIn's page then sends its own request to the right thread; `observe.js` reports LinkedIn's answer (2xx = done; else `cannot_comment` "refused even from its own comment box", i.e. the words or the account; no answer and the comment not shown = `write_unknown`). Only `no_comment_box` (nothing sent) falls back to the request ways. Checked in headless Chrome on a stand-in post page (201, 400, no box: one send each). **1.5.1**: `runTask` closes the worker tab a comment step opened once the step is over (done, refused or timed out), 2 s later, and only when it is still the extension's own `workerTabId`; other steps keep their tab. **1.6.0** (connect requests two ways, 2026-12-02: "it paused and said - Send a connect request: LinkedIn says: too many requests. however i can still connect manually"): `background.js` `inviteTask` sends LinkedIn's request first; on `rate_limited` it opens the person's profile (`/in/<publicId>/`, else their member id, which LinkedIn redirects; `openInWorker` takes an `accept` check for that) in the worker tab and runs `invite_page` (`invitePage` in `linkedin.js`): finds their own top card from the `h1` (never "People also viewed"), reads Pending / Accept / 1st / Follow-only, presses Connect (or More > Connect, only inside that menu), types the note after "Add a note" (Premium upsell = `note_not_allowed`, nothing sent), presses Send, and reads LinkedIn's answer (limit notice = `invite_limit`; "unable to send / try again later" = `rate_limited`; toast or Pending = done; else `write_unknown`). The tab is closed after (`closeAfter`). For 12 hours (`inviteViaPageUntil` in chrome.storage) invites start on the profile page; `page_unusable` (the page showed no card/button) never reaches DS AXIS: the other way is tried, and only when both fail is `rate_limited` reported (the agent rests 6 h). Results carry `via: 'page'` and `withoutNote` (LinkedIn may send at once without a note); `onInvite` records it in `statusNote` and the activity log. An older extension's `rate_limited` on an invite gets a pause reason telling it to update to `LinkedinPlanner::INVITE_PAGE_VERSION`. Checked with a jsdom harness against 13 stand-in profile pages (scratchpad only); not yet against real LinkedIn. Tests: `LinkedinInvitePageTest`. **1.6.1** (same day: paused with "refused both ways" although LinkedIn's "Add a note" box had opened): LinkedIn draws that box inside a shadow root (`#interop-outlet`), out of reach of `document.querySelectorAll`, so 1.6.0 reported "did not open". `rootsIn` / `deepAll` now look in open shadow roots, closed ones through `chrome.dom.openOrClosedShadowRoot` (only `#interop-outlet`, custom elements and `data-testid*=shadow` hosts), and visible same-site frames; `topDialog`, `clickables`, the note field, menus and toasts use them, and the card wait carries on in the box if it is already open. `typeInto` types a textarea with `execCommand('insertText')`, else the value setter plus a composed `input` event (an uncomposed one stops at the shadow root's edge). When the page cannot be used, the message says what was there (`whatShows`: the box's heading and buttons, greyed-out ones marked, or how many boxes / shadow roots and the path). `LinkedinResults::inviteRestReason` puts it in the pause reason ("LinkedIn said too many requests. Their profile page did not work either: ..."); "refused both ways" is said only when LinkedIn's own Connect button was refused, with its words. Harness: 18 scenarios, 5 of them with the box in an open or closed shadow root or a frame. **1.6.2** (the admin: "when asking for a note, it should not send a note"): on the profile page LinkedIn's box always gets "Send without a note" (else its Send); "Add a note" is never pressed and the task's note is left out, so results always carry `withoutNote: true` (statusNote "Sent without a note, from their profile page", `inviteNote` empty). LinkedIn's own request (the first way) still sends the note.

**Engage replies** (extension 1.7.0, 2026-12-08: "have a reply if someone replies to your comment and react to that comment as well. of course you need to read the comment as well before replying"): each prospect's or connection's post the admin commented on through Engage (not the admin's own posts: those are Comments, `replyToComment`) is looked at again for `LinkedinEngageReplies::WATCH_DAYS` = 10 (7 until 2026-12-09: "we want to track those (maybe up to 10 days only)"; migration 2026_12_09_200000 put the last 10 days' comments let go by the old end back on, not ones with `repliesMissed` 3+) (`linkedin_engagements.repliesCheckAt`: first 90-180 min after the comment, then every 3-5 h on day 1, 8-12 h on days 2-3, 20-28 h to day 7, 36-48 h after, and one last look 0-90 min before `watchEnds()` when the next would pass it; `checkSoon` 2-4 h after an answer, only inside the window; the planner picks posts commented up to WATCH_DAYS + 1 ago; at most `CHECKS_A_DAY` = 150 looks, ~13 per comment at 8-10 comments a day, was 40; a post where the comment is not found `MAX_MISSED` = 3 times in a row, or whose looks fail, is let go). Task `engage_replies` (read): `linkedin.js` `engageReplies` reads the thread under the admin's comment through the comments GraphQL (`numReplies:10`, then the comment's own socialDetail when LinkedIn counts more), matching the comment by id or by its first 40 letters; when that fails it throws `api_unreadable` and `background.js` `engageRepliesTask` opens the post's page in the worker tab (`postPage`: `?commentUrn=&dashCommentUrn=` like LinkedIn's notifications) and reruns with `fromPage`: replies are the Reply buttons after the admin's comment that sit further right (indented), until the next top-level comment; "Load previous replies" is pressed; author from the aria label or `/in/` link, words from class hints or the unit's lines, time from "2h"/"1d". `LinkedinEngageReplies::ingest` keeps each reply once (`linkedin_engage_replies`, matched by id, else same person + first 40 letters): mine (flag, member id, public id or my name) never; already answered on LinkedIn (a message of mine after it) = replied; written > `TOO_OLD_DAYS` = 5 before found = skipped; emoji only = queued `likeOnly`; same person again = older skipped; > `ANSWERS_PER_THREAD` = 3 = skipped; no AI = held; else queued (`engageApproval` auto) or held, `dueAt` 15-60 min later. `draftPending` (linkedin:run) has `LinkedinAi::answerReply` read the post, my comment, the conversation so far and the reply and answer it (1-3 sentences, never their name first since LinkedIn tags them, no pitch unless asked, `SKIP` for spam/hostile/sensitive = skipped). Task `engage_reply` (write, counts in `dailyReplyLimit`): the post's page opened at the reply (`&replyUrn=&dashReplyUrn=`); their Like pressed unless `aria-pressed`, their Reply pressed, the answer typed at the end of LinkedIn's box (after its mention), its Reply/submit button pressed; observe.js's 2xx = done, else the answer showing on the page, else `write_unknown`; an answer of mine already under theirs that names them = done without typing (`skipped: 'answered'`). Errors: `reply_not_found`, `no_reply_box` (3 tries, then failed, "Reply now" to retry), `not_found` = skipped. `observe.js` no longer learns from a body naming a comment urn (an answer to a reply). Engage page: a "Replies to you" tab (approve / Reply now / AI write / skip, like checkbox), "Check replies now" on commented posts, a switch `linkedin_settings.engageReplies`, a red update notice for extensions before 1.7.0 (planner never asks them; `supported()`). Migration `2026_12_08_100000_create_linkedin_engage_replies`. Checked with 11 stand-in post pages in headless Chrome (classic nested comments with ids, the newer flat page with only indentation, load-previous, emoji, gone reply, already answered, API JSON, API refusal); not yet against real LinkedIn. Tests: `LinkedinEngageRepliesTest`.

**Flows** (extension 1.8.0, 2026-12-14, the user: "create an ai powered flow based on ai based if or else, and this should be more dynamic because we can add more elements into the flow like about comments, etc.", the same idea as Lead Finder's AI email flows): LinkedIn > Flows (`/linkedin-flows`, sidebar item right after Dashboard since 2026-12-15, badge = approvals + people who need you + unseen notices). A flow is drawn with the SHARED builder `public/ai-flow/ai-flow-builder.js` + `.css` (`AiFlowBuilder.create(el, {kinds, flow, stats, context, validate, onSave})`, the same JSON v1 as Lead Finder: `{version: 1, steps: [{id, kind, data, branches: [{key, label, steps}]}]}`; no OutreachEngine class is used). Step kinds (`LinkedinFlowGraph::KINDS`, labels in `KIND_LABELS`): `start` (who goes in: campaign people new/connected/both, picked campaigns or all; the admin's own connections; people who commented on my posts in the last N days; words to match; at most N a day), `view_profile`, `follow`, `like_post`, `comment_post` (AI, instruction), `connect` (no note / saved note / AI note), `wait` (minutes/hours/days), `wait_accept` (Accepted / Not accepted after N days, optional withdraw), `is_connected`, `message` (saved / written / AI), `wait_reply` (Replied / No reply after N), `decision` (AI picks one of up to 10 described choices + "Anything else"; reads their reply, the post or the comment), `ai_reply`, `check_comments`, `reply_comment`, `comment_answered`, `notify` (a notice for the admin + a stage mark), `end`, `goto` (a loop must pass a waiting step). A branching step and End / Go to are last in their lane. Each step's data has "send by itself" (otherwise it waits for the admin's OK on the Review page, `/linkedin-flow-review`) and AI instructions are in the admin's voice (`LinkedinAi::voiceText`, no temperature to Claude, the style reference is never named). Flow settings: `aboutMe` (what the AI may say about my work) and `replyRule` continue | stop | goto (a reply that comes while the person is at a step that does not read replies). Starters (`LinkedinFlowStarters`, created OFF): plain, friendly, not salesy. **Engine** (`app/Services/Linkedin/Flows/`): `LinkedinFlowEngine` (from `linkedin:run` every minute: enrols each ON flow's Start, moves due people, at most 25 hops a tick, loop guard 300 visits; AI texts 8 a tick; outcomes wait / approval / needs_you / branch / goto / end), `LinkedinFlowPlanner` (called from `LinkedinPlanner::next()` right after the my-stats / comment-reply / engage-answer steps: hands `linkedin_flow_actions` rows to the extension inside the same active hours, daily plan, pauses and limits as the campaigns, plus `VIEWS_A_DAY` 40, `FOLLOWS_A_DAY` 15, `LIKES_A_DAY` 30; its own `check_replies` with `all: true` and `check_connections` when a flow waits), `LinkedinFlowResults` (`LinkedinResults::apply` routes every task whose payload has `flowActionId`, and `flowReplies` checks, here; `UNCLEAR` codes settle a write as `unknown` = most likely done and NEVER hand it out again; clear refusals `cannot_follow`, `cannot_like`, `not_connected`, `not_found`... skip the step; others are retried at most 3 times), `LinkedinFlowAi` (decisions as JSON choice + reason; messages, replies, comments), `LinkedinFlowGraph` (clean + validate + branch defs; warnings for message steps with no connect above, 1.8.0 steps on an older extension), `LinkedinFlows` (installed / supported(`EXTENSION_VERSION` 1.8.0) / one person in one live flow: `liveProfileIds`, `withoutLive`). One flow at a time per person (`linkedin_flow_runs.activeKey` unique) and never back into the same flow; campaigns, welcome messages, invite notes and Engage leave people in a live flow alone (`LinkedinFlows::withoutLive`), and nothing changes when no flow is ON (flows are OFF by default). Message steps (message, ai_reply) wait while LinkedIn > Settings > Messages is off (`messagesEnabled`, off since 2026-12-03) and the pages say so (`LinkedinFlows::messagesNote()`). A flow can be switched on only when valid, with the extension connected and an AI key when it uses AI. Removing steps people are on needs a confirm (409, `AiFlowBuilder.confirm`); they move to the next step. Pages: list + starters (`linkedin/flows`), editor with per-step numbers, People table and a per-person timeline with Retry / Skip / Stop (`linkedin/flow-edit`), Review (approvals with editable text, people who need you, notices, the AI's choices; `linkedin/flow-review`). Extension kinds new in 1.8.0 (handed out only when `agentVersion` >= 1.8.0; `LinkedinAgentToken` now saves a changed X-Agent-Version at once): `view_profile` and `follow` (the person's profile page in the extension's own tab, closed afterwards; follow uses the card's Follow button or the More menu, never "People also viewed"; already following → ok `{skipped: 'already'}`; no sign after the click → `write_unknown`), `like_post` (LinkedIn's reaction call; a 5xx / lost answer → `write_unknown`, not tried again), a flow's `message` (kind `flow`: refused only when LinkedIn says not connected), `check_replies` with `all` (their messages since, oldest first, as `texts`), `read_my_stats`. New error codes: `cannot_follow`, `cannot_like`, `profile_unreadable`, `stats_unreadable`, `api_unreadable`. Tables: `linkedin_flows`, `linkedin_flow_runs`, `linkedin_flow_events`, `linkedin_flow_actions` (+ `flowRunId` on prospects / engagements, `flowRepliesCheckAt` on settings; migration `2026_12_14_170000_create_linkedin_flows`). Tests: `LinkedinFlowsTest`, `LinkedinFlowEngineTest`; the extension's new steps were run in real headless Chrome against a fake LinkedIn (agent H harness, scratchpad only).

**Campaigns and Engage folded into Flows** (2026-12-15, the user: "in linkedin, looks like campaign and engage is redundante with the idea of flows so put all of these process in flows and make sure it still works. also move the flows on top after the dashboard"; the extension did not change): the sidebar is Dashboard, Flows (badge), Prospects, Messages, Comments, Settings; GET `/linkedin-campaigns*` and `/linkedin-engage*` redirect to `/linkedin-flows` (the route names `linkedin-campaigns.index` / `linkedin-engage.index` stay on the redirects). **Search flows** (what a campaign was): the Start step's `search` source (`searchMode` builder | url, `searchKeywords/Title/Network` or `searchUrl` (a LinkedIn people search; Sales Navigator refused), `maxProspects`, `exclude`, `searchNotes`, `engageMode` off | before | after | both, `engageWhileOff`) keeps a `linkedin_campaigns` row as the flow's search record (`flowId`; `LinkedinFlows::syncSearch`: `active` only while the flow is on and searching). The planner's `search` step fills it page by page as before, and the engine takes people just in time (`LinkedinFlowEngine::SEARCH_AHEAD` = 5, or the day's connect requests). The older `campaigns` start source only takes searches no flow owns. Connect (no note / saved note / AI note, `withoutNote`), Wait until they accept (withdraw after N days; this was `withdrawAfterDays` in Settings and is now per flow), the welcome message N hours after they accept, wait for a reply, the follow-up after N days, and stop on reply are ordinary flow steps. The flows list has "Search now" (`linkedin-flows.search-now`); "Write an example" for AI notes and messages is `linkedin-flows.try-ai`; "Check who accepted" is on Flows and Prospects and counts live flow runs with no prospect too (`LinkedinPlanner::waiting()` → {count, oldest}; `LinkedinFlowResults::connections()` returns how many flow people were found accepted). **The comment flow** (`linkedin_flows.kind = posts`, `LinkedinPostsFlow`, one per admin, `make()`): four fixed steps (`posts_start`, `post_comment`, `post_replies`, `end`; the builder shows no "+"). They are Engage's settings, which stay in `linkedin_settings`: `graph()` builds the steps from them, `read()` + `apply()` write them back, and `engageEnabled` follows the switch (`LinkedinFlows::syncEngage`). The planner's Engage steps, `LinkedinEngage`, `LinkedinEngageReplies` and the daily plan are unchanged: 8-10 comments a day at random times; feed / profile / connections discovery; AI comments with mention and NOFIT / SKIP; "Check posts now" (`linkedin-flows.comments-check-now`); replies under my comments. `engageApproval` auto = "send by itself" on the comment step. The flow page shows the comments list under the builder (`linkedin/_engage-list` + `_engage-list-script`, served by `LinkedinEngageController` on `linkedin-flows.comments-*`), plus a notice when LinkedIn refused comments from an extension before 1.5.0 or when the extension is too old to read the feed, connections or replies. The Review page has a "Comments on people's posts" card. **One live flow per person**: the comment flow works from a pool of fresh posts each day, not per person, so nobody is ever "in" it and the rule holds. It comments on a search flow's people only when that flow's Start says so (`engageMode`) and the flow is on, or has "Keep commenting on their posts while this flow is off" (`engageWhileOff`). Both go through `LinkedinCampaign::scopeCommentable`, used by `LinkedinPlanner::engageStage` and `LinkedinEngageController::whyNobody`. People live in any other flow are left to that flow (`LinkedinFlows::leftToFlows`). **Conversion** (`LinkedinFlowConversion::run()`; run by migration 2026_12_14_170200 and again by `linkedin:run` while `needed()`; marker `linkedin_settings.flowsConvertedAt`; running it again changes nothing):

- **Each campaign not deleted becomes a search flow.** The graph is Start s1 → Connect c1 → Wait until they accept a1 (its withdraw days, else 90) → welcome m1 → reply r1 → follow-up m2 → reply r2, ending at e1-e5. It keeps the same texts (saved, AI or none), delays and on/off (on = campaign active AND Outreach on).
- **`engageWhileOff`** = the campaign was active, Outreach was off and engageMode was not off. Engage used to go on commenting while Outreach was off.
- **People carry on at the matching step:**
  - new → no run; the Start takes them. If one is locked with a leased invite task, they get a run at c1, which sees whether the request went out.
  - invited → a1, counted from their invite.
  - connected → m1, counted from accepting; a waiting `welcomeDraft` becomes a ready action. They finish instead when there is no welcome, or the AI welcome is past `LinkedinWelcomeMessages::WINDOW_DAYS`.
  - messaged → r1; followed_up → r2.
  - replied / withdrawn → finished.
  - skipped / failed → left as they are.
  - Someone live in another flow stays there.
- **Engage becomes the comment flow**, on when Engage was on.

Settings lost its Outreach and Engage switches (each flow has its own switch); the `outreachEnabled` column stays. **Messages off**: no message step writes anything in any mode. The step waits, is looked at again every 30 min, and the step's note says why. Switching Messages back on rewrites the AI drafts and wakes the runs waiting at message steps (`LinkedinFlows::rewriteAiMessages`), so a saved message edited meanwhile goes out with the new wording. Deleted since (unused): `linkedin/campaigns.blade.php`, `linkedin/engage.blade.php`, `LinkedinInviteNotes` (+ its test) and `LinkedinCampaignsController`; `LinkedinWelcomeMessages` stays only for `WINDOW_DAYS`. Tests: `LinkedinFlowConversionTest` (10: every state, a second run, nothing sent twice). The campaign and Engage tests now prove the same things through flows (`LinkedinTestCase::searchFlow`, `postsFlow`, `postsFlowUrl`, `runFlows`).

**Reports tab** (2026-12-15, the user: "for the flows have another tab to have better reporting with graphics to make it easier for the results so far to see"; Lead Finder > Flows and Studio > Flows got the same tab): LinkedIn > Flows has two tabs, Flows (the list, the default) and Reports (`/linkedin-flows?tab=reports` opens it; switching tabs rewrites `?tab=` with `history.replaceState`). ApexCharts (`build/libs/apexcharts`) and the shared `public/axis-charts/axis-charts.js` + `.css` (`AxisCharts.base / render / colorsFor`, `.axc-*` tiles, meters, filters, table view) load only the first time Reports opens. One JSON endpoint: GET `/linkedin-flow-reports-data?range=7|30|90|all&flow=all|{id}` (`linkedin-flows.reports-data`, `LinkedinFlowsController::reportsData`; an unknown range is 30 days, an unknown or deleted flow is all flows) → `App\Services\Linkedin\Flows\LinkedinFlowReports::build()`: aggregate GROUP BY queries for the signed-in admin only, deleted rows left out, days in Asia/Manila; "All" runs from the first day anything happened (at most 730 days) and past 90 days the days are summed into weeks starting Monday. Views `linkedin/_flow-reports` (range buttons 7 / 30 / 90 / All, the flow picker, KPI tiles) and `_flow-reports-script` (the charts; included in the Flows page script). It shows: tiles with sparklines (people in flows now, connect requests sent, accepted + acceptance rate, messages sent, people who replied + reply rate, comments on people's posts, replies to my comments answered, followers + the change); by day: requests and accepts, messages and replies, comments and answered replies, followers; for one flow: how far people got (bars in step order, count and % of the first step) and what the AI decided (each AI decision step's choices); flows side by side (acceptance and reply rate meters, largest first); the comment flow (comments a day against the daily plan band, replies under my comments and what became of them); when people accept and reply, by hour. The picker's scopes: all flows (no steps: a "Pick a flow" card), one people flow (its numbers, steps and AI choices; it is in bold in the comparison), the comment flow (comment numbers only). Every chart card has "Show as table"; empty charts show "No results yet" and a hint. **Where each number comes from** (a tile is the sum of its chart): requests, accepts and replies from `linkedin_flow_runs` (`invitedAt`; `connectedAt` where `invitedAt` is set; `replyAt`); the conversion carried the campaigns' history into the runs. Messages are `linkedin_flow_actions` of kind message / ai_reply, done or unknown (`doneAt`), plus prospects' `messagedAt` / `followedUpAt` before `flowsConvertedAt` (joined by `flowRunId`). Comments are `linkedin_activity` `post_commented` rows. Answered = `linkedin_engage_replies` replied, not like-only (`answeredAt`). Followers = `linkedin_my_stats`. The rates are cohorts: acceptance = of the requests sent in the range, how many were accepted so far; reply = of the people whose last message went in the range (`sentCount` > 0, `lastSentAt`), how many replied. Steps: the people who went in during the range (`startedAt`) and the distinct steps they reached (enter / step events). Someone the conversion placed part-way down also counts at every step above their first one (`LinkedinFlowGraph::path($id)` = that step's ancestors). Go to steps are left out. AI choices = `branch` events of decision steps. Two ApexCharts 3.54 quirks are handled in the script: `destroy()` leaves a redraw queued by a resize in the last 150 ms, which would draw the gone chart with no width ("NaN" console errors), so `resizeTimer` is cleared first; and a left-anchored label is pulled back over a short bar, so tip labels are centred and padded to one width (`repTips`). Test `LinkedinFlowReportsTest` (7: the numbers for a seeded mixed account, one flow, the comment flow, the range filter, another admin's data, an empty account, the tab and its lazy loading).

**My follower count → Studio Page growth** (extension 1.8.0, 2026-12-14, the user: "In the page growth, linkedin follower count are not tracked down."): LinkedIn's API gives a member's follower count only to Community Management apps (`r_member_profileAnalytics`), which Studio's sign-in does not have, so `LinkedinMyStats` asks the extension once a day, inside the active hours, even with outreach and comments off (`LinkedinPlanner` hands `read_my_stats` first when `LinkedinMyStats::due()`; a failed read is tried again after 3 hours). The extension reads LinkedIn's own `/identity/profiles/{me}/networkinfo` (followersCount, connectionsCount), else opens my own profile page in its tab and reads "1,234 followers" / "500+ connections" ("500+" is no count: null, the last known one is kept). Each read: `linkedin_settings.myFollowers / myConnections / myStatsAt` (+ `myStatsTriedAt`, `myStatsNote`), a `linkedin_my_stats` row per day, and today's `studio_account_stats` row (followers) for every Studio `linkedin` account of the same admin (`LinkedinMyStats::toStudio`). `StudioAccountStats` reads LinkedIn rows through `LinkedinMyStats::forStudio()`, which says plainly why there is no number yet ("The LinkedIn module is not set up here", connect the extension, "Needs the LinkedIn extension 1.8.0 (connected: x)", "Read once a day ... Last try: ..."). History starts at the first read (nothing earlier can be had). Migration `2026_12_14_170100_create_linkedin_my_stats`; test `LinkedinMyStatsTest`.

**Tables**: `linkedin_settings`, `linkedin_templates`, `linkedin_campaigns`, `linkedin_prospects`, `linkedin_posts`, `linkedin_reply_rules`, `linkedin_comments`, `linkedin_activity`, `linkedin_agent_tasks`, and since 2026-12-14 `linkedin_flows`, `linkedin_flow_runs`, `linkedin_flow_events`, `linkedin_flow_actions`, `linkedin_my_stats` (one migration `2026_11_28_100000_create_linkedin_module_tables.php`, `hasTable` guards; see database-architect §2.5d). Models `App\Models\Linkedin*` (extend `BaseModel`, `delete_status`, `scopeActive()`, `scopeForUser()`).

**Extension protocol** (`routes/api.php`, `/api/linkedin/v1`, `App\Http\Middleware\LinkedinAgentToken` = `Authorization: Bearer lia_…`, only its sha256 is stored in `linkedin_settings.agentTokenHash`; `throttle:60,1,linkedin`): `GET ping`, `POST next` → `{task: {id, type, payload} | null, wait, message}`, `POST report` `{taskId, ok, result, error: {code, message}}` → `{wait}`, `POST state`. Task types: `whoami`, `search` (the extension opens the search page in its own pinned tab), `invite`, `check_connections`, `message` (kind prospect | comment; follow-ups carry `onlyIfNoReplySince`), `check_replies`, `withdraw`, `sync_posts`, `fetch_comments`, `reply_comment`. Error codes: `logged_out`, `challenge`, `rate_limited` (the whole agent pauses), `invite_limit` (invites pause 3 days), `note_not_allowed` (resent without a note; notes blocked 7 days), `already_invited`, `already_connected`, `not_found`, `cannot_invite`, `not_connected`; anything else is retried 3 times. Leases expire after 8 minutes; a late report still applies (the extension keeps an outbox). `write_unknown` (a write LinkedIn answered with 5xx/unreadable) on a message or comment reply is recorded as sent with a note, never repeated (LinkedIn's comment endpoint 500s after creating the comment). Before every invite and commenter DM the extension reads the relationship first. Withdrawing old requests is experimental and off by default (`withdrawAfterDays` 0). Sales Navigator searches are not supported. The extension's query ids (top of `linkedin.js`) rotate with LinkedIn deploys; a Node check of its parsing lived only in the build session's scratchpad.

**Services** (`app/Services/Linkedin/`): `LinkedinPlanner` (the next step: one at a time, active hours, a random pause after write steps, daily/weekly limits counted from `linkedin_activity`; order: comment replies, commenter DMs, welcome messages, connection check, reply check, post sync, comment fetch, follow-ups, invites, search, withdraw), `LinkedinResults` (applies reports; untrusted-input readers `profileId/str/url/distance/time`), `LinkedinReplyEngine` (stores comments, first matching rule wins; never auto-answers own comments, ones already answered, ones before `commentsEnabledAt`, or a 2nd comment by the same person on a post; `draftPending()` writes AI replies), `LinkedinMerge` (`{first_name}`, `{first_name|there}`, `{Hi|Hello}` variations), `LinkedinAi` (Claude/GPT/Gemini from the module's own AI settings; since 2026-12-02 no `temperature` to Claude (current models answer 400), `max_tokens` at least 4,096 with effort low and `fallbacks: default`, Gemini 2.5+/OpenAI reasoning models get the same thinking room, Gemini thought parts are dropped and its key goes in `x-goog-api-key`; `retryFailedDrafts()` puts comments/replies that failed 3 times back for `linkedin:run` when the AI settings are saved or the test passes; `StudioText` got the same provider fixes), `LinkedinReports`, `LinkedinExtension` (zip with this server's URL in `config.js`), `LinkedinBadges`.

**Command & schedule**: `linkedin:run` every minute (`withoutOverlapping(10)`): writes pending AI replies and AI comments on prospects' posts (`LinkedinEngage::draftPending`). The Engage page also writes each blank held/queued comment as the list opens (`draft` action with `auto=1`, one at a time, stops after 2 failures in a row); the answer is saved on the row (note "Written by the AI: check it, then approve"), so the admin only approves. LinkedIn AI errors answer 422, never 502 (a proxy can swap a 502 for its own page, which left only "The AI did not answer."). Tests: `tests/Feature/Linkedin/LinkedinAiWritesTest.php`.

**Pages** (`App\Http\Controllers\Linkedin\*`, all `->middleware('auth')`, single-segment URLs, route names `linkedin-{page}.{action}`): `/linkedin` (dashboard & reports, + `-data`), `/linkedin-campaigns` (since 2026-12-15 only GET redirects to `/linkedin-flows`, as `/linkedin-engage` and both `-data`), `/linkedin-prospects` (+ `-data` Yajra, `-show`, POST `-action`, `-export`), `/linkedin-messages` (+ POST `-save`, `-delete`, `-preview`), `/linkedin-comments` (+ `-data`, POST `-action`, `-autoreply`, `-rules`, POST `-rule-save`, `-rule-delete`), `/linkedin-flows` (2026-12-14, `LinkedinFlowsController`: + `-data`, POST `-create`; `/linkedin-flow-edit?id=`, `-get`, POST `-check`, `-save`, `-switch`, `-delete`, GET `-runs`, `-timeline`, POST `-run-action`; `/linkedin-flow-review` + `-review-data`, POST `/linkedin-flow-action`, `-seen`; 2026-12-15 POST `/linkedin-flow-search-now`, `-try-ai`, and the comment flow's list on `LinkedinEngageController`: GET `/linkedin-flow-comments-data`, POST `-comments-action`, `-comments-check-now`, `-comments-check-stop`, `-comments-reply-action`, `-comments-check-replies`, route names `linkedin-flows.comments-*`; the Reports tab's GET `/linkedin-flow-reports-data`, `linkedin-flows.reports-data`), `/linkedin-settings` (+ POST `-save` by section, `-token`, `-resume`, `-test-ai`, GET `-download`). Views `resources/views/linkedin/` with partials `_styles` (scoped `#li`, modals `.li-modal`) and `_script-helpers`. Blade's `@json()` splits on commas: put `pluck('a', 'b')`-style expressions in `@php` first. Sidebar block **LinkedIn** after Streamr (badge: comment replies waiting for approval).

**Tests**: `tests/Feature/Linkedin/*` with `phpunit.linkedin.xml` (in-memory SQLite; LinkedIn and the AI faked with `Http::fake`). Run: `vendor/bin/phpunit -c phpunit.linkedin.xml`.

**Messages switch** (2026-12-03, the admin wanted to rewrite the messages first): `linkedin_settings.messagesEnabled` (migration `2026_12_03_100000`, existing rows set OFF, new rows on). Off, `LinkedinPlanner` skips `welcomeMessage`, `followUp` and `messageCommenter` (connect requests, comment replies, Engage and checks go on) and `LinkedinWelcomeMessages::draftPending` writes no AI welcomes; Settings > What runs has the switch (an older page that does not send it leaves it alone), Campaigns shows a "Messages are paused" banner (Flows since 2026-12-15, where message steps wait and write nothing while it is off), the dashboard "Messages paused". Switching it back on clears unsent `welcomeDraft`s so they are written again with the new instructions; saved-message (template) texts are rendered when sent, so they need nothing. Queued DMs to commenters keep the text they were queued with. Test: `LinkedinMessagesSwitchTest`.

### 10.8 Studio Module (2026-11-29)

**Purpose**: Make short social videos and photos (record with a platform-sized frame, upload, or AI), edit them in a browser video editor (sizes and length per platform, cut/delete/reorder clips, overlay layers with enter/exit effects, sound and free music, trivia/title texts in each brand's theme), export MP4/JPG, and schedule them to every connected account of **anee.io, John Tugare and Dragon Scale Games** (and, since 2026-12-09, **Friday Tech Tambayan**, the user's weekly tech podcast: theme `fridaytech`, glass cards in navy/orange/cyan, Montserrat, logos `studio-app/brands/ftt-*.png`, platforms Facebook, Instagram, YouTube, TikTok, LinkedIn (the admin's own profile); migration `2026_12_09_400000`; sample words for every Post designer template under the theme key `fridaytech` in `studio-design.js` SAMPLES and the packs' `D.addSamples`; its own ready-made Post library posts) (Facebook Page, Instagram, YouTube, TikTok, LinkedIn, X). Tables `studio_*` (database-architect §2.5e), flow in logic-architect §8d.

**Front end, no build step** (`public/studio-app/` — not `public/studio/`: a folder named like the `/studio` route makes the web server answer `/studio` with a 301 to the folder and a 403; loaded by `studio._scripts`, cache-busted by a fingerprint of the content: `StudioStorage::versioned()`, never filemtime, since Laravel Cloud dates every deployed file 1 Jan 1980 and serves `public/` with `max-age=14400`): `js/studio-core.js` (`Studio.api` with CSRF/419 retry, `Studio.upload` chunked, `probe`, `fetchBlob`, synthesised SFX, `Studio.mediabunny()` lazy import, and since 2026-12-09 (the user: "there should be no alert boxes, all modal only") `Studio.confirm(message, {title, ok, cancel, danger, icon})` → Promise<boolean> and `Studio.ask(message, {title, value, placeholder, maxlength, ok})` → Promise<string|null>: Bootstrap modals built on the fly (`.studio-dialog`, `text-dark`), Enter answers, Esc / Cancel / a click outside does not, they open over an already open modal (z-index 1070, its focus trap rests until they close, `modal-open` kept); every Studio page and script uses them: never `window.confirm` / `prompt` / `alert` in Studio code), `js/studio-render.js` (`Studio.R`: the compositor — `renderFrame`, main-clip fit cover/contain/blur + zoom/pan, overlays by box {x,y,w,rot} as fractions of the frame, enter/exit effects (34 in, 30 out: `R.ENTER`/`R.EXIT`; `R.anim` also gives sx/sy, bright, wipeDir, iris, blinds, glitch and `R.revealClip` clips the reveal), loops while on screen (`item.loop` {type, speed, amount}, `R.LOOPS`), camera motion on photos/clips (`item.motion` {type, amount}, `R.MOTIONS`, `R.motionAt`), flips (`flipX`/`flipY`), 28 looks (`R.LOOKS`, some with `tint` [[colour or @token, alpha, blend]] or `duo` (brand duotone)) scaled by `lookAmount`, with the hand adjustments composed (`R.filterString`: brightness/contrast/colour multiply, the rest add), text variants trivia|title|lower|bubble|caption|plain with `*highlight*`; letter and word animations on every variant but trivia (`item.tanim` {in, inDur, loop, speed, amount, out, outDur}; `R.TEXT_IN` 15 incl. typewriter with cursor, letters fade/rise/drop/pop/spin/land/slide/focus, words pop/rise/slide/fade, scramble, karaoke; `R.TEXT_LOOP` wave, bounce, swing, jitter, pulse, rainbow, party colours, shimmer, neon; `R.TEXT_OUT` 8 incl. backspace; `drawLines` draws through `drawLinesAnimated` while `TA` is set: glyphs on a layer, outlines first, then one shadow under the whole text; `boxAlpha()` fades bubbles/bars/labels with them; `R.textAnimates(item)`); text is sized by the frame's SHORT side so it survives 9:16↔16:9; `R.rnd(n)` is the only randomness, so preview = export), `js/studio-fx.js` (`Studio.R.fx`, editor only, loaded after the compositor: tints/duotones, `filters.warmth`/`fade`, the 16 effects `item.fx = {key: 0..1}` (`R.FX`: vignette, grain, glow, lightleak, rgb, glitch, vhs, film, shake, pixelate, letterbox, snow, confetti, sparkles, bokeh, hearts) drawn through pooled offscreen layers (`drawSource`, PNG shapes kept by a destination-in mask), effect layers (items `type: 'fx'` on an overlay track change everything drawn under that track: `drawLayer`, with opacity and fadeIn/fadeOut; `E.addFxLayer` puts them on an "Effects" track under the text tracks), and 25 transitions between main clips (`clip.trans = {type, dur}` from the clip before, `R.TRANSITIONS`, `transitionAt`/`drawTransition`; the clip before shows on for `R.tailOf(project, item)` seconds, playing on in its file while it has footage, else holding: the preview players and the export's `ClipReader(tail)` both follow it), and the panel previews `paint`/`paintTransition`/`sample`; falling/floating things are a registry `R.fx.particles[key](g, amount, w, h, t, u, brand)` for every `R.FX` entry with `group: 'particles'` (and `sit`, the situation it suits), and an effect layer of only those draws straight onto the frame), `js/studio-stickers.js` (2026-12-01: `R.shapes` (star, heart, crescent, parol, lantern, cnLantern, bulb, pennant, candle, flame, bat, dove, palay, flower, snowflake...), 71 vector stickers `R.STICKERS[key] = {label, cat, ar, colors (hex or @token), text?, draw(g, t, P, o)}` drawn in a 100-high box, most moving on their own (lights chase, flames flicker, lanterns swing), in `R.STICKER_CATS` (Christmas, New Year, Chinese New Year, love, Lent & Easter, Ramadan & Eid, Filipino, farm, Undas & Halloween, party, badges & social); badges write `sticker.text`; `emoji` writes any emoji (`R.EMOJI_SETS`); `baybayin` transliterates what is typed (`R.toBaybayin`: kudlit for e/i and o/u, virama for a lone consonant, ng as one letter, f→p, v→b, c→k/s) in Noto Sans Tagalog (loaded by `studio._styles` and `E.fontsReady`); `R.deco.drawSticker` (a layer when `shadow`/`outline`, so one shadow and a die-cut white edge), `paintSticker`, `palette`), `js/studio-decor.js` (32 falling/floating things in all, by situation `R.SITUATIONS`: snowflakes, leaves, petals, flowers, butterflies, rain, falling stars, fireworks, streamers, glitter, polka dots, balloons, bubbles, sky lanterns, fireflies, embers, gold coins, peso bills, rice grains, moons & stars, baybayin letters, floating light, light rays, doves, bats, music notes; and 29 animated frames `R.FRAMES[key] = {label, cat, colors, quiet?, draw(g, W, H, t, P, u, brand)}` in `R.FRAME_CATS`: Christmas lights, hanging parols, garland, snow & icicles, gold/fireworks/polka dots, confetti edges, birthday, marquee, banderitas, Buwan ng Wika (banig weave + scrolling baybayin), blue/red/yellow ribbons, hanging lanterns, Islamic arch with geometric stars, okir & langkit bands, red lanterns, Lent violet & palms, Easter lilies, candles, hearts, flower corners, palay field, summer, rainy, cobwebs & bats, gold laurels, neon, brand border, film strip, polaroid; `R.deco.drawFrame` with opacity and fades, `paintFrame`), `js/studio-calendar.js` (`Studio.Cal`, shared with the Post designer: `when` rules md / nth / after (first weekday on or after a date) / easter offset / lunar / hijri (Intl islamic-umalqura, every match in the year, cached per year) + `span`; `nextOf`, `whenText`), `js/studio-occasions.js` (`R.OCCASIONS`, 60 packs: Christmas season, New Year, Chinese New Year (zodiac element and animal filled in), Lent days, Easter, feasts, Undas, Ramadan, Lailatul Qadr, both Eids, Amun Jadid (Hijri year filled in), Maulid, Isra' Mi'raj, civic days, Buwan ng Wika, festivals, family days, farm & seasons, payday (15th / month end), double-day sales, everyday business; each `{key, name, cat, when | next(), span, approx, tone festive|proud|quiet, frame, frameColors?, fx, stickers, label, head, sub?, tanim, note}` from research: quiet days only fade, no confetti, never "Happy Good Friday/Undas/Rizal Day"; civic days use ribbons and doves since RA 8491 and the NHCP keep the flag, its sun and stars and the anthem out of ads; Islamic days are "about" until proclaimed; `R.occasionWhen`, `R.occasionText` ({year}, {next}, {ORDINAL}, {ANIMAL}, {ELEMENT}, {hijri}, {DD}), `R.occasionsSorted`), `js/studio-export.js` (`Studio.Export.video` frame-accurate H.264/AAC MP4 via Mediabunny + OfflineAudioContext mix; `toMp4` for recordings), `js/studio-editor.js` (`Studio.E`: state/undo, media cache, players, playback, timeline, canvas handles, autosave, keys; layers that cover the picture go on their own tracks, top first Text, Stickers, Effects, Frames (`E.layerTrack(kind, start, len)`), via `E.addSticker(spec, opts)`, `E.addFrame(key, opts)`, `E.addFxLayer`; `E.occasionItems(o, opts)` makes an occasion's frame + falling layer (whole video), greeting (title with `tanim`) and first sticker (height capped) and `E.applyOccasion(key, parts)` puts them on in one undoable change; a cut carries a sticker's/frame's own motion on via `t0`), `js/studio-editor-ui.js` (layout, panels Media/Text/Stickers/Effects/Occasions/Audio/AI/Voice/Size — Stickers has Stickers (by category, moving on hover), Emoji (grouped + any emoji) and Frames (over the clip's own picture; a click swaps a selected frame); Occasions lists them by date (`Coming up`) or group with a moving preview each, and opens one with its note, editable greeting and label, Add it all, or its frame / falling things / greeting / stickers one by one; Effects has Filters (thumbnails of the clip), Effects (an effect on the selected clip/photo/effect layer, or with nothing selected a new effect layer at the playhead), Falling (the particle effects by situation), Animation (in / while on screen / out / camera motion chips), Letters (the text animations as moving tiles: on the selected text, or a new title) and Transitions (on the selected main clip's cut, else the cut nearest the playhead; hover plays a preview); inspector sections Sticker (words, baybayin preview, colours, own motion, outline, shadow, mirror), Frame (which, colours, speed, strength, fades), Letters & words, Transition in, Animation, Filter, Effects, Effect layer; export dialog), `js/studio-recorder.js`, `css/studio.css` (editor `#se` and recorder `#sr` are dark; hub pages `#studio` use Bootstrap variables). Vendored `vendor/mediabunny.min.js` 1.66.5 (MPL-2.0) and `vendor/mediabunny-aac-encoder.min.js` (its `from"mediabunny"` rewritten to `./mediabunny.min.js`; `.js`, not `.mjs`, so every web server sends a JavaScript MIME type). Export/recording need Chrome or Edge (WebCodecs).

**Timeline JSON** (`studio_projects.timeline`): `{version, width, height, fps, background, themeId, masterVolume, tracks: [{id, type: main|overlay|audio, name, muted, hidden, locked, items: [...]}]}`; `tracks[0]` draws on top, `main` is the magnetic sequence (starts packed). Item: `{id, type: video|image|text|audio|sfx|fx|sticker|frame, mediaId?, sfx?, start, in, out, speed, volume, muted, fadeIn, fadeOut, fit, zoom, panX, panY, box, opacity, radius, shadow, border, filters (+ warmth, fade), look, lookAmount, fx, flipX, flipY, rot (main clips, degrees, 2026-12-14; others turn in box.rot), motion, loop, trans (main clips), enter: {type, dur}, exit: {type, dur}, sound, soundVolume, text: {variant, themeId, label, body, answer, revealAt, size, align, color, lineHeight}, tanim (texts), sticker: {key, text, colors, speed, caption, t0}, outline (stickers), frame: {key, colors, speed, t0}}`. New texts/overlays go on a free "Text…"/"Overlay…" track (a new one on top when all overlap).

**Editor: turning, rulers/grid, line height, ready-made trivia** (2026-12-14, the user: "there's no way to rotate an image, element or video"; "add a ruler and grid feature to align things better"; "add line height options in text and add more theme company related text trivia templates"). *Turning*: every video, photo, text and sticker turns (`E.canTurn`, `E.rotOf`, `E.setRot`, `E.turn`, `E.normDeg` −180..180). Overlays/texts/stickers keep it in `box.rot` (as before); **main-track clips** now keep it in `item.rot` (deleted at 0): `R.drawMain` turns the picture about the frame's middle (Fill covers the turned frame's upright box `FW×FH`, so no corners show; Whole/Blur fit the turned picture inside; rot 0 runs the old code path unchanged, so old projects, transitions in `studio-fx.js` and every page that loads `studio-render.js` draw exactly as before). On the canvas a selected item has a big round knob above it (`.se-sel.sv-sel .rot`; a main clip gets a dashed frame with only the knob, since it always fills the frame); turning is relative, whole degrees with a ≤3° pull to quarter turns (Alt: none), Shift = 15° steps. Inspector section "Turn & flip" (open by default): −90/+90, an angle box, Straight, a Turn slider, Mirror (flipX/flipY; texts only turn); a frame item mirrors too (`D.drawFrame` sets a flipped transform). *Guides* (screen only, never in the export: they draw on their own `#seGuides` canvas over `#seCanvas`, and the rulers are `#seRulX`/`#seRulY` beside it): `E.guides = {rulers (default on), grid: 0|8|12|24 squares across (`E.GRID_SIZES`, cell = width/N), centre, thirds, snap}` saved in localStorage `studio.editorGuides`, changed with `E.setGuide(key, value)` (+ `E.applyGuides`), from the transport bar's ruler button and grid drop-up (`#seRulerBtn`, `#seGridBtn` / `#seGridMenu`, `E.renderGuideMenu`), or Shift+R / Shift+G (grid size in turn). Rulers count output pixels (1080×1920…), light the frame, band the selection and mark the pointer. Moving snaps the item's upright box (left/middle/right, top/middle/bottom) onto the frame's edges and middle, the grid, the thirds and other visible items' edges and middles within 7 screen px (pink lines; Alt places freely); resizing snaps an edge onto a line (texts: sides only); a readout shows x·y, width or the angle. *Line height*: `text.lineHeight` is an absolute multiple of the font size for every text kind (plain, title, lower third, bubble, caption, trivia in each card style), unset = today's spacing (`R.LINE_HEIGHTS`: classic 1.26, glass 1.2, pop 1.16, pro 1.18, arcade 1.14, title 1.08, lower 1.2, bubble 1.28, caption 1.45, plain 1.2; `R.lineHeightOf(item, theme)`), each layout multiplies its own leading by `lineK`; inspector slider 0.8–2.5 with a reset. The Post designer's `R.drawText` cards are unchanged (no lineHeight there). *Ready-made trivia*: a Trivia tab (`panelTrivia` in `studio-editor-ui.js`, also linked from the Text tab) lists cards per company and topic with a search, a preview in the card's own look (drawn at the project's size and cut out) and the source; one click = `E.addText('trivia', body, {themeId, answer, revealAt, len, label})` at the playhead, one undo step, the answer revealed after a reading-time pause. Cards live in `database/data/studio-trivia/{aneeio,johntugare,dragonscalegames,fridaytechtambayan}.json` (`{note, brandKey, themeKey, topics: [{key, label, themeKey?}], items: [{key, topic, body, answer?, source}]}`, ≥30 each, `*word*` highlights, true and checkable, a source per card; Taglish for anee.io, Dragon Scale Games and Friday Tech Tambayan, English for John Tugare; Salpakan topics take the `salpakan` theme), read by `App\Services\Studio\StudioTrivia` (`sets()` drops broken cards, `forEditor($brands)`) into the editor config as `C.trivia`; editor brands now carry `key` (brandKey). Tests: `StudioEditorTriviaTest`.

**Back end**: Models `App\Models\Studio*` (BaseModel, `delete_status`, `scopeActive`/`scopeForUser`; `StudioSetting::get/put/masked`, `StudioMedia::toLibrary()/publicUrl()`, `StudioTheme::toEditor()`, `StudioPost::refreshStatus()`). Services `app/Services/Studio/`: `StudioStorage` (public disk; Range-aware serving on local and S3; `readRange` for platform uploads), `StudioUploads` (chunks → S3 multipart or local append), `StudioAi`, `StudioText` (trivia ideas, captions; Claude/GPT/Gemini), `StudioMusic` (Openverse, `license_type=commercial,modification`, host allowlist), `StudioPublisher`, `StudioBadges`, `Platforms/` (`StudioPlatform` base, `StudioPlatforms` registry + `saveAccount`, `MetaPlatform`, `YoutubePlatform`, `TiktokPlatform` (+ `creatorInfo`), `LinkedinPlatform`, `XPlatform`, `PublishResult`). AI keys fall back to the AI Technician's `ai_api_settings`.

**Pages** (`App\Http\Controllers\Studio\*`, all `auth`, single-segment URLs): `/studio-create` (hub: record/upload/AI, projects, library, coming up; `/studio` and `/studio/` only 302 to it — the first deploy left browsers remembering a 301 from `/studio` to `/studio/`, so `/studio` must never be the page) + `-library-data`, POST `-project-create` (also appends a recording to `projectId`), `-project-action`; `/studio-record`; `/studio-editor?id=` + POST `-editor-save`; uploads POST `/studio-upload-start|-chunk|-finish|-abort`; `/studio-media-file?id=&thumb=&download=`, POST `-media-action`, `/studio-asset?p=studio/...` (pictures only); `/studio-ai-start|-run|-status|-text`; `/studio-music-search|-import`; `/studio-scheduler` (FullCalendar + list + composer) + `-data`, `-post`, POST `-save`, `-action`, `-tiktok`; `/studio-settings` (companies & accounts, platform apps with setup steps, AI keys, theme editor) + POST `-save` (section apps|ai), `-brand`, `-theme`, `-account`; `/studio-oauth-start`, `/studio-oauth-callback` (ONE redirect URI for all platforms), POST `/studio-oauth-pick`. No login: `/studio-public/{id}/{name}` (signed, 6 h, for Meta's pulls). Sidebar block **Studio** after LinkedIn (badges: failed/partial posts in 14 days, accounts to reconnect).

**Post designer** (added 2026-11-29, the same day): branded still images. A design is a `studio_projects` row with `kind = design` (migration `2026_11_29_200000_add_kind_to_studio_projects`; videos are `kind = video`), size in `presetKey` from `config('studio.design_sizes')` (IG square/portrait, story, 1.91:1 link image, LinkedIn, X, YouTube thumbnail, Pinterest), its document in `timeline`: `{width, height, sizeKey, brandId, themeId, template, bg: {fill, fill2, angle, mediaId, tint, tintAlpha, blur, zoom, panX, panY}, layers: [{id, type: text|shape|image|logo|card, x, y, w, h (fractions, x/y top-left), rot, opacity, hidden, locked, role, ...}]}`. Colours are brand TOKENS (`primary`, `accent`, `stroke`, `card`, `cardText`, `label`, `labelText`, `text`, `white`, `black`, with `@alpha`, e.g. `stroke@0.7`) or hex, fonts `heading`/`body` = the theme's, texts may hold `{brand}`, `{website}`, `{hashtags}`: switching the company re-colours, re-fonts and re-logos a design. `logo` layers draw the brand's logo (`white` = silhouette) or, without one, the name as a wordmark; `card` layers reuse the editor's theme cards via `Studio.R.drawText`. Brand KITS (2026-12-01, `D.kitOf`): each theme's `style.card` (the company website's look: glass anee.io, pop dragonscalegames.digital, pro John Tugare, arcade Salpakan, classic) gives a whole-post look: kit tokens `k.ink`, `k.muted`, `k.onDark`, `k.hl`, `k.page`, `k.panel`, `k.panelInk`, `k.panelMuted`, `k.btn`, `k.btnInk`, ... (in `D.color`, swatches `D.KIT_TOKENS` first); `bg.kit` draws the brand page (glows / dots and blobs / the yellow progress line / sunburst rays); text `hl: 'k.hl'` highlights the kit's way (anee's yellow swoosh, a gradient per highlighted run, gold letters outlined in navy); text `kind` label|button|badge (with `tone` ok|no) draws the kit's chips; shape `panel` (with `tone: 'hl'`) the kit's card (glass, a card on a ledge, a clean card, a sticker); type `deco` (`deco` auto|glow|sparkles|trail|dots|rings) its decorations; photos `frame: 'kit'`; the logo `white: 'auto'|'light'|true|false` and `lockup` (the theme's long logo when it has one: `style.longLogo` white for dark pages and photos, `style.longLogoOnLight` colour for light pages, served as `longLogoUrl` / `longLogoOnLightUrl`, drawn as is, ahead of an uploaded company logo; anee.io's ship in studio-app/brands/, set by 2026_12_01_200000_anee_theme_long_logo, kept when the theme is saved in settings; otherwise an uploaded logo, else the theme's mark plus the name, DSG's name in its gold/pink/teal wordmark), sized by height (`size`, px on 1080). The game kit outlines `k.ink` words in navy. Layout flows: `after: id` + `gap` (below that layer), shape `wrap: [ids]` + `pad`/`padTop`/`padBottom` (a panel around them), `with: id` (rides along), `vcenter: [top, bottom]` on a group's first layer (the group is centred in that range, or starts at its top when too tall); `D.render` resolves all boxes first (`resolve`), then draws; `D.pin(doc, L, box, bounds)` turns a hand-moved layer (and the centred group it was in) into fixed positions. Templates (`Studio.D.TEMPLATES`, 166 since 2026-12-01, each `{ label, hint, group, make(W, H, s, look), ai?, when?, span?, approx? }`): the 20 base ones live in studio-design.js; packs add more with `D.addTemplates(group, defs)` and their words with `D.addSamples({ generic, anee, dragonscale, johntugare, salpakan })` (studio-design-pack1.js: announce & sell, tips & how-to; pack2: charts & numbers, questions & fun; pack3: people & reviews, photos, dates & schedules; pack4: tall photos and "You + speech bubbles"; studio-design-ph.js: 40 PH celebrations). `D.GROUPS` orders the gallery's groups. Packs build with `D.B` (T, HEAD, SUB, LABEL, BUTTON, BADGE, S, PANEL, P, LOGO, LOGOC, DECO, DECO_TR, WEB, PAGE, geo, badgeRow, CHART, TABLE, LIST, CAL, `column(layers, x, w, range, { center, after, room })` and `stack(W, H, { top, body, end }, { align, logo, web, deco, split, vc, oneCol, centerBody })`: the common layout, words down a column and a body below or in the right-hand column on wide canvases). A layer's `fill: true` (in column/stack) becomes `fillTo`: a chart or photo takes the room left down to that line (`minH`/`maxH`; a bar chart stops at its natural height); `D.pin` freezes it. BLOCKS (studio-design-blocks.js, `D.blocks[type] = { measure, draw }`, measured parts shift with the box): `chart` (bar, column, line, area, donut, pie, progress, gauge, pictogram, funnel, venn; `data [[label, value]]`, prefix, suffix, max, hi, multi, centre, card), `table` (`rows`, header, hiCol, hiRow, aligns; ✓/✕ cells go green/red), `list` (`items` with 'Title — words', marker number|check|cross|letter|star|arrow|emoji|bullet|dot|none, style plain|cards|card|timeline|chips, cols, hiItem, descScale), `calendar` (year, month, marks, start, title). Kits carry `series`, `bar` and `track` colours for them. Decorations `D.motifs` (deco kinds confetti, fireworks, parol, banderitas, lights, ribbons (blue/red/yellow sash with white trim + doves with an olive sprig), hearts, flowers, lanterns, crescent, candles, light, bats, stars, palay; `sun` still draws for designs saved with it but is not offered, and its inspector says to pick ribbons; `colors` or the brand's with `brandColors`). Photo frames: `frame` kit|phone|browser (url)|polaroid (caption); shapes arrow, heart, ticket, blob, bubble. Pack 4 (2026-12-09, the user: "templates that has vertical images in it ... a person with bubbles to say something, or show data"; `studio-design-pack4.js`, loaded after pack3 and before `studio-design-ph` in the design, make, post-item and posts views; a test checks the order) adds tall-photo templates to the `photo` group (`vtside`, `vtbleed`, `vtcard`, `vtquote`, `vt2`, `vt3`: every photo box is taller than wide on every canvas) and a `talk` group "You + speech bubbles" (`saybig`, `sayqa`, `say3`, `sayquote`, `saynum`, `saychart`, `saystats`; sample keys `vt…` / `bb…`): your photo fills the post and bubbles sit at the top, the foot or the left; in the column layouts (`say3`, `saystats`, `personPage(g, { side: true })`) the photo box runs past the right edge (1.34 of the width, 1.5 on tall canvases) so you stand right of the middle; on wide canvases the photo takes the right side and fades into a dark left side for the words. Shape `bubble` is one path with a tail (fill, gradient, shadow and outline all work): `tail` bl|bc|br|tl|tc|tr|lt|lc|lb|rt|rc|rb|none (`D.BUBBLE_TAILS`, default bl), `tailLen` (px on 1080, default 44), `radius` (default 40), and it takes `wrap` / `pad` like panels; the inspector has a Tail picker and Tail length, Elements a "Speech bubble" button. The AI post maker can pick `vtside`, `vtbleed`, `vtcard`, `vtquote` (photo posts); `talk` is in none of its `GROUPS` (a bubble over a photo with no person looks odd), so talk templates are designer-only. Photos in their frame (2026-12-09, the user: "the option for the image to move its mask ... and crop it"): image layers and `bg` take `zoom` (1 to 4) and `panX` / `panY` (0 to 1: which part shows, 0 the left / top edge; the middle when unset; as the video editor's clips), drawn by `place()` / `cover()` in studio-design.js (`D.place`, `D.share`; device frames too). The designer's crop mode (`st.crop` = a layer id or `'bg'`; double-click a photo (the background where nothing else is), or "Move / crop the photo" under "Photo in its frame" in the inspector, with Zoom / Left ↔ right / Up ↕ down sliders and a reset) works the same standalone and embedded in the AI post maker: drag pans, the wheel zooms about the mouse, arrows nudge, Enter / Esc / Done / a double-click or a click off the photo ends it; it reads where each photo went from `D.render`'s `opts.placed` (Map: box, the whole photo's rect, its fit and the canvas transform, so a turned photo pans along its own sides) and draws the cut-off part faintly with a dashed outline (not in thumbnails or exports). A new photo (designer or maker) starts uncropped; the reel's push-in multiplies the picked zoom (`zoom0`, `bgZoom0` in studio-reel.js). PH celebrations know their next date (from `Studio.Cal`, studio-calendar.js, loaded before studio-design.js and shared with the video editor's Occasions: fixed, nth weekday, Easter offsets, the lunar new year from an almanac table with Intl fallback, Eid from Intl islamic-umalqura marked approx), sort by it in the gallery (`D.whenOf(key)`), never carry words to or from other templates, pass their `ai` description to the AI (template up to 200 chars), use a quiet layout for remembrance days, and on civic days (EDSA, Kagitingan, Labor, Independence, Heroes, Bonifacio, Rizal) a band of ribbons and doves, never the flag or its sun and stars (RA 8491 / NHCP, since 2026-12-01, like the editor's civic occasions; a test guards it). Template words start in the company's own voice (`samplesFor` merges GENERIC with the theme's set and adds `themeKey`), text sizes grow 20% on wide and 8% on tall canvases (blocks 30% / 16%), and texts are tagged with roles (point1..3, a list's role `points` takes the AI's points); re-picking a template keeps texts/photos by role; AI words (`StudioText::post`, `/studio-ai-text` kind=post) fill the roles (`Studio.D.applyWords`). Files: `public/studio-app/js/studio-design.js` (Studio.D: tokens, render, templates) and `studio-design-ui.js` (start step company → size → template; company icons there, in the Brand tab and on the top bar's company picker are `brandIcon(b)`: the company's own theme's mark (`logoUrl`) on a pale tint of its main colour, else its uploaded logo, else initials; workspace, handles with snapping, inspector, layers, autosave, export JPG/PNG to the library → scheduler). Routes: `/studio-design` (no id = start step; a video id redirects to the editor and a design id in the editor redirects here), POST `/studio-design-create`, `/studio-design-save` (`StudioDesignController`). The scheduler refuses Instagram feed photos outside 4:5 to 1.91:1. Since 2026-12-14 (the user: "add a ruler and grid feature to align things better. Also add line height options in text"; "clicking back should go back to /studio-posts-item"): **Back** honours `?back=` (`StudioDesignController::safeBack()`: only a path on this site, starting with one "/", no scheme / host / "//" / backslash / control characters or their %-codes, at most 600 chars; anything else is dropped and Back goes to the Studio; `backLabel()` names it, e.g. "Back to the post"); the start step carries it into the new design; Back saves first (`saveNow()`, the small picture too) and asks only if saving failed. `?size=<design_sizes key>` (the Scheduler's "Finish for each platform", e.g. `/studio-design?id=N&size=story&back=/studio-scheduler` in a new tab; config `openSize`, only a known key and only with a project, never embedded) switches the design to that size on load through `setSize()` (as the Size list: laid out again, undoable, saved) and shows a note at the bottom of the stage ("Opened at (size label) for the Scheduler. Export it, then go back to the Scheduler tab: it picks up the new picture.") with an "Export JPG" button. The post page's "Edit / Open design" (`openDesign` in studio-post-item.js) saves the post, then opens the designer in the same tab with `back=/studio-posts-item?id=N#file-<fileId>`. A **View** menu on the top bar (ruler icon; `view` in localStorage `studio-design-view-v1`; Shift R / Shift G): rulers in design pixels on canvases beside the stage (the selection's span marked, the mouse line), a grid (20 / 40 / 60 / 90 / 120 px), centre lines and thirds on `#sdOverlay` over the canvas, and snapping: `snapLines(L)` = the canvas edges and centre, thirds when shown, every other layer's edges and centre, and the grid (a real line wins within 0.75 of the tolerance); moves snap left / centre / right (turned layers: centre), edge pulls snap the pulled edge, Alt places freely. Nothing of it is drawn by `D.render`, so exports, thumbnails, the maker's previews and reels never show it. **Line height** (`L.lh`, a multiple of the font size; unset = the old spacing, so older designs do not move): plain text (1.2), lists (titles 1.22, their small lines `lh + 0.08`), tables ("Row height": rows scale by `lh / 1.2`) and theme cards (`text.lineHeight` in studio-render.js, "Normal" = `R.lineHeightOf()` for the card's style) get a slider with Tight / Normal / Loose; chips stay one line. The AI tab keeps its prompt (`st.ai.topic`) and shows what the AI wrote in its own editable boxes (only the words this design has a box for; the rest named); "Use this" puts them on (`D.applyWords`, one undo), "Write again" re-runs.

**Trivia cards and their motion** (2026-11-30): a theme's `style.card` is `classic` (light card, label pill, accent stripe), `arcade` (Salpakan Tactics!'s game look, `layoutTriviaArcade`: white sticker card with a thick `stroke` outline, a navy block under it and a cream sticker edge, the shield emblem `studio-app/brands/sal-emblem.png` (redrawn as a vector from the game logo, whose shield tip hides behind its letters) stamping in, a `label`-pink ribbon with folded notched tails unfurling, outlined sparkles, `*highlights*` as `accent`-gold letters outlined in navy (`drawLines` `hlStroke`), the answer on a skewed yellow clash banner with a teal check badge, a chunky outlined progress track; parts pop with back easing; the Salpakan theme, migration `2026_12_01_100000_salpakan_game_theme`), `pro` (John Tugare's site's clean card, `layoutTriviaPro`: white card with a thin line and soft shadow, the site's yellow progress line along the top (`primary`), the paper plane `studio-app/brands/jt-plane.png` flying in on ease-out-expo with a dashed trail then floating, a gold-dash eyebrow (`primary` darkened), Raleway 800 text with `*highlights*` in one yellow-to-orange gradient per highlighted run (`drawLines` takes `hlColor(fromX, toX)`), lines sliding up from behind their own mask (`fx.clip`), the answer beside a pale yellow tile with a gold check; the John Tugare theme, migration `2026_11_30_600000_johntugare_clean_theme`), `pop` (dragonscalegames.digital's playful card, `layoutTriviaPop`: white card with a thin lavender line on a 10u lavender ledge (both mixed from `primary`), the logo (the dragon game piece `studio-app/brands/dsg-mark.png`, 116u) or a pink-to-violet emoji tile with its own ledge, a soft pink pill label with a drawn sparkle, text in the display font at weight 400, `*highlights*` in the site's pink-violet-orange gradient that shimmers over 7 s, a teal tick on a ledge, twinkling sparkles top right; parts pop/rise like the site's reveals; the Dragon Scale Games theme, migration `2026_11_30_500000_dragonscale_playful_theme`, Lilita One + Fredoka) or `glass` (anee.io's own hero card: dark glass tinted with the `stroke` colour, accent glow + top light line, emoji tile, uppercase eyebrow in `accent`, text in the heading font, a bar along the bottom that fills over the card's life; `text.bar: false` hides it, the Post designer sets it). The anee theme is glass with Instrument Sans / Nunito Sans, accent #f5c518, primary #4a7c2a, stroke #1a2812 (migration `2026_11_30_200000_anee_glass_theme` moves an install still on the first seed; changed colours/fonts stay). Enter/exit effect `rise` ("Rise" / "Sink"): the card lifts and settles (quint ease); on a trivia card its parts then follow one by one (`stagger()`: tile/label, then each line, timed as fractions of `enter.dur`), and the answer grows the card and pops a tick. The exit `rise` on a trivia card plays in reverse order: label/tile/logo leave first, then each line top to bottom, then the answer (`leaving()`, `partFx()`), and the card sinks in the last 62% (`R.anim` remaps p for `R.isTrivia`). New trivia cards default to rise 0.9 s / rise 0.7 s / sound `bubble` (a synthesised bubble pop: rising 420 Hz to 1.5 kHz tone, 0.16 s) with `soundOut: true` (the same sound again as the exit starts, `R.soundOutAt()`; preview `fireSfx` and export `mixAudio` both place it; any visual item can tick "Play it again when it goes"); `normalise()` (timeline `version` 5) moves cards still on an old default (v1: pop 0.5 / fade 0.35 / pop; v2: rise exit 0.35; before v4: sound `swell`; before v5: no sound out) and leaves picked motions alone. Playback never steps back (a frame's timestamp can predate the Play press, which played a sound at the start twice). One-weight display fonts (Lilita One, Russo One, Black Ops One, Bebas Neue, Anton, Bangers, Permanent Marker) are always drawn at 400 (`font()`), never a faked bold. Card spacing is measured from the letters' ink (`ink()`: cap height and descender via `measureText`, cached once the font has loaded; text drawn on the alphabetic baseline): glass has P = 52u on every side, classic 46u; under the last line the room counts 35% of the descender (measured on a rendered card: leaves 56u below the top, about 60u under a line without g/p/y, 48u with), then the 7u bar. Theme logos: glass draws the theme logo first in the header, right before the label, in the emoji tile's place (64u tall, at most 40% of the width; the logo is passed to the layout since it sets the header height), classic at the top right; the editor export waits for them (`E.logosReady`). A logo path under `studio-app/` is a file shipped in `public/` (`StudioStorage::assetUrl`): anee's is `studio-app/brands/anee-mark.png`, its bare two-leaf mark (migrations `2026_11_30_300000_anee_theme_logo` when the theme has none, `2026_11_30_400000_anee_theme_mark` replacing the earlier white wordmark). The Post designer uses a theme logo only for logo layers drawn white (brand logo first) and shows it on its trivia cards. `*word*,` keeps its punctuation glued (`R.words` marks `glue`). The play button's icon changes in place (rewriting it each frame swallowed clicks on Pause).

**Loading media into the editor**: `Studio.fetchBlob` downloads in `Studio.fetchPiece` (8 MiB) Range pieces with retries — on the bucket every byte passes through PHP and one long answer for a whole video got cut ("network error"). `StudioStorage::serve` on S3 caps an open-ended range to `StudioStorage::PIECE` (8 MiB; players ask for the next piece), sends `X-Accel-Buffering: no`, and lifts the time limit.

**Company logos and connecting** (2026-12-02): a company's tile (`studio/_brand-logo.blade.php`, Settings and the hub) shows `StudioBrand::iconUrl()` = the uploaded logo, else its theme's mark (`StudioTheme::logoUrl()`: anee's leaves, the games' dragon, John Tugare's plane), else `initials()` (whitespace words only: anee.io is "A") on `tileColors()` (dark ink on light colours); an image that fails to load falls back to the initials. The theme mark is NOT written into `studio_brands.logoPath`, because the Post designer's logo layers draw `logoPath` and would change existing designs. The company form previews the logo, can remove it (`removeLogo`; the old upload is deleted), and turns SVG/GIF/big pictures into a PNG of up to 1024 px in the browser (`logoForUpload`); the server still takes only PNG/JPG/WebP up to 2 MB. X's icon is `bx-x-logo` (a CSS mask in studio.css; Boxicons has no X mark). The platform code and the Settings setup steps were checked against each platform's docs on 2026-12-02 (`StudioConnectChecksTest`): YouTube and TikTok refuse a sign-in where a permission was unticked; YouTube uses `prompt=consent select_account` and records `refresh_token_expires_in`; LinkedIn defaults to API version 202611 (no December versions; the settings box takes 01-11), turns WebP photos into PNG (LinkedIn takes JPG/PNG/GIF), uploads video parts without the token, and when a share-only token gets 403 reading `/rest/videos/{urn}` it tries the post after 60 s and again while LinkedIn says it is still processing; TikTok cuts titles in UTF-16 units and sends the real video type; X photos go up in one `POST /2/media/upload`; Facebook Reels accept `completed`; TikTok and X renewals run under `StudioPlatform::renewAlone()` (a cache lock, then a re-read) because their refresh tokens rotate. Still unconfirmed until a real run: Meta rupload in 20 MB pieces, Instagram via business-portfolio Pages possibly needing `ads_read`, X finalize with an empty JSON body. Since 2026-12-08 Connect first calls `StudioPlatform::checkApp()` (a no-op except Meta): `MetaPlatform` tries the App ID + secret with a `client_credentials` token request, because Facebook's sign-in page answers a wrong App ID only with "This content isn't available". Code 101 or a "client secret" message keeps the admin on Settings `#apps` with what to copy. Facebook being down or busy lets the sign-in go ahead. An optional Login for Business configuration ID (`app.meta.configId`, the Settings box) makes `authorizeUrl()` send `config_id` + `override_default_response_type=true` instead of `scope` (use-case apps sign in through Login for Business).

**Scheduler picker** (2026-12-02): only a file (`studio_media`, ready) can be posted, so the composer also lists the admin's projects with no usable export (`lastExportId` null or not a ready media) as "Not exported yet" cards. Each links to the designer/editor with `&export=jpg|video&schedule=1`; `autoExport()` in `studio-design-ui.js` exports at once (the editor opens its export dialog), strips the params with `history.replaceState`, and after the upload goes to `/studio-scheduler?media=&brand=` with the file picked. The hub's project menu offers the same "Export & schedule". Test: `StudioSchedulerPickTest`.

**Scheduler composer in steps** (2026-12-14, the user: "i can't create a post with just text, or multiple images"; "do not lock per company ... first step is to select which platforms ... then where it will be shared ... finalize the images first for each platform"; AI best time; "the generated should not be in the same field as the prompt"). The page script moved to `public/studio-app/js/studio-scheduler.js` + `css/studio-scheduler.css` (loaded with `studio._scripts` `files => ['studio-scheduler']`); `scheduler.blade.php` only hands `window.STUDIO_SCHED` (brands with accounts incl. `ends`/`endsText`, media, `preMedia`/`preMediaIds` (`?media=1,2,3`), `preBrand`, `prePost`, `preLibrary`, `shares`, `shapes` = `StudioSchedulerController::SHAPES` (design-size keys each platform's photos can be finished in), `sizes`, `designs` (project ids of designer exports), `fileFor`). Six steps: **1 Where to post** — every account of every company, ticked across companies (keys `a<id>`; `r<id>` = the same account with a Post library reel; `li` = the LinkedIn profile, shown once with "Goes with <company>": it posts under that company's copy of the account, default the first company with other accounts ticked); accounts that cannot take the picked files are greyed with the reason. **2 Where it gets shared** — per Facebook Page target: own profile yes/no → `options.shareProfile`, groups `options.shareGroups` = `'auto'|'none'|[groupIds]` (only the company's own joined groups are kept; an empty pick is an error). `StudioProfileShares::choice()` / `StudioGroupShares::groupChoice()/groupAllows()` honour them (named groups go first; daily max, gap days, hours still hold); no choice = the settings, as before. **3 Files** — none (words only), one video, or up to 20 photos in drag order; library grid + Upload. **4 Finish for each platform** — per target "As they are" / "Finish for X" (shape from `SHAPES`, per photo fill/fit, drag to move, zoom; drawn on a canvas from a blob URL, uploaded as JPEG `source=upload` at the design size when saving, cached per crop) / "Finished earlier"; photos made in the Post designer offer "Open in Post designer at this size" (`/studio-design?id=&size=&back=/studio-scheduler`, new tab; the next export of that project is picked up on focus). Videos only previewed in the platform's shape. **5 Words** — main caption, per-target own caption and options (Reel/regular, shareToFeed, YouTube, TikTok, Pinterest, Reddit as before), and "Write with AI" with separate prompt and result boxes ("Use this" → main or one account's caption; "Write again" keeps the prompt). **6 When** — Schedule / **Best time (AI picks)** (`POST /studio-scheduler-best-time` {accountIds} → `StudioBestTime::pickMany()` → `{picks: {accountId: {at, text, reason, warn}}}`) / Post now / Draft. **Saving** (`studio-scheduler-save` with `group: true`): one `studio_posts` row per company, all with one `groupKey` (uuid); post `mediaIds` (none = words only; `mediaId` = the first, or the first target's own when every target has its own); targets carry their own `mediaIds`, `scheduledAt`, `autoTime`, `timeReason` (when=auto: the composer's pick if ≥ 2 min ahead, else `StudioBestTime::pick()`); answer `{id, ids, posts: {brandId: postId}, groupKey}`. Editing any post of a group (`studio-scheduler-show?id=&group=1`) opens all of them; companies untick­ed are deleted; a company whose post started going out is locked. `studio-scheduler-action` cancel/delete/publishNow take `scope=group`; the post window asks "this post / all N made together". Calendar events carry `auto`, `group`, `files`; the list shows "+N" photos, a words-only icon, "With X, Y" and an "AI time" badge. The older one-company shape (`brandId` + `mediaId`, no `group`) still saves (tests and older callers). `check()` messages are plain per account ("Instagram (anee.io: …) needs a photo or video: it does not take a post with words only.", "… takes up to 5 photos in one post; this one has 6."). **Post library**: `studio_library_posts.format` ('picture'|'words') and `studio_library_files.mediaIds` (more photos after a file's drawn picture) — migration `2026_12_14_110000_studio_library_words_and_photos`; the post page's Schedule draws and uploads each picture, puts a hand-off in `sessionStorage['studio.sched.library']` ({id, brandId, title, slots: [{fileId, platform, variant: picture|reel, media, caption, options}]}) and opens `/studio-scheduler?library=<id>`; the composer ticks the company's accounts with their own files and captions and, after saving, calls `studio-posts-action` `scheduled` ({media, postFor} from `posts`); a words-only post leaves out the accounts that need a photo (toast "Left out Instagram, Pinterest: …"), and the post page asks for each words-taking file's caption first. Each file card on `/studio-posts-item` has `id="file-<fileId>"`; the Post designer's Back returns to `?id=N#file-<fileId>`, which scrolls to that card and flashes it (`.pi-flash`). `StudioMediaUses` counts every post file and target file, and library extras. Tests: `StudioComposerTest`, `StudioSchedulerPickTest`.

**Scheduler calendar: done days and colours** (2026-12-15, the user: "grey out already posted or done days with all of the days done in it so that you know what is still in process. also change colors based on the platform and the company"). `GET /studio-scheduler-data` (`StudioSchedulerController::data`, `?start&end&brand`, at most 120 days) now returns `{events, days}` from `App\Services\Studio\StudioCalendar::items($uid, $start, $end, ?$brandId)` / `::days($events)`: one event PER ACCOUNT (`t{targetId}` at the target's own `scheduledAt`, else the post's; a post with no targets = `p{postId}` with place `none`), one per post and day for its Facebook-group shares (`g{postId}-{Y-m-d}`, at `sharedAt` ?: `dueAt` ?: `created_at`, the worst group's state, a label like "3 groups: 1 in the group, 2 waiting for the group admins"), and one per profile share (`s{id}`). `extendedProps`: `postId, brandId, company, group, files, text, kind, place` (the `StudioFlowsReportController::PLACES` keys + `none`), `status, state, label, account, auto, count, detail, rank`. Each item is one of four states (`StudioCalendar::TARGET` / `GROUP` / `PROFILE` maps): **done** (target published or canceled, or the post canceled; group published / declined / skipped; profile shared / skipped), **todo** (scheduled / publishing / processing, Sharer extension waiting or posting; group writing / ready / sharing / pending; profile writing / ready / sharing), **needs** (a target of a draft post; group or profile review / unsure) and **failed**. `days()` = `{Y-m-d: {total, done, todo, needs, failed, state}}`, state `done` (every item finished), `attention` (anything failed or needing you) or `open`; only the admin's own active posts count, and the company filter decides what counts. The page (`public/studio-app/js/studio-scheduler.js`, `css/studio-scheduler.css`) paints `data-sch="done|attention|open|quiet"` on month cells, week headers and list day rows after every render and refetch (`paintDays`; `quiet` = a past day with nothing): a done day is greyed (`--sch-done-day`) with a grey "All done" check badge and grey items with a green check (the platform icon keeps its colour); open days stay full strength with "N to go"; attention days get a red top bar and "N failed" / "N need you"; failed / needs-you items are tinted red / amber with an icon AND a word ("Failed", "Needs you") on a line of their own; today = a filled day number, a header underline, list " · Today". Colours come from **`App\Services\Studio\StudioColors`** (the one shared map: `forPage($brands)` → `places` (platform hues = `config('studio.platforms.*.color')`, plus `group` #0f766e, `profile` #3b5998, `none` #6c757d), `companies` (theme `colors.primary`, else a fixed-order `FALLBACK`), each with `fill` / `ink` (≥ 4.5:1, worked out by `readable()`) / `line` (a stripe that shows on white) / `lineDark`; Flows' Reports keeps its own colours). Items are filled with the platform's colour and striped with the company's, or the other way round with the legend's "Colour by" switch (`localStorage['studio.sched.colorBy']`); the legend above the calendar shows the day badges, the platform swatches (only the ones in use) and the company swatches with initials. The calendar refetches every 60 s while the tab shows and no modal is open, and on coming back after 30 s. Tests: `StudioSchedulerCalendarTest` (and `StudioComposerTest`, `StudioModuleTest` read `data.events`).

**Publishing words only and several photos** (2026-12-14, the same request): every driver publishes what `$target->mediaIdList()` gives ([] = words only, one file = as before, several = that platform's album/carousel). `StudioPublisher::validate($t)` loads the files (`StudioPlatform::files()`) and refuses, in plain words, before any call: words only where `config('studio.platforms.X.text')` is false ("needs a photo or a video" / "needs a video" for platforms with no photos), an empty post, a video among several files, more photos than `images`, and over-long captions; then `publish($t, $files[0] ?? null)` (drivers re-read the list for albums; `StudioPlatform::photosOnly()`). Per platform (each driver cites the doc URL it follows): **Facebook Page** words only = `/{page}/feed` with `message`; several photos = each `/{page}/photos` with `published=false`, then `/{page}/feed` with `attached_media[n]={"media_fbid"}`. **Instagram** (Meta and Instagram Login, trait `InstagramCarousel`): one photo container per picture with `is_carousel_item=true`, each waited to FINISHED, then a `CAROUSEL` container, then `media_publish`; up to 20 (config `instagram.images` raised 10 → 20); words only refused. **LinkedIn**: words only = `/rest/posts` with no `content`; several photos = each uploaded (`images?action=initializeUpload`) then `content.multiImage.images[]`. **Pinterest**: 2–5 photos = `media_source.source_type=multiple_image_urls` (carousel pin); words only refused. **X**: words only and up to 4 photos (`media_ids`). **TikTok / YouTube**: video only. **Facebook profile and Reddit** through the extension: tasks carry a `media` list (`[{mediaUrl, mediaKind, mime, fileName, sizeBytes}]`) and `textOnly`; Reddit kinds `text`/`image`/`gallery` (gallery on `https://www.reddit.com/r/{sub}/submit/?type=IMAGE`; old.reddit has no galleries; `reddit.js` searches open shadow roots, presses "Images & Video" unless it is `aria-selected`, and uses only a file input with `multiple` whose surroundings show, never the body editor's one-picture button). `StudioExtensionPosts::NEW_KINDS_AGENT = '1.6.0'`: only the new kinds (FB words only, FB several photos, Reddit gallery) wait for a 1.6.0 agent (the task stays waiting with a note "needs extension 1.6.0"); everything else still goes to 1.5.x. A gallery that fails before Post (`GALLERY_FALLBACK`: no_form, no_file_input, upload_not_shown, gallery_off) is sent again as an image post with the first picture, and the report says so. `MAX_PHOTOS` fbprofile 10, reddit 20. Reels, metrics, tracked links, Flows and the profile/group shares of a Page post work as before. Tests: `StudioWordsAndPhotosTest`, `StudioExtensionWordsAndPhotosTest`.

**Best time (AI picks)** (2026-12-14, the user: "the system or ai will select when to post it ... then based on the results of the posts, the time and date auto adjusts"): `App\Services\Studio\StudioBestTime` — `pick(StudioAccount, ?after, ?before)` → `['at' => Carbon Asia/Manila, 'reason' => plain words ≤ 255]`, `pickMany($accounts, …)` → `[accountId => …]`, `summary($account)` for the card, `repick()` / static `repickDue()`. It learns from results: published targets ≥ `SETTLE_HOURS` (24) old within `LOOKBACK_DAYS` (120) with metrics; value = engagements (likes + comments + shares + saves), or views/reach for an account that never gets reactions; lift = log2(v+1) − the account's mean log2(v+1), clamped ±2. Hour-of-week buckets are smoothed with a kernel (same hour 1, ±1 h 0.5, ±2 h 0.2; same day 1, same weekday/weekend group 0.5, else 0.15) and shrunk (K = 5) in three levels: the starting guesses (`START_HOURS` per platform, Philippine habits; 0–5 AM penalised) → the admin's other accounts on that platform (≥ `MIN_RESULTS` 5) → the account's own results (≥ 5). It picks the best whole hour in the window with a day cost of 0.1 per day ahead (a later day only when clearly better; earliest wins a tie), keeps `SPACING_HOURS` (3) from the account's other scheduled posts (relaxed when nothing else fits), and with own data explores now and then (`StudioBestTime::$explore` = 0.15: an untested hour scoring within 0.3 of the best, not before 6 AM) and says so ("Trying a new time: …"). Reasons are plain: "Your Facebook Page posts around 9 PM on weekdays get about 1.8× your usual reactions (8 posts).", "A usual good time for Instagram in the Philippines (no results of your own yet).", "+ Kept 3 hours away from your other post on this account." **Daily re-pick**: `studio:run` calls `StudioBestTime::repickDue()` (once a day per `Cache::add('studio-besttime-repick-<date>')`): `autoTime` targets still `scheduled`, more than `KEEP_HOURS` (2) away and not started are re-scored within ±1 day (never into the past, no exploring) and moved only when the score gains ≥ `MOVE_GAIN` (0.15) and the new time is ≥ 1 h away; `timeReason` starts "Moved to a better time."; the post's `scheduledAt` becomes its earliest scheduled target. **Best times card** on `/studio-analytics` (`StudioAnalyticsController::bestTimes()`): per account, the best hours so far with their lift and post count, "Still learning: X of 5 posts with numbers", the extension note (Facebook profile/Reddit read no numbers back), and the next best time with its reason. Tests: `StudioBestTimeTest`.

**Long-form AI writing** (2026-12-14, the user: "AI writing results for social media are too short. It should be long"): captions are long-form in the admin's voice (story-led, practical, short paragraphs with an empty line between them, a few emoji, a question or call to action at the end; easy Taglish where the company writes that way, English first for LinkedIn, Pinterest, Reddit, YouTube, X — `StudioText::ENGLISH_FIRST`). Never name a style reference in a prompt or in the product. `StudioText::LENGTHS` (words): Facebook / Facebook profile 180–350, LinkedIn 150–300, Instagram 120–220 + hashtags, Reddit 200–400 plain (no hashtags), YouTube 60–150, TikTok 50–120, Pinterest 40–75 (500 characters), X 15–40. `StudioText::caption()` writes one caption for all the platforms given: the most demanding platform's range within the strictest `captionMax` (`wordRange($platforms, $limit)`), so ask per platform for full length. `StudioPostMaker::RULES` carry the same lengths, `StudioPostMaker::VOICE` (public) is shared, and `StudioPostMaker::fit($text, $max)` trims only past `captionMax`, at a line or sentence end, keeping a closing hashtag line. `StudioText::complete(…, $timeout, $effort = 'low')`: Claude gets `max_tokens = $max + 4096` (the 5.x models think by default and thinking counts against it) and `output_config.effort` (captions and the maker use `medium`); OpenAI reasoning models `max_completion_tokens` and Gemini 2.5+ `maxOutputTokens` get the same room. No `temperature` for Claude; errors through `StudioErrors::say()`. Tests: `StudioAiWritingTest`, `StudioPostMakerTest`.

**Share to my Facebook profile** (2026-12-02): Facebook's API cannot post to a personal profile, so the **DS AXIS Facebook Sharer** Chrome extension (`resources/facebook-extension/`, MV3, its own extension, not the LinkedIn one; zipped with the server address by `StudioShareExtension`, downloaded from Studio > Settings `#share`) shares each company Facebook Page post to the admin's own profile, in their signed-in Chrome. `StudioProfileShares` (run by `studio:run`): `plan()` makes a `studio_profile_shares` row for each published facebook target since `activeSince` (set when the key is first made or sharing is switched back on; 48 h lookback) for the chosen companies, due a random `delayMin`–`delayMax` minutes later, moved into `dayStart`–`dayEnd`; `writeCaptions()` has `StudioText::profileShare()` write first-person words in the admin's `voice` (no hashtags or links, not the Page caption again, varied openings; after 3 failed AI tries the share waits in "review" with the error); then status `review` (reviewFirst, default on) or `ready`. The extension (`background.js`, every minute) calls `/api/studio-share/v1/next` (Bearer `fbs_…`, `StudioShareAgentToken`, throttle 30/min): one share at a time, at most `dailyMax` a day, only in the hours; a "try it without posting" test (`testUrl`) comes first. It opens the post in a background tab; `facebook.js` presses the post's Share button (found by aria-label/text, English plus a few Filipino words; never the top bar, never the instant "Share now" menu item, never a comment box that was already on the page), picks "Share to Feed"/"Write post" when a menu shows, types the words (execCommand insertText, paste fallback), presses "Share now"/"Post", waits for the box to close; the tab is closed and `/report` posted. Retried later (max 3): failures before anything was pressed (`logged_out`, `no_share_button`, `no_composer`, `page_not_loaded`, `timeout_before_post`, ...). Never retried: `unsure` (Post pressed, no clear answer; also a share left `sharing` for 15 min), `fb_refused`, `needs_you` (the box is left open with the words in it, plus a Chrome notification). A step that times out before Post closes its tab at once, so it cannot press Post later. The admin's buttons (`studio-share-action`): approve (with edited words), now, skip, rewrite, done ("it was shared"). The sidebar's Scheduler badge counts shares in review/unsure. Tests: `StudioProfileSharesTest`. `facebook.js` was checked in headless Chrome on stand-in pages (share dialog, share menu, test run, signed out, no button, a box that stays open) and `background.js` with a fake chrome API; it has NOT run on real Facebook yet, so expect selector fixes in `facebook.js` (`shareButton`, `composer`, `feedChoice`, `postButton`).

**Scheduler flow picture** (2026-12-02; REMOVED 2026-12-08 at the user's request, "one complete reporting" in Studio > Flows): the card, its script and `GET /studio-scheduler-flow` are gone. The Scheduler now shows only a yellow "Open Flows" bar when shares wait (`waitingShares` = profile review/unsure + group review/unsure), and the sidebar's share-review badge moved from Scheduler and FB Groups to Flows. Flows' profile and group share rows got the buttons (approve / share now / write again / skip / done, posting to `studio-share.action` with `caption` and `studio-groups.share` with `text`; the words come in full as `full` when `editable`; the 30 s refresh never redraws over words being typed), and `/studio-flows` without `?brand` opens the first company with shares waiting. The Groups page keeps its own queue. What the removed card was: a "Post flow" card above the calendar (`#flow`): When (scheduled / going out / drafts) → Where (each connected platform, chips waiting/going/live/failed) → Result (live with views, failed) → My profile (shares) → Results. Nodes are buttons; arrows are an SVG drawn from the nodes' positions (thickness by count, moving dashes and dots where something is on its way; under 1200 px the columns stack and one arrow joins each group). Clicking a node lists its posts below with Details / Retry / Post now, and the share rows with editable words and their buttons. Data: `/studio-scheduler-flow?days=7|30` (`StudioSchedulerController::flow`), refreshed every 30 s (not while a share's words are being edited); the company chips filter it.

**Post results** (2026-12-02): `/studio-analytics` (+ `-data`, POST `-refresh`, `-ai`; sidebar Studio > Results). `StudioInsights` reads each published target's numbers into `studio_post_targets.metrics` (`studio:run`, 8 a minute: every 3 h on day one, 12 h in the first week, 2 days in the first month, then weekly, for 60 days; X every 2 days then every 10, since each read costs $0.005). Facebook posts: `shares,reactions.summary(total_count),comments.summary(total_count)` (videos/Reels: `likes.summary`, `comments.summary`); views and reach (`/insights` `post_media_view`, `post_total_media_view_unique`; Reels `/video_insights` `blue_reels_play_count`) only with Settings > Meta "Read views and reach" (`app.meta.insights` adds `read_insights,instagram_manage_insights` to `MetaPlatform::scopes()`; without it Meta returns empty data, no error). Instagram: `like_count,comments_count,shares_count,saved_count,total_views_count` (April 2026 fields, instagram_basic), plus `/insights reach,views` with the switch. YouTube: `videos?part=statistics`. TikTok: `/v2/video/query/` only with `video.list` (Settings > TikTok "Read TikTok stats", `app.tiktok.stats`; private posts have no numbers). X: `/2/tweets?ids=&tweet.fields=public_metrics` (`post.fields` fallback; `repost_count` or `retweet_count`). LinkedIn has no API for a member's post stats, so they come from the LinkedIn module's synced `linkedin_posts` (same words within 12 h). The page: KPIs, views/engagements by day (ApexCharts), per-platform averages, "What works" / "What does not" (score = the post's engagement rate over its platform's, or its engagements over the platform average; a platform with one measured post is compared with all; best = the top half, at most five; worst = only posts out for 24 h or more), patterns (photo/video, time of day, weekday, video length, a question in the caption, company; at least 2 posts per side and a 1.2× difference), "Ask AI what's working" (`StudioText::complete` on the numbers), and a sortable table. Tests: `StudioInsightsTest` (also covers the flow endpoint).

**Page growth** (2026-12-09: "see the history of performance of each page, its engagement, likes, followers"; the user chose Studio's connected pages only, not their personal profiles): `/studio-growth` (+ `-data` `?days=30|90|365&brand=`, POST `-refresh` "Read now"; sidebar Studio > Page growth; `StudioGrowthController`). `StudioAccountStats::snapshotDue(3)` in `studio:run` reads each active account once a day after `READ_AFTER` = 06:00 Manila into `studio_account_stats` (one row per account per `statDate`, unique; look days up with `whereDate`, since the date cast stores `Y-m-d 00:00:00`). Totals as read that day: Facebook `followers_count,fan_count` (Page token; `fan_count` dropped on a code-100 refusal); Instagram `followers_count,follows_count,media_count`; YouTube `channels?part=statistics&id=` (subscribers unless hidden, all-time views, videos); TikTok `/v2/user/info/?fields=follower_count,following_count,likes_count,video_count` only when the sign-in has `user.info.stats` (not asked for by `TiktokPlatform::scopes()`; the row says how to add it); X `/2/users/{id}?user.fields=public_metrics` (costs credits: "Read now" skips an X account read in the last `X_MIN_HOURS` = 12); LinkedIn (member) gives no follower count to Studio's sign-in, so since 2026-12-14 the LinkedIn module's Chrome extension (1.8.0) reads it once a day and writes the day's row (`LinkedinMyStats::toStudio`); `StudioAccountStats` reads a `linkedin` account through `LinkedinMyStats::forStudio()` (today's count, or a plain note: module not set up / connect the extension / needs 1.8.0 / last try), see §10.7 "My follower count". Day numbers for `insightsDate` = yesterday (Manila midnight to midnight as `since`/`until`), only with `app.meta.insights`: Facebook `/insights` `page_media_view`, `page_total_media_view_unique`, `page_post_engagements` (period day, the last value); Instagram `/insights` `views,reach,total_interactions` (`metric_type=total_value`); asked all at once, else one by one, so a metric Meta no longer knows (its Page metrics are being renamed in 2026) costs only itself. A failed read keeps the day's numbers already read, notes why, and retries in 30 min (RETRY) or 3 h, `MAX_ATTEMPTS` = 3 a day; an answer with no numbers is not asked again that day. The page: KPIs (followers, gained, views, engagements, Studio posts), a followers line per page (or "gained since the start"; a repeated platform gets its own color; gaps are unread days), a card per page (followers + change since the last read before the period, page likes / following / posts / views tiles, followers area + daily views/engagements columns, or Studio posts when there are no daily numbers, the note), and a day-by-day table per page. Checked in headless Chrome on 90 seeded days (desktop + phone). Tests: `StudioAccountStatsTest`.

**Platforms per company** (2026-12-09: "for John Tugare ... posting should be in my personal Facebook, IG, and LinkedIn. No need for YouTube and TikTok and X ... for company accounts, let's also put pinterest and reddit ... remove X or twitter on all"; company LinkedIn = the business Pages, personal LinkedIn = the profile). `studio_brands.platforms` (JSON, null = `config('studio.brand_platforms')`: `personal_keys` [johntugare] → `personal` fbprofile, instagram, linkedin; others → `company` facebook, instagram, youtube, tiktok, linkedin_page, pinterest, reddit); `StudioBrand::platformKeys()` (config order, minus platforms turned off) / `usesPlatform()` / `isPersonal()`; ticked per company in Settings (Edit company, `platforms[]` + `platformsField`; at least one). Only a company's own platforms get Connect buttons, scheduler accounts (`save()` refuses others: "Tick it under the company in Studio > Settings first"), Post library files, Page growth reads. A platform with `'off' => true` (X) is dropped everywhere through `StudioPlatforms::offered()` / `offeredApps()` / `isOff()`: no Connect, no app card, the scheduler and `StudioPublisher::publishTarget` refuse it ("turned off in Studio"), no stats or metrics reads; the X driver and its tests stay (tests call `xOn()`); migration `2026_12_09_300000` canceled X's scheduled/draft targets (and posts left with nothing). The `x` preset/design size keys stay for old projects, relabelled "Landscape 720p" / "Landscape post". New platform keys: `fbprofile` ("Facebook profile", app `extension`), `linkedin` relabelled "LinkedIn profile", `linkedin_page` (app `linkedin_pages`), `pinterest` (app `pinterest`, captionMax 500, title 100), `reddit` (app `extension`, photos/text only, title 300). `StudioPlatforms::forAccount($account)` picks the driver from `meta.app` when an account was signed in through another app (Instagram Login → `instagram`), else the platform's app; `saveAccount` drops a stale `meta.app` when a sign-in without one reconnects the same row. Drivers that read their own numbers implement `ReadsAccountStats` (Page growth) / `ReadsPostMetrics` (Results); `StudioAccountStats` / `StudioInsights` ask those first. Settings pick step (`PICK_APPS` meta, linkedin_pages, pinterest; the session pick carries `app`).
- **Pinterest** (`PinterestPlatform`; app keys "App ID"/"App secret key", optional `app.pinterest.sandbox` = "My app has Trial access"): OAuth at pinterest.com/oauth, token `/v5/oauth/token` (Basic, `continuous_refresh`), 30-day access / 60-day rotating refresh, renewed under a lock per Pinterest user and saved on all that user's boards (`shareTokens()` after a pick). One account row per board (`externalId` = board id; meta boardName, privacy, public, userId, sandbox, boardOwner, note). Photo pins from `publicUrl()`; video pins `POST /v5/media` → S3 form upload → `processing` → poll → pin with `video_id` + cover key frame. Options `title` (default post title / caption first line, 100), `link` (http(s); default first caption link, else website), `alt` (500). Trial: sandbox host `api-sandbox.pinterest.com`, photos only (the scheduler refuses videos to a sandbox board), no numbers; a 401 on live with a working token says "Trial access". Stats: board followers/pins + profile followers/monthly views in the note; metrics: pin analytics (90-day window). Tests `StudioPinterestTest`.
- **LinkedIn on your own profile for every company** (later 2026-12-09: "it should be posted for linkedin in my own profile account regardless of the company. only fb pages, ig pages, youtube, tiktok, and reddit it differs"): the company defaults have `linkedin` instead of `linkedin_page`, and `linkedin_page` / app `linkedin_pages` are `'off' => true` (driver and `StudioLinkedinPagesTest` kept; tests call `pagesOn()`). `linkedin` is `'oneForAll' => true`: `StudioPlatforms::saveAccount()` ends with `shareAccount($account)`, which copies the same sign-in (name, tokens, expiry, meta, status) to a row on every other company that uses the platform, renewing rows with the same externalId and skipping a company that has another account of its own on it; `shareTo($brand)` (called after Settings saves a company) gives a company that just ticked LinkedIn the newest connected profile; disconnecting a oneForAll account deletes every row with that externalId ("disconnected from every company"); the OAuth success message says it was connected on every company; the company card marks it "all companies". Migration `2026_12_09_500000_studio_linkedin_profile_for_all`: `linkedin_page` → `linkedin` in companies' own lists, cancels waiting LinkedIn Page targets, copies the newest connected profile (raw row, encrypted token) to each company on LinkedIn without one. Tests `StudioLinkedinProfileForAllTest`.
- **LinkedIn Pages** (off since later 2026-12-09) (`LinkedinPagesPlatform extends LinkedinPlatform`, a separate app with only the Community Management API; scopes `w_organization_social r_organization_social rw_organization_admin`): one candidate per Page from `organizationAcls` (meta role/roles/organizationUrn; the pick shows the role: numbers need ADMINISTRATOR), posts as `urn:li:organization:<id>` (LinkedinPlatform gained `owner()`, `place()`, `scopes()`, `exchangeCode()`, `refusalHint()`), followers `networkSizes`, post numbers `organizationalEntityShareStatistics`; uses the profile app's API version setting. Tests `StudioLinkedinPagesTest`.
- **Instagram Login** (`InstagramLoginPlatform`, app `instagram`, "Instagram app ID/secret" from the Instagram use case's Business login settings; for a Creator account with no Page, i.e. John Tugare): instagram.com authorize → api.instagram.com token → `ig_exchange_token` (60 days) / `ig_refresh_token`; graph.instagram.com only (no rupload: Reels/photos pulled from `publicUrl()`); accounts saved with `meta.app = 'instagram'`; insights follow `app.instagram.insights`, else `app.meta.insights`. Settings hides its button for a company that posts to a Facebook Page. Tests `StudioInstagramLoginTest`.
- **Facebook profile and Reddit** go out through the Sharer extension (no API): see "Extension posts" below.
- Post library: `StudioPostLibrary::filePlatforms($brand)` = the company's platforms that take photo posts, mapped by `config('studio.library.file_for')` (fbprofile → facebook file, linkedin_page → linkedin file); `ensureFiles()` adds missing files when a post is opened, captions from `derivedCaptions()` (Pinterest: hashtags moved to the end, at most 3, 500 chars cut at a word; Reddit: no hashtags or emoji-only lines); `refreshStarter` re-derives them when their source caption takes a rewrite and they were untouched. `StudioText::caption()` writes Reddit-only captions plainly (no hashtags/emoji/sales, 1200 chars). Tests `StudioPlatformsPerCompanyTest`.

**Extension posts** (2026-12-09; the user chose the extension for John Tugare's Facebook profile and for Reddit: no API for the profile, Reddit's API needs approval). Accounts with no token, added in Settings: "My Facebook profile" (`fbprofile`, one per company) and "Add a subreddit" (`reddit`, one row per subreddit: subreddit, Reddit username, postAs image|text, gapDays 1–60 default 7, flair, notes; r/, u/, URLs stripped; u/name → `u_name` = the user's profile) via `StudioExtensionPosts::addAccount` (throws `InvalidArgumentException` with readable words). `ExtensionPlatform` (app `extension`) publishes by parking the target in `processing` `{via: extension, step: waiting, tries}`; `StudioGroupShares::pick()` hands a due one out (before profile shares; other steps wait in the gap before it; a 5-minute gap after the last step; not held to sharing hours, not counted in lastShareAt) as task `pp-<id>` (`profile_post`, facebook.js) / `rp-<id>` (`reddit_post`, new reddit.js, www.reddit.com's submit page since extension 1.7.0 (old.reddit.com's form before: see "Reddit on www.reddit.com" below): title (option `title` ≤ 300, else the caption's first line, hashtags removed), body = `writtenCaption` (no tracked links) as markdown without hashtags; picture posts put the body in the first comment; flair), only to extension ≥ `MIN_AGENT` 1.5.0 (2026-12-09: 1.4.0 typed line breaks with the browser's `insertLineBreak`, which Facebook's editor (Lexical) drops, so a post's lines ran together and "paghahanda.Ngayon" became a link; 1.4.1's `lineBreak()` sends Shift+Enter as a key event, which Lexical handles itself, then a `beforeinput` insertLineBreak, then the old command; `typedFully` now also checks that every line is still a line of its own, and the first fallback is a paste, which Lexical splits into paragraphs. Checked against a real Lexical editor in headless Chrome (scratchpad harness), not against facebook.com). Reports go through `/api/studio-share/v1/report` → `StudioExtensionPosts::report`: ok (+ permalink) publishes; safe errors retry up to 3 times; Reddit signed out / wrong account / banned fail at once; a handed-out post with no report goes back to waiting once with "look for it first", then fails unsure; `StudioPublisher::checkTarget` fails one not taken in `WAIT_HOURS` = 12 with what to check. Reddit safeguards (`redditHold`, in the scheduler and again at posting): `gapDays` between posts to one subreddit, at most 2 Reddit posts a day per company (scheduled/publishing/processing/published count). Scheduler: waiting extension posts are taken back by Cancel/Delete (`StudioExtensionPosts::cancel`, false once the extension has it) and per-platform **Stop**; **It went out** (`markPosted`, optional post address checked) for one finished by hand (e.g. a Reddit captcha); `extensionNote()` warns on the Scheduler and the company card when the extension is not set up / not connected / older than 1.5.0 / not seen for an hour. Extension 1.5.0 (2026-12-09). The user: "it opens the reel window of FB but just loads there and it closes on its own". Facebook shares every video as a reel, so adding one to the profile post box can open Facebook's reel editor over the box, or turn the box into it; 1.4 waited for the video in the post box, then gave up and closed the tab. `profilePost` for a video now does this: `videoShownIn()` (the post box, or the newest new dialog / the /reels/create page; the file is fed into the editor's own input once if it opened empty), then `videoScreens()` (the caption wherever a new place to type appears, again on a screen that lost it; Next; then Post / Share / Publish (`FINAL_WORD`) once it turns on; 6 minutes in all, inside the step's limit, now 12 minutes). When Facebook stalls, the step returns `needs_you`, which leaves the tab open with a notification, and its message names the page, the heading and the buttons it saw. This was tested only on stand-in pages (reel editor over the box, opening without the video, the box turning into it, never showing the video; and the whole extension in headless Chrome), which are guesses at Facebook's reel editor; the real one has not been seen. Extension 1.4.0: Reddit host permissions, the worker downloads the file and hands it to the tab in 2 MB base64 pieces, a "pressed" flag so a crash reports unsure/no_tab. Stand-in tested only (7 Facebook + 21 Reddit page cases, and the whole extension in headless Chrome against a stand-in DS AXIS): on real Facebook/Reddit failures, ask for the popup's error text before changing selectors. Tests `StudioExtensionPostsTest`. Extension 1.5.1 (2026-12-10). The user's profile share of a Page reel failed: "The post’s Share button was not found (page /reel/1171748685317682 ... saw "Share, 0 shares", "Share, 66 shares", "Shared with Public")". A reel's page names no owner on its buttons and keeps the next reels drawn below the one asked for. `SHARE_ARIA` now takes "Share, N shares"; on a reel / video page (`viewingReel()`: /reel/, /reels/, /watch, /<page>/videos/) with several Share buttons, `reelShareButton()` presses the one whose block (`unitOf()`: its biggest ancestor holding no other candidate) links to the reel id, else the one inside the window (`inWindow()` > 0.5; a block naming the Page breaks ties), and none when no button is on screen (never the next reel's); no scrolling around on a reel page (it moves to the next reel); the error marks buttons "(off screen)". Server: `StudioProfileShares::REEL_AGENT` 1.5.1, `isReelUrl()`, `agentTooOldFor()`: a reel's profile share (dueTask / nowTask) and group share (shareTask) wait for 1.5.1 with "Download the extension again ... version 1.5.1 is needed to share a reel." (held, attempts kept), while other shares go. Tested on a stand-in reel page in headless Chrome (1.5.0 gives the user's exact error there) and in `StudioProfileSharesTest` / `StudioGroupSharesTest`; not yet on real Facebook (the reel's share box itself is untested: ask for the popup's text if it stops after "Found the Share button").

**Reddit on www.reddit.com** (extension 1.7.0, 2026-12-15). The user: "Reddit's submit form did not show (page old.reddit.com/r/phagriculture/submit, tab hidden, it says "forbidden (reddit.com)") (tried 3 times)". Cause: Reddit closed old.reddit.com, where 1.4–1.6 posted text and one-picture posts (sign-in required from about July 2026; its Sept 30, 2026 notice limits it to accounts that used the old site in the six months before, moderators excepted; signed out, old.reddit now redirects to `/login/?reason=lor2`); the account check had passed through `/api/me.json`, only old.reddit's pages answered "forbidden". Now every kind goes on www.reddit.com: `StudioExtensionPosts::task()` sends `url` = `https://www.reddit.com/r/{sub}/submit/?type=TEXT|IMAGE` (the account's own profile `u_<name>`: `https://www.reddit.com/user/{name}/submit/?type=...`) and `fallbackUrl` = old.reddit's form (`/r/{sub}/submit`, `?selftext=true` for text; null for a gallery). `REDDIT_AGENT = '1.7.0'`: `agentFor()` gives it to every Reddit target, so an older extension gets the held message "version 1.7.0 is needed to post to r/x (Reddit closed old.reddit.com, where older versions posted)" and `extensionNote($uid, 'reddit')` says the same; profile posts keep MIN_AGENT/NEW_KINDS_AGENT. `reportFail` no longer appends "Press Retry once it is fixed." when the extension's words already say Retry ("Tried N times. " + its words). `reddit.js` (V = 3) finds www.reddit.com's parts through open shadow roots (`deepAll`, `deepIn`, `around()` across shadow hosts) by name/role/label/placeholder/test id with fallbacks: title (`textarea|input[name=title]`, else `faceplate-textarea-input[name=title]`'s inner textarea, else a field labelled Title), the "Text" / "Images & Video" tabs (`aria-selected`; a disabled tab = text_off / images_off), the text (`shreddit-composer` outside `comment-composer-host`: "Switch to Markdown" (its "Switch to markdown?" dialog confirmed), then `shreddit-markdown-composer`'s textarea; else a paste into the Lexical `[slot=rte]` box), pictures (a file input not inside `shreddit-composer` / `reddit-rte` / `comment-composer-host`, `multiple` for a gallery; previews counted), flair (a button saying flair → the dialog's radio/option named like `flair` → Add/Apply), Post (`#inner-post-submit-button` / `[data-testid=submit-post-button]`, else a button saying Post) once it turns on. A picture post's words go in the Images tab's own "Body text" box when it has one (`result.bodyInPost`, also sent with the `pressed` message: background.js then skips the comment), else in the first comment: on the new post's www page, `comment-body-header comment-composer-host` (Reddit's own selector), its "Join the conversation" trigger, Markdown when it can, `button[slot=submit-button]`, success = a `shreddit-comment` by the account with the words. Signed in as: `/api/me.json`, else `/user/me/` (Reddit moves it to `/user/<name>/` or to its sign-in), else the page's `#login-button`. "Already posted?" (task.again, and after a Post with no answer, 15 minutes): `/user/<name>/submitted.json`, else (Reddit answers 403 to some) the account's Posts page `/user/<name>/submitted/?sort=new` read with DOMParser (`shreddit-post` `permalink`, `post-title`, `created-timestamp`, `subreddit-prefixed-name`). `refusal()` sorts Reddit's words: "doing that a lot / take a break for N minutes / try again in N" → rate_limited (retryMinutes); a human check (`human-verification-dialog`, a captcha challenge frame, "prove you're human") → needs_you, tab left filled in; flair → flair_required; text / images not allowed → text_off / images_off; community not found / private / banned / quarantined → no_subreddit; banned from it, karma / account age, approved members only → not_allowed, each with Reddit's words, what to do and "then press Retry"; Reddit's "post check" box → needs_you with its words; anything else → reddit_refused "Reddit did not take the post and said ... Fix what it asks for ..., then press Retry"; no_form says to open the submit page in that Chrome, do what Reddit shows, then Retry. old.reddit only as the fallback (`background.js` `oldRedditFallback`): once, when the new page answered no_form / no_file_input before anything was pressed and the task has a `fallbackUrl` (never a gallery); reddit.js first checks `oldClosed()` ("forbidden" in its title/heading, or its sign-in page, or a move to www's sign-in: code old_closed); then the worker keeps the new page's own words with "(old.reddit.com, tried instead, is closed to this account too.)" and does not try old.reddit for 30 days (`chrome.storage.local.oldRedditClosed`); an old.reddit form that also fails gives back the new page's words; one that works posts there (1.4.0's steps, its comment on old.reddit's page). Never in a loop. Checked only on stand-in pages built from Reddit's real public pages and scripts of 2026-12-15 (the submit page itself shows only to a signed-in account, so its layout is a guess): 69 reddit.js page cases and the whole extension in headless Chrome (scratchpad `R/www/pages.mjs`, `worker.mjs`); not yet on real Reddit: on a real failure, ask for the popup's error text (it names the page and what it says) before changing selectors. Tests: `StudioExtensionPostsTest`, `StudioExtensionWordsAndPhotosTest`.

**Facebook Groups** (2026-12-04): Studio > FB Groups (`/studio-groups?brand=`, `StudioGroupsController`, `studio-groups.js/.css`): per company, groups added one by one by URL (`StudioFbGroup::cleanUrl`; table `studio_fb_groups`), membership checked by the extension (unknown/member/not_member/requested; a group not joined is never shared to), settings on `studio_share_settings` (groupsEnabled, groupsDailyMax 3 across all companies, groupsGapDays 7 per Facebook group, groupsReviewFirst (off since 2026-12-08 at the user's request: group shares go out without asking; new admins start with it off in `StudioShareSetting::for`, migration 2026_12_08_200000 switched it off for everyone, and switching it off releases the waiting shares through `StudioGroupShares::approveWaiting`, except those with no AI words or a group that cannot take them), groupsLink, groupsMinGapMinutes 60 between ANY two shares, metricsDays '1,3,7'), the queue (approve/now/save/skip/rewrite/done). `StudioGroupShares` (run by `studio:run`): `plan()` picks each day's groups at random times inside the share hours, newest Page post of that company the group has not had (last 7 days); AI words per group (StudioText, ≤320 chars, no hashtags, never repeated) + the tracked link; checks (`group_check` 30–90 min after, then daily up to 7 days: pending → published/declined + permalink); number reads (`post_metrics`) at metricsDays into `metrics.day[N]` (+ latest at the top), also for profile shares with a permalink; reads/checks only inside the hours, ≤12 a day, 5 min apart (cache-based). The extension API (`/api/studio-share/v1/next|report`) now hands ONE task at a time across everything: test > profile share > `group_verify` (gv-N) > `group_share` (gs-N) > `group_check` (gc-N) > `post_metrics` (pm-gN/pm-pN); group steps only to extension ≥ 1.1.0 (`StudioGroupShares::MIN_AGENT`; older ones are told to update; the token middleware writes a changed X-Agent-Version at once). Extension 1.1.0 (`resources/facebook-extension/`): each step in its own background tab, dwell 3–8 s, 2–5 scrolls, hover + 0.5–1.5 s before each press, typing 40–140 ms a letter in chunks (timers via the worker, since background-tab timers are throttled), closes the tab after 4–10 s; group_share pastes the Page post URL first (keeps its preview), deletes the URL text, types the words (ending in the tracked link), Post; "pending approval" → pending. Tested only on stand-in pages: expect selector fixes in `facebook.js` (composer, pending wording, preview, membership buttons, my_posted/pending/declined_content, count wording). Tests: `StudioGroupSharesTest`.

**Tracked links** (2026-12-04): every http(s) link in a post's caption is replaced at publish time by a short link (`StudioLinks::trackCaption`, called from `StudioPublisher::publishTarget` → `studio_post_targets.publishedCaption`, which `captionText()` returns; one `studio_short_links` row per URL per target, reused on republish; never a reason a post fails). Links on a company website host (any brand `website`) get UTM: utm_source=<platform>, utm_medium=social|group|profile, utm_campaign=studio-<postId>, utm_content=<brand key | group id>. Group words get `forGroupShare` links. `/go?c=CODE` (`studio-link.go`, no session/CSRF, throttle 120/min) records `studio_link_clicks` (ipHash = sha256(ip.app key), CF-IPCountry, device/os/browser, referrer host, isBot for facebookexternalhit and other previewers — still redirected; unique = same ipHash+client in 24 h) after the response, then 302s. Settings > Links: on/off, UTM on/off, short address (`links.base`, verified by fetching `{base}/go?c=0` for the `X-Studio-Links` header; e.g. go.anee.io pointed at Laravel Cloud). Results > Link clicks (`/studio-links-data`). Tests: `StudioLinksTest`.

**Group shares from the Page post itself** (2026-12-08, the user: a group share "did not include the photo ... turn off the custom link and directly share the post from the page"): "Add a tracked link" (`groupsLink`) is off by default (`StudioShareSetting::for`, `cfg()` null → off; migration 2026_12_08_400000 switched it off for everyone); words written with a link go out without it (`StudioGroupShares::withoutLink` when handed out). To extension ≥ 1.3.0 (`NATIVE_AGENT`) a group share task has `mode: 'share'` (when the group has a name): the worker opens the Page post (`postUrl`), presses its Share button, picks "Group" in the share box or menu (behind a "Feed" picker in newer boxes), finds the group in Facebook's list by its exact name (searching the list when needed; a name cut with "…" matches its start), and only types and posts in a box whose dialog names the group (never the share box for your own feed); `mode: 'compose'` (older extensions, or no name) is the old way (the group's own box with the post's address). New safe retries: no_share_button, no_group_choice, group_not_found. Background tabs draw no frames, so 1.3.0 also: looks for buttons without an opacity check (`shown`), treats "the words left the box / the box was cleared away / the post shows in the group" as posted even when Facebook's box never finishes closing (`postAndWatch`, shared by both ways), presses Post once more with Enter only when Facebook did nothing at all (button still on, words still there, nothing busy), and injects a page-world `requestAnimationFrame` stand-in on a timer while the tab is hidden (`frameShim`, that tab only). The profile share's "Share button not found" error now says what the page showed (`shareDiag`: path, tab visibility, anything that says Share). **1.3.1** (same day, a compose share went out as "https://www.facebook.com/1294..._1221...Minsan nakakalimutan...": the old way pasted the address first for its preview, then cleared it, and the box would not clear; the user: "move the link always to the bottom separated by a spaced line"): compose types the words, a blank line, then pastes the Page post's address at the bottom; `linkAtBottom` checks the address comes after all the words, else everything is typed again in one go in order; a box with words that will not clear stops with needs_you. The tracked link (when on) was already added after a blank line on the server. **Why a due share waits / Share now** (same day, the user: a profile share said "Waiting for its time" "but nothing is shared"): `StudioGroupShares::next()` keeps what it told the extension (cache `said`, an hour; `pick()` is the old body) and `heldBecause()` returns it when it is under 10 minutes old and no step went; Flows marks ready shares past their time `overdue` ("due since") with `held` ("Not gone yet: ...") on profile and group rows. "Share now" on a profile share (`StudioProfileShares::act` 'now') puts its id in cache `now` (6 h); the next check hands it out right after the still-going checks (`nowTask`), not held by the sharing hours, the day's limit or the gap after a group share (only when profile sharing is on). **1.3.2** (same day, the user's "Try it": "The post’s Share button was not found (page /permalink.php, tab visible, saw \"Share Katherine Castro's post\", \"Share Anee.io's post, 2 shares\" ...)"): Facebook's newer action bar is icons and counts only, and each Share button says whose post it shares. `SHARE_ARIA` also takes "Share X's post" / "Ibahagi ang post ni X"; share and group-share tasks carry `owner` (`StudioProfileShares::owners`: the Facebook Page account's name, the company's name; for "Try it" only when the address is a Studio post); `shareButton(task)` presses the button naming the owner (or the tab title's name), else a plain "Share" one, never one naming someone else (a lone named button only when no owner is known). Post metrics also read counts at the end of a label ("..., 2 shares", "Leave a comment, 3 comments").

**Find and join groups** (2026-12-08, the user: "automate joining of fb groups using my personal profile, and add it to the fb group list ... search terms ... requirements like the # of members ... let ai answer [the join form] ... random interval ... thru the extension and not shadow browser ... limits per day ... unjoinable" after 30 days): a card on Studio > FB Groups (`#join`). Search words per company (`studio_group_searches`: term, status active|paused, lastSearchedAt, searches, found, lastFound, lastSeen, lastError; ≤ 20 per company; `POST /studio-groups-terms`); joining settings for all companies on `studio_share_settings` (joinEnabled on, joinDailyMax 3 (1–10), joinSearchesPerDay 2 (1–6), joinGapMin/Max 45–150 min random between ANY two joins or searches, joinMinMembers 1000, joinMaxMembers none, joinPrivacy any, joinMinPostsWeek 1, joinSkipWords, joinAnswer on, joinAbout (the only facts the AI may use; empty = the sharing voice), joinNextAt; `POST /studio-groups-join-settings`). `StudioGroupFinder` (migration 2026_12_08_300000; `installed()` guards everything): after every other extension step, only to extension ≥ 1.2.0 (`MIN_AGENT`; older ones are told to update), `group_join` (gj-N, the oldest `joinStatus=queued` group) then `group_search` (gf-N, the words not searched for 7 days, only while fewer than dailyMax×3 groups wait); gates: sharing hours, 10 min after the last share, the 5 min step gap, `joinNextAt` (the first of a day 5–60 min into the hours), joins/searches a day, no new joins while 20 requests wait, nothing while a join is going (12 min, then "unsure"). A search report adds up to 6 groups that fit (members, privacy, posts a week, skip words in name/description), biggest first, to that company's list (`studio_fb_groups.source=finder`, searchId, postsWeek, `joinStatus` queued / requested / joined when Facebook showed them joined); a group on any list before (removed ones too, by fbKey) is never added again. Join report: joined → member (checked next turn), requested → `joinRequestedAt`, requirements/questions → skipped, group_missing → failed + paused, fb_refused → queued + joining paused 24 h, unsure/needs_you → membership unknown (the checker finds out), safe failures retried up to 3 times. Join questions: the tab posts them through the worker to `POST /api/studio-share/v1/answers` (only for the group being joined now); `StudioGroupFinder::answers` asks StudioText (first person, truthful, ≤ 250 chars, agree to rules, never passwords/codes/IDs/money, contact only if in joinAbout; JSON `[{i,text}|{i,choose:[k]}]`), cleans them, keeps `[{q,a}]` in `joinAnswers` (shown on the group row). The membership checker (`group_verify`) follows each request every 3 days (manual requested groups every 2); `afterVerify`: member → joined; requested/unsure still not let in 30 days after `joinRequestedAt` → `unjoinable` (paused, `unjoinableAt`, planned shares skipped, never queued again: the `join` action refuses it, and `plan()` never picks an unjoinable group); not a member after an unsure join → queued again (or failed after 3). With group sharing off and joining on, only the finder's groups are checked. Row actions `join` (skipped / failed / a manual not-joined group) and `nojoin` (queued → skipped). Extension 1.2.0: `group_search` reads Facebook's group search (scrolls for more; address, name, privacy, members, posts a day/week/month incl. Filipino, joined/"Cancel request"); `group_join` reads the requirements again on the group's page, presses Join (marked "pressed" first: never retried after), agrees to a rules dialog, reads the questions dialog (text boxes, radio lists, check boxes; a single "I agree to the rules" box is ticked without the AI), types the AI's answers, Submit; refusals → fb_refused; a Submit that never turns on → needs_you (tab left open with a notification). Tested only on stand-in pages: expect selector fixes on real Facebook. Tests: `StudioGroupJoinTest`.

**Group ranking** (2026-12-15, the user: "if the group does not allow your post to be posted, or not much interaction ... automatically rank the groups and prioritize those groups with higher interactions and allows posting. we still need to experiment of course on new groups"): `StudioGroupRank` (migration 2026_12_15_210000_studio_group_ranking; `installed()` guards everything; without it `plan()` keeps its old shuffle). **Score** = what one share in the group is worth: `p × (1 + I)`, with each result weighted `w = 0.5^(days/30)` (`HALF_LIFE_DAYS`), `p = (Σw live + 2) / (Σw live + Σw blocked + 3)` (`PRIOR_LIVE`/`PRIOR_BLOCKED`) and `I = (Σw·e + 2μ) / (Σw + 2)` (`PRIOR_SHARES`) over the measured live shares, `e` = reactions + comments + shares (the `post_metrics` reads, `metrics` latest) + human tracked-link clicks (`studio_short_links.groupShareId` → `clicks`), `μ` = the company's other groups' weighted interactions per measured share, shrunk to 1 (`(E + 3·1) / (W + 3)`; every company's other groups when the company has fewer than 3 measured shares). Results (`outcome()`): live = `published` (not `removedAt`); blocked = `declined`, removed after it went up (`removedAt`, set by `reportMetrics` when a published group post is gone), `pending` older than 7 days, `failed` with `errorCode = cannot_post` (Facebook would not let you post; `reportShare` keeps the agent's code in `studio_group_shares.errorCode`; the migration backfilled it from lastError); pending under 7 days = waiting; other failures do not count. A live share counts as measured when numbers were read, or it has a tracked link and is ≥ 1 day old. Shares are pooled per company + fbKey (a group removed and added again keeps its history). **Standings** (`rankStanding`; `STANDINGS` has label / badge class / icon): rested (`restedUntil` > now) → testing (fewer than 3 results since the last rest, `TEST_TRIES`) → low (≥ 3 measured live shares averaging under 1, `LOW_*`) → top (p ≥ 0.5) or mixed. **Rest** (auto mode only): the last 3 results since the last rest all blocked, or under 25% live after ≥ 6 → `restedAt`, `restedUntil` +30 days, `restReason` ("3 in a row declined by the group's admins" / removed / never approved / refused by Facebook, or "few posts go up (X of N)"), planned shares skipped (`skipPlanned`); after 30 days it is "Being tested (back from a rest)" from a fresh trial. **Picking** (`order($open, $room, $pct, $keep)`, called by `planFor` on the groups that can take a share now): "always" groups by score, then proven groups (top/mixed) for `room − E − always` places, then E groups being tested, then the other proven, the other tested, then low ones; E = `exploreSlots(room, groupsExplorePct)` = room × pct with the fraction rounded up at random (default 20, 0–50, `studio_share_settings.groupsExplorePct`); groups being tested are ordered by a Thompson draw (`draw()`: Beta(a+2, b+1) × (1 + Gamma(e+2μ) / (w+2)) from `rankStats` a, b, e, w, mu; `useRandom()` / `seeded()` make it deterministic in tests). Rested and "never" groups are left out (a rested group a post named in the composer stays in); composer-named groups still go first; the daily limit, the 7-day gap per group, the minutes between shares and the hours all hold. Ties: score, then longest since `lastSharedAt`, then id. **Refresh**: `recompute(uid)` writes `rankScore, rankApproval, rankInteraction, rankPos` (per company among shareable groups: active, member, not unjoinable, not never, not rested), `rankStanding, rankStats, rankAt`; run after every gs/gc/pm-g report and the queue's `done` (`afterResult`), by `ensureFresh` (rows older than 60 min) in `planFor` and the page's data, and hourly from `studio:run` (`recomputeDue`, a cache key per hour). **Owner**: `rankMode` auto | always (first in line, never rested; ends a rest) | never (never planned, planned shares skipped, stays listed) and reset (`rankResetAt`: earlier results stop counting, a rest ends) via `POST /studio-groups-action` `rank_always|rank_never|rank_auto|rank_reset`. **Page**: Studio > FB Groups shows a Rank column (round pill; "–" with the reason when not ranked), Standing (badge with icon + words, e.g. "Rested: declines posts (until Jan 14)", the why, "Score 4.86 · 67% × (1 + 6.3)"), Gone live (went up, approval % (X of N), held back by kind, waiting), Interaction (per live share, reactions/comments, link clicks), sort chips By rank / Order added (`#sgSort`), a "How groups are ranked" note (`#sgRankHow`, built from the constants), the ranking modal (`#sgRankModal`, reset asks with `Studio.confirm`), and "Shares for groups being tested (%)" in the settings. Interactions were already read by the extension (`post_metrics`, since 1.1.0): no extension change. Tests: `StudioGroupRankTest` (11).

**Flows** (2026-12-04): Studio > Flows (`/studio-flows?brand=&days=`, `StudioFlowsController` reads the tables directly; `studio-flows.js/.css`): one animated flow per company — Scheduled → Facebook Page → My profile → Groups → Clicks → Analysis — with counts, moving dots where work is on its way, a panel per node (items, links out, ApexCharts for clicks and 1/3/7-day numbers), 30 s refresh while visible, phone/tablet layouts. The Groups panel has the tabs Shares · Pending · Groups (Pending, 2026-12-09: the shares with status `pending`, waiting for the group admins; `S.gtab` 'shares' | 'pending' | 'list'). The Scheduler header links to it. Tests: `StudioFlowsTest`. **Every platform** (2026-12-09, the user: "include all platforms to show like IG, Reddit, etc. if not selected to publish or activated, no need to include it"): `data.platforms` has a box per platform of `$brand->platformKeys()` other than facebook that has an account for the company or posts in the period (`key, label, icon, color, viaExtension, n, accounts, connected, accountOk` (every account connected), `clicks` (links of that channel), waiting/going/live/failed, reactions/comments/shares/views of the live ones, `items` (40: what is on its way first, then newest; no drafts or canceled posts)). `data.fbChain` = the company posts to facebook AND has a Page account, Page posts, profile shares or groups: only then the Page → My profile → Groups boxes show (John Tugare: off; his Facebook profile is a platform box, `viaExtension`). Layout (`nodes()` in studio-flows.js): Scheduled on the left fans out to the Page and each platform box (`pl-<key>`, stacked in column 2), then My profile → Groups → Clicks → Analysis in a row on wide screens (`--fl-cols6` = 2 + those boxes) and down column 3 on tablets; each box gets its grid place through `--c3/--r3/--c6/--r6` (container queries at 600 and 1060 px), `.is-fan` when Scheduled fans out. A platform box's panel (`vPlatform`): connect / reconnect / via-extension note, KPIs, rows with "Open on <platform>". The analysis counts their likes + comments (`analysis.otherEng`, in `n`), and best posts list `other` / `otherOn`. Clicks (2026-12-08): each of the most-clicked links (top 8) is a row that opens in place (click, Enter or Space; `S.openLink`, kept across the 30 s refresh) with where it was posted (`placeUrl`/`placeLabel`: the group post or group, my profile post, the platform post), the page it goes to, the short link with a copy button, clicks by day (31 bars) and its top devices / where from / countries (`devices`, `from`, `countries`, top 4 each from `studio_link_clicks`).

**Flows > Reports tab** (2026-12-15, the user: "for the flows have another tab to have better reporting with graphics to make it easier for the results so far to see"; LinkedIn > Flows and Lead Finder > Flows got the same tab): Studio > Flows has two tabs, Flow (the animated flow, the default) and Reports (`/studio-flows?tab=reports[&range=7|30|90|0&company=&platform=]`; the filters are kept in the address with `history.replaceState`, and going back to Flow puts back `?brand=&days=`). Files: `StudioFlowsReportController` (route `studio-flows.report` in `routes/studio-flows.php`), `studio/_flows-report.blade.php` (included in `studio/flows.blade.php`, which now loads `public/axis-charts/axis-charts.js/.css` after ApexCharts), `studio-flows-report.js/.css`; `StudioFlowsController::index` passes `tab` and `reportPlaces`. The charts are drawn only the first time Reports opens, and are destroyed when the tab is left (they are drawn again from the kept data on return) or when their card is hidden by a filter: ApexCharts left in a hidden box redraws at width 0 and logs "NaN" errors. `studio-flows.js` listens for `studio:flows-view` and skips its 30 s refresh while the Flow tab is hidden. One JSON endpoint: GET `/studio-flows-report?days=7|30|90|0&brand=&platform=` (unknown days → 30, an unknown company → 404, an unknown platform → 422, errors through `StudioErrors::say`). "All" (0) runs from the first result (at most 365 days, `range.capped`; at least 7); past 90 days the days are summed into weeks starting Monday. **Places in a fixed order** (`StudioFlowsReportController::PLACES`, also the colour order: the first 8 get the `AxisCharts` series slots, the rest fold into "Other (…)" on the charts and keep their own column in the table): facebook, group (Facebook groups), profile (Shared to my profile), instagram, youtube, tiktok, linkedin, fbprofile | pinterest, reddit, linkedin_page, x. It shows: tiles with sparklines (posts published + from how many posts, shared in Facebook groups + waiting / declined, shared to my profile, link clicks + people, failed (posts + shares, with an icon and words), followers gained + followers now on N pages, views, engagements); by day: what went out (stacked columns per place), link clicks, followers gained (a line per company, or per page when a company is picked; a repeated platform is dashed), clicks by hour of day (Manila); went out vs failed and clicks per place and per company (horizontal bars; the place cards hide when a platform is picked, the company cards when a company is picked); the most-clicked posts and Facebook groups (top 10 + "Other"; an "Other" larger than the top bar is left out of the bars with a note, and kept in the table; the groups card only for all places or Facebook groups); clicks by kind of post (video / photo / several photos / words only, meters). Pillars are not reported: a scheduled post carries no library pillar. Every card has "Show as table" and a "No results yet" empty state with a hint. Rules: posts, shares, groups and links are the signed-in admin's (`usersId`), deleted rows (posts, targets, groups, links) left out; followers / views / engagements come from the companies' shared accounts (`studio_account_stats`, the same numbers every admin sees on Page growth). Tests: `StudioFlowsReportTest` (7: the numbers for a seeded mixed month, 7 days and All, the company and platform filters, another admin's rows, an empty account, bad filters and guests, the tab on the Flows page).

**Logs** (2026-12-08, the user: "a scheduler logs module where it lists not only the posts but the shares history and i can click these so that i can check where it is posted in the groups"): Studio > Logs (`/studio-logs`, `/studio-logs-data?brand=&type=all|post|profile|group&status=all|done|upcoming|problem&days=7|30|90|365&q=&page=`; `routes/studio-logs.php`, `StudioLogsController`, `studio/logs.blade.php`, `studio-logs.js/.css`; sidebar "Logs" under Scheduler). One list, newest first, of every post target (not drafts), every profile share and every group share of the admin (up to 1500 rows read per table, 50 a page, "Show more"); a row shows by its own time (posted / shared / due), so a number read today does not bring an old row back, and anything on its way is always in. Each row opens in place: the main link (`url`/`urlLabel`: the post on the platform; the post inside the group, else the group while it waits for the admins or after; my profile post), other links (the group, the Page post), the words, the times, the numbers, the error, and "Open in Flows" (`#page|#profile|#groups`). Only http(s) addresses are offered as links. Filters stay in the address (history.replaceState). Tests: `StudioLogsTest`.

**Post library** (2026-12-07): Studio > Post library (`/studio-posts`, routes in `routes/studio-posts.php`, `StudioPostsController`, `App\Services\Studio\StudioPostLibrary`, views `studio/posts` + `studio/post-item`, `studio-posts.js` / `studio-post-item.js` / `studio-posts.css`). Posts per company (tabs) and pillar (chips), each a small project with one file per platform (`config('studio.library.files')`: Facebook + Instagram 4:5 `ig_portrait`, LinkedIn `li_square`, X `x`) and its own caption. Designs are drawn in the browser from the words + photo with the `lib*` templates of `studio-design-library.js` (`D.libDoc`, `D.libFill`, `D.dropLayers`; also loaded in the Post designer); "Edit design" makes a design project from the file (kept on `studio_library_files.projectId`). Scheduling from a post draws each file to JPEG, `Studio.upload`s it, calls `studio-scheduler-save` per file (a CC BY photo's credit is appended to the caption), then `studio-posts-action` `scheduled`. Ready-made posts (`database/data/studio-library/<brandKey>/`: `batch-NN.json` 200 per company (Friday Tech Tambayan's added 2026-12-09: AI explained, phones and apps, the internet and staying safe, building things online and tech careers), written in easy Taglish since 2026-12-08, plus `celebrations-N.json`) are kept in step on each visit to a company's tab (`data` → `syncStarter`, under a cache lock): new ones are added on their own (deleted ones never come back; since 2026-12-08, because an empty tab behind the banner read as "the library is empty"), and once per change of the files (`StudioPostLibrary::stamp`) `refreshStarter` gives the admin's untouched copies the rewritten words and captions: only text still exactly as an earlier version had it (md5 fingerprints in `database/data/studio-library-history/<brandKey>.json`, made with `php artisan studio:library-history [--from=<copy of the old folder>]` BEFORE the files are replaced; a caption with the brand's site is matched back to `{website}`), never words of a post with a design made, never a caption of a file already scheduled. **PH celebrations** pillar (`ph_celebrations`, key code `cel`, 2026-12-08): one post per Philippine celebration (54: holidays, festivals, faith and Islamic days, seasons, plus any-day fiesta and harvest) for each company; a post names its `occasion`, a key of `config('studio.library.occasions')` ([name, studio-calendar.js `when` rule, tone festive|proud|quiet, span, approx], the same dates as the video editor's Occasions); cards and the post page show when it next falls (`Studio.Cal.nextOf` / `whenText`), and that pillar comes in one page of up to 120, the next celebrations first; their free photos (Openverse / Wikimedia Commons, hosts in `studio.library.photo_hosts`) are copied into the library by the page while open and by `studio:run --ai` (`fetchPhotos`, 3 tries, downloads `photo_gap_ms` apart; a 429/503 pauses every copy for Retry-After (1–30 min) without using a try; normalised to ≤2048 px JPEG + 640 px thumb). Starter captions write John Tugare's site as `{website}`, filled from the brand's Website on load (`withWebsite`; no website: that line is dropped). `StudioDesignController::index` now also sends the photos a design uses, however old. Tests: `StudioPostLibraryTest`.

**AI post maker** (2026-12-09, the user: "you add an image ... select a company ... and a prompt ... it creates or designs you a post ... 2 levels of options: design, and text content per social media (you can rewrite with prompt for each) ... generates the different format ... then the option to schedule it"): Studio > AI post maker (`/studio-make?brand=&photo=`, also "Make a post with AI" on the Post library; `routes/studio-posts.php`, `StudioMakeController`, `App\Services\Studio\StudioPostMaker`, view `studio/make`, `studio-make.js/.css`). Four steps kept in localStorage (`studio-make-v1`; a draft survives a reload unless it was saved, a photo is sent in, or another company's draft has ideas): **Brief** (company = the design's theme, photo optional: upload / library / none, what the post is about, Taglish or English) → POST `-ideas` (`throttle:20,1`; `StudioPostMaker::ideas`: the AI sees the photo and writes 3 ideas `{type: statement|tips|question|myth|quote|announce, pillar, angle, words{label, headline, sub, points, cta, quote, name...}}`, `more[]` = headlines to avoid for "More ideas") → **Pick**: each idea drawn in two of the Post library's own layouts (`D.libDoc`, only layouts `D.libFits`; `candidates()` in `studio-make.js` keeps a layout only if its group suits the kind (`GROUPS`), it is not one-occasion (`NICHE`: hiring, webinar, sale... only for announcements) or misleading (`SKIP`: review stars, ✕ mistakes, carousel slides...), it has no photo box when there is no photo, it takes the main words and points exactly when the idea has them, and it asks for no number / details / role the AI did not write; ranked by `PREFER` order, words that would not show, photo fit); ⇄ swaps a layout; captions per photo platform of the company via POST `-captions` (`throttle:60,1`; two options, or one rewrite `{text, how}`; voice borrowed from John Pagulayan's style, never his name in prompts; per-platform rules in `StudioPostMaker::RULES`, YouTube = a title line ≤ 90 chars + description + #Shorts) → **Design** (added later 2026-12-09, the user: "the edit part should have a design editor as well (before editing captions manually or on the picture which goes to another step)"): the Post designer itself in an iframe of `/studio-design?embed=1` (`StudioDesignController` `embed` → config `embed: true`, no project, body class `studio-embed` hides the page's top bar and sidebar; `studio-design-ui.js` `EMBED`: reads `window.parent.StudioDesignBridge` `{doc(), photos(), name, change(doc)}` at boot, sets `bridge.flush`, sends every change back 250 ms after it instead of autosaving, no size list, no company switch, no export). The maker keeps the edited design in `st.edit.doc` (made at `ig_portrait`; `docAt(size)` = a copy with the new width/height, since layers sit by fractions of the canvas, like the designer's own size change; untouched = drawn from layout + words), syncs `words` from its role layers (`wordsOf`), and offers "Start from a layout" (drops the edits, with a confirm), change / no photo (an edited design swaps the photo, or hides its photo boxes) and "Undo all design changes" → **Words & captions**: the words on the picture (an edited design shows only the boxes it still has; typing writes into it via `putWords`) and each caption (rewrite with a prompt, undo) → **Every format**: the design in each file size (`StudioPostLibrary::platforms()`) with its caption, an optional reel (from the edited design via `Studio.Reel.resized`), then POST `-save` = a `studio_library_posts` row with `source = ai` (green "AI" badge on the library cards), its photo files, and the reel's files; with `doc` + `thumbs{platform: data URL}` each photo file gets its own design project at its size (`designFile()`, as the post page's "Edit design" makes; "Edited design" on the post page, the thumb on the library card). The post page's reel also uses an edited file's design (Instagram's or Facebook's first). "Schedule it" opens the post page at `#schedule`. Facebook captions (2026-12-09, the user: posts came out with no line breaks, no emoji, sentences running together into links): `RULES[facebook]` asks for the hook with an emoji, one or two sentences per line with an empty line between thoughts, emoji markers on points (3 to 6 emoji), hashtags on the last line; `StudioText::caption` asks the same in short; both pass `StudioPostMaker::spaced()` (a space after a sentence end glued to the next sentence, "paghahanda.Ngayon" → "paghahanda. Ngayon"; addresses and marks like U.S. untouched). The run-together lines themselves came from the Facebook extension (see Extension posts, 1.4.1). Since 2026-12-14 (the user: "the #3 design part should be the editor of design not just a simple editor. it should be the same editor in Create & Edit"; "When write with ai, the generated should not be in the same field as the prompt"): step 3 is the whole Post designer over the page (`.mk-full`, fixed, z-index 1045: above the app's top bar and menu, below Bootstrap modals; `body.mk-designing`; a loading layer until `bridge.ready()`; Back to Pick / Try again / Skip when the frame loaded but did not start (4 s) or after 20 s) with its own top bar: "Back to Pick", the post title (renames the post), the size, the company (fixed: the captions are written for it), View, "Kept in your post", undo / redo, "Next: Words & captions"; no size list and no Export (step 5 lays it out for every size; the Sizes box says why). Bridge: `doc()` (`untouched: true` while it is a layout drawn from the words), `change(doc)` (`untouched` → `st.edit.doc = null` and the layout kept as `st.edit.template`), `rename`, `layouts()` / `layoutDoc(key)` / `template()` ("Layouts for this post" at the top of Templates, each drawn with the post's words; picking one is one Ctrl+Z from the design before; "Back to the layout as drawn" replaces the old "Undo all design changes"), `postPhoto()` / `setPhoto(m|null)` ("The post's photo" at the top of Photos; the maker swaps it in the design and calls `bridge.reload(doc)`), `back()`, `next()`, `ready()`; the designer adds `flush()` and `reload()`. The old card tools (layout select, photo buttons) are gone from the step. Every rewrite with AI (Pick's captions, Words & captions, the reel's own captions) is `aiBox()`: the prompt stays in its box (kept in the draft: `caps[i][p].how`, `edit.how[p]`, `reelHow[p]`), what the AI wrote comes back in its own editable box (`caps[i][p].result`, `edit.result[p]`, `reelResult[p]`), "Use this" puts it in (Pick: another choice, picked; Words: the caption, with undo; reel: the caption), "Write again" re-runs with the prompt as it is now, "Drop it" clears it.

**Reels** (2026-12-09, "add reels in the platform"; migration `2026_12_09_600000_add_reels_to_studio_library`: `studio_library_files.kind` = photo|reel): a post's 9:16 video made in the browser from its design (`studio-reel.js`, `Studio.Reel.open({doc, name, onSaved})`, on the post page's Reel card and the maker's last step). `scene()` draws each layer alone (`D.render` `{only: Set, noBg, dx, dy}`) and crops it by alpha; `plan()` brings the headline (and the panel round it) in first, then the rest in reading order by 2.6 s (settle / pop / rise / zoom / grow / fade), the background photo pushes in 1 → 1.06 (`cover()` zoom via `L.zoom` / `bg.zoom`); the parts put together match the still design (checked on all 84 fitting layouts). 6 / 8 / 10 / 15 s, music from the shared picker (see **Music** below; credits added to every reel caption), a library track looped with a fade out and started where it gets going (`Studio.Music.bestStart`), music written here played as written (`music.natural`: no loop, it ends on its own last chord; written again at the new length with the same seed when the length changes); volume and start-at sliders and a play-with-the-music button (`mixMusic` through an AudioContext while the preview restarts); Mediabunny H.264 + AAC 1080×1920 30 fps, uploaded with meta `{presetKey: story, attributions, coverMs}` (the frame where everything is in). One reel file per `StudioPostLibrary::reelPlatforms($brand)` (`config('studio.library.reels')` ∩ the company's platforms: Facebook Reels, Instagram Reels, YouTube Shorts, TikTok; John Tugare: Facebook and Instagram only), each with its own caption (YouTube / TikTok written by the AI in the maker, else `reelCaptions()` from the photo captions). Scheduling from the post page sends the reel with per-platform options: facebook `{as: reel}`, instagram `{shareToFeed: true}`, youtube `{title (first line without hashtags, ≤ 100), privacy: public, madeForKids: false}`, tiktok `{mode: inbox}` or `{mode: direct, privacy, consent}` (Music Usage Confirmation tick). `coverMs` becomes Instagram's `thumb_offset` (Facebook's `video_reels` takes none) (`StudioPlatform::coverOffset()`) and TikTok `video_cover_timestamp_ms`. Post page actions: `reel` (attach `{mediaId, captions}`), `removeReel`; duplicates copy the reel. The user reported "the reels did not post in fb" (2026-12-09). Two fixes: (1) the Schedule panel now ticks every connected reel account, where at first it left Facebook and Instagram unticked because the picture already goes there; (2) Facebook's Reel status check (`MetaPlatform::checkReel` + `reelErrors()`) fails the target at once, with Facebook's own words, when any phase has an `error` object or an `errors` list, or `publish_status` is error. Facebook writes e.g. `processing_phase.error.message` while `video_status` still says processing; only `errors` lists were read before, so such a Reel sat on Processing for 2 hours and then failed with no reason. The browser's MP4 meets Facebook's Reels spec: checked with ffprobe as H.264 High 4.0, 1080×1920, 30 fps fixed, a keyframe every 2 s, yuv420p, AAC-LC 48 kHz stereo 192 kb/s, moov first. Tests: `StudioPostMakerTest`, `StudioInstagramLoginTest::test_a_reel_made_from_a_design_gives_instagram_its_cover_frame`.

**Music** (2026-12-10, the user: "deep dive and add more music options"): one picker for the reel window and the video editor's Audio panel, `public/studio-app/js/studio-music.js` (`Studio.Music.picker(el, {dark, projectId, seconds(), sfx, mine, beats: 'buffer'|'save', onPick, onCredit})`, loaded before `studio-reel` / `studio-editor-ui` on make, post-item and editor), four tabs: **Made here** = `Studio.Beats`, music written in the browser (12 styles: lo-fi, pop, tropical, business, epic, hip hop, acoustic, dance, Pasko, calm, funk, playful; Web Audio on an OfflineAudioContext: synthesised drums, 808/saw/sub bass, FM electric piano, piano, plucks, marimba, bells, strings, Karplus-Strong guitar/ukulele, sleigh bells, vinyl crackle, a made-up reverb, a pumping bus; a seed picks key, progression, tune and tempo; `fit()` sets the tempo so the bars end exactly on a last chord before the video ends; each bar's notes are made at an `ctx.suspend()` just before it (made all at once a minute took 20 s, now 1.5 to 6 s); every style comes out at -15 dB RMS with the peaks rounded off softly; `buffer.beat = {style, seed, bpm, key}`; free, no credit, no Content ID; the editor saves it as AAC .m4a (Mediabunny, WAV fallback) with upload meta `beat`, which the server keeps (sanitised) with license "Made in the Studio (free, no credit)"); **Kevin MacLeod** = `App\Services\Studio\StudioIncompetech` (about 1,400 tracks, CC BY 4.0, monetisable; he publishes `pieces.json` for apps, read once a day into the cache compactly, a 30-day spare copy when his site does not answer; searched here: every word must be in the title/feel/genre/instruments/description, moods from `StudioMusic::MOODS` (his feels/genres/instruments), tempo `TEMPOS` by BPM, length; with no words, what suits a social video first (`GOOD` feels, Horror/Polka/Silent film/Stings last); ids are ISRCs; import downloads the MP3 from `incompetech.com` only, credit `StudioIncompetech::credit()` on one line; his music is pre-registered in YouTube Content ID, so the credit must stay in the description; his server is slow at times (9 MB took 12 s to 2 min), so `StudioMusic::store` allows 300 s and the picker says it is still downloading); **More free music** = Openverse through `StudioMusic::find` (moods as one word each, its words are AND-ed; lengths short/medium/long = its own buckets; `credit=none` asks `license=cc0,pdm` from Freesound, the only CC0 music there; sound effects in the editor; `?related=<id>` = "More like this" from `/v1/audio/{id}/related/`; `hasMore` paging up to page 12; an optional app token `STUDIO_OPENVERSE_CLIENT_ID/_SECRET` by client credentials, cached until 5 min before it runs out); **Your music** = the library's audio with upload, and a credit line on any track (`studio-media-action` action `credit`, audio only, at most 400 characters; license "Credit given"), for music downloaded from sites with no API (Audio Library at audiolibrary.com.co sends each track to its artist's site; YouTube's Audio Library; an Epidemic Sound subscription of the company's own: its API needs a paid partner plan, the free key is for prototypes only). Routes unchanged (`studio-music.search` takes `from=kevin|openverse`, `mood`, `length`, `tempo`, `credit`, `page`, `related`; `studio-music.import` takes `from=kevin` + `id`, or `openverseId`); the moods/lengths/tempos reach the page as `musicOptions` (`StudioBaseController::vendor()`); `routes.mediaAction` was added. Tests `tests/Feature/Studio/StudioMusicTest.php`.

**Instagram (no Page) connect** (2026-12-09, the user: "it goes to the IG asks me to select to login which account but then after i login ... it does not go back to axis"): `InstagramLoginPlatform::authorizeUrl` no longer sends `force_reauth=true` by default: forcing Instagram's own login screen loses the OAuth continuation and lands on the Instagram feed. Connect uses the account already signed in on instagram.com (sign in there first, then Connect: Instagram only asks to Allow). The "another Instagram account" link in Settings passes `fresh=1` (`freshLogin()` → `force_reauth=true`) for switching accounts. In Development mode the account must be an Instagram Tester (invite accepted) and the redirect URI must be in the Business login settings.

**Command & schedule**: `studio:run` (publish due, check processing, recover stuck, drop expired uploads) and `studio:run --ai` (pending AI jobs, then the Post library's waiting photos), each every minute, `withoutOverlapping(30)->runInBackground()`. `studio:run` also moves waiting best-time posts once a day (`StudioBestTime::repickDue()`, see "Best time (AI picks)").

**Exports** (2026-12-10, the user: "i don't see the posts i already exported in the studio editor. please have a module for that so that i can download it and schedule it individually"): Studio > Exports (`/studio-exports?project=`, `/studio-exports-data?brand=<id>|none&made=editor|design|reel|library&kind=video|image&state=new|scheduled|posted|problem&q=&project=&page=`; `routes/studio-exports.php`, `StudioExportsController`, `studio/exports.blade.php`, `studio-exports.js/.css`; sidebar "Exports" after Post library; `routes.exports` in `StudioBaseController::routes()`). Every ready `studio_media` with source `export` (video/image) of the admin, newest first (up to 2000 read, 36 a page, "Show more"). Where it was made: a Post library file (`studio_library_files.mediaId`) = reel / library; a design project = design (a video from one = reel); a video project = editor (a photo of it = "Video editor · photo"); no project = reel (video) or library (photo). Company: the project's, else the library post's, else its newest post's. State from its `studio_posts` (canceled ones ignored): scheduled (scheduled/publishing), posted (published/partial), problem (failed), new (none of those; drafts count as new); one icon per platform with its best status; "Older version" when the project has a newer export of the same kind. Cards: Schedule (`/studio-scheduler?media=&brand=`), Download (`studio-media-file&download=1`), and a menu: open the project / its Post library post, copy the music credit (`meta.attributions`), rename and delete (`studio-media-action`, Studio.ask / Studio.confirm; a file a scheduled post uses is refused). A click opens a window: the player, its facts, the music credit and "Where it went" (each post, its platforms with status, "Open post" links, errors, "Open in Scheduler" = `/studio-scheduler?post=`, which `showPost`s it). The editor's Export menu has "Exports of this project", the editor and designer finished windows "See it in Exports", the Create page an Exports button, "All exports" in the library chips and "All its exports" in an exported project's menu. Fixed with it: the Scheduler opened `?media=` synchronously, and the composer's picker read `kindFilter` before its `let` (since 2026-12-02), so it threw, the composer never opened and the rest of the page's handlers were never bound; `?media=` / `?post=` now open in a `setTimeout(0)`. Tests: `StudioExportsTest`.

**Media library** (2026-12-10, the user: "also add a media library feature so that i can delete videos and photos that are not used anymore"): Studio > Media library (`/studio-media-library`, `/studio-media-library-data?view=all|unused|used|trash&kind=&source=&sort=new|old|big&q=&page=`, POST `/studio-media-library-action` action=delete|restore|forever + ids[] (max 1000, throttle 60/min); `routes/studio-media-library.php`, `StudioMediaLibraryController`, `studio/media-library.blade.php`, `studio-media-library.js/.css`; sidebar "Media library" after Exports; `routes.mediaLibrary`; a "Manage files" button by the Create page's library search). Every ready `studio_media` of the admin (up to 3000 read, 60 a page), with stat tiles (files + bytes, not used + bytes you can free, recently deleted), view chips with counts, kind / source / sort / name search, ticks with a sticky bulk bar ("Select all" uses the `all` list the data call returns: [id, size] of every file in the view, locked ones left out) and a window with the player, its facts and "Where it is used". `App\Services\Studio\StudioMediaUses::forUser($uid)` maps mediaId → uses {type, label, url, needed, blocks}: project / design (`"mediaId"` / `"reelMediaId"` in the timeline JSON, `idsIn()`), a post on its way (scheduled/publishing; blocks), a draft, a post that can be retried (failed/partial), a Post library post (photoMediaId, or its reel file) (Meet's recordings and clips held files until Meet was removed on 2026-12-14; they are ordinary files now); not needed: the project's latest export (lastExportId), a posted post (the post stays up), a Post library photo file. "Not used" = no needed use. Delete moves files to "Recently deleted" (`delete_status = deleted`; updated_at is the deletion time); locked files (a blocking use) are skipped with the reason. Put back restores; Delete forever only takes deleted files. `StudioMediaTrash` (DAYS = 30): `keepReason()` keeps the bytes while a blocking use exists or another row that is not purged shares the path / thumbPath; `purge()` removes path + thumbPath and marks `meta.purgedAt` (timestamps off); `purgeOld()` runs from `studio:media-purge {--days=30} {--limit=500} {--dry-run}`, daily at 03:40 in Kernel. A deleted file is still served to its owner with `trash=1` (`StudioMediaController::file`) until it is purged; the Create page's own delete now also refuses blocking uses.

**Tests**: `tests/Feature/Studio/*` with `phpunit.studio.xml` (in-memory SQLite, `Storage::fake`, every platform/AI/Openverse faked). Run: `vendor/bin/phpunit -c phpunit.studio.xml`. The browser side was checked in headless Chrome against a mock server (record → MP4 → chunked upload; edit → export 1080×1920 H.264/AAC) during the build; that harness lived only in the build session's scratchpad.

### 10.9 Meet Module (removed)

Meet was removed on 2026-12-14 (the user: "Let's remove the meet feature since we already have meetly"); its meet_* tables were kept with their data. Its recordings stay in the Studio library as ordinary files (`studio_media.source = 'meet'`, shown as "Meeting"): listed, played, downloaded and deleted like any other file; nothing holds them any more.

### 10.10 Meetly Module (2026-12-07)

**Purpose**: Meetly (wehelpdigital/meetly) is a separate video-meeting SaaS with its own database. DS AXIS is its "mother": it holds the client registry, prices and takes payments for plans (Starter / Pro / Business, 1 or 12 months) and large-room hour packs (50 h for ₱399, valid 90 days, Pro/Business only), and tells Meetly what changed. Meetly calls AXIS at `/api/meetly/v1`; AXIS calls Meetly at `{MEETLY_APP_URL}/api/axis/v1/*`. Both directions are signed with one shared secret (Meetly `MOTHER_API_TOKEN` == AXIS `MEETLY_API_TOKEN`). Meetly never decides an amount or a status: AXIS computes amounts from Meetly > Settings and owns every payment's state. Paid payments land in `/ecom-orders` (store **"Meetly"**, order numbers `MLY-000123`).

**Signature** (`App\Services\Meetly\MeetlySignature`, the Streamr scheme with `X-Meetly-*` headers): `Authorization: Bearer {secret}`, `X-Meetly-Timestamp` (refused when more than 300 s off), `X-Meetly-Signature` = lowercase hex HMAC-SHA256(secret, "{ts}.{canonical}"), optional `X-Meetly-Request-Id`. The canonical string is the raw JSON body; for multipart, the `payload` form field; for GET/DELETE, `"{METHOD} {path}"` plus `"?{q}"` (top-level ksort, RFC 3986).

**Tables** (one migration, `2026_12_07_200000_create_meetly_tables.php`, every table behind `hasTable`): `meetly_clients` (ref unique, plan, planEndsAt, status active|suspended, statusReason, stats json, admin notes), `meetly_payments` (40-char token, item plan|hours, amount, status pending|review|paid|rejected|cancelled|expired, GCash proof/reference/referenceKey/sender, aiVerdict json, PayPal order/capture/payer, callback* mirror of the latest payment.updated, ecomOrderId), `meetly_settings` (key/value json), `meetly_events` (every event to Meetly: eventId `evt_<uuid>`, exact body, attempts, nextAttemptAt, attemptLog), `meetly_support_tickets` (number `MTL-000123`), `meetly_api_requests` (path and status only, 30 days). Models are `App\Models\Meetly*` (they extend `BaseModel`, with `delete_status` + `scopeActive()`).

**API** (`routes/api.php`, `App\Http\Middleware\MeetlyApiToken` + `throttle:240,1,meetly`, with the group's `throttle:api` excluded; route names `meetly-api.*`):
- `GET site`
- `POST clients` (upsert; status and notes are never changed by it)
- `POST checkouts`
- `GET checkouts/{token}`
- `POST checkouts/{token}/gcash` (multipart `proof` + `payload`)
- `POST checkouts/{token}/paypal`
- `POST checkouts/{token}/paypal/capture`
- `POST checkouts/{token}/cancel`
- `GET clients/{ref}/payments` (newest first, max 50)
- `POST support`

Responses are `{data: …}` on success and `{message, errors?}` on failure. The Payment object comes from `MeetlyPayments::view()`; its dates are ISO 8601 with +08:00.

**Services** (`app/Services/Meetly/`):
- `MeetlyPayments` handles the whole checkout:
  - Create: validates and prices from settings; 12 months costs `yearlyPrice`, or 12 × monthly when that is 0. A suspended client gets 403. Pending payments expire after 72 h.
  - GCash: a lock, then a duplicate-reference check (`MeetlyReceiptCheck::referenceUsed` across `meetly_payments`, `games_payments` and `as_orders`), then the proof is stored on the public disk at `meetly/payments/Y/m/`. The AI check follows: pass with auto-approve → paid, else review with a note.
  - PayPal: an order in PHP, with custom_id `meetly_payments:{id}` and invoice `MEETLY-{token}`. The approve link must be paypal.com, else 502. A completed capture of the right amount → paid, with reference = capture id. PayPal holding the money or a wrong amount → review.
  - Also `cancel` (pending only, idempotent), admin `approve` / `reject` / `recheck`, and `sweep`.
- `MeetlyReceiptCheck` is the twin of `GamesReceiptCheck` (same guide, `GamesReceiptAi`, `AniSensoAiClient`).
- `MeetlyPaypal` is the twin of `GamesPaypal`. Credentials come from `MEETLY_PAYPAL_*`, else the Games > Website company account.
- `MeetlyCallbacks` sends signed `POST /api/axis/v1/events`: payment.updated (on paid/rejected/review), client.plan, client.status, client.hours.
  - Every event is a row first.
  - Events triggered by Meetly's own requests go out after the response; admin actions send them at once.
  - Retries at 1, 5, 30, 120, 720 min, then `failed`. A retry keeps the same id. Resend creates a new event.
- `MeetlyApp` makes signed `GET /health` and `GET /clients/{ref}` calls (Test connection, live usage).
- `MeetlyClients`, `MeetlySettings` (plans, hour pack, GCash, AI, PayPal on/off, support email), `MeetlyEcomOrderLogger` (query-builder inserts; the "Meetly" store row is made if missing), `MeetlyBadges`, `MeetlyApiLog`, `MeetlyTime`.

**Pages** (`App\Http\Controllers\Meetly\*`, all `->middleware('auth')`, in `routes/meetly.php`, which is required from `routes/web.php` before the catch-all). URLs start with `/saas-meetly`, never `/meetly`, because Meet's sidebar matches `meet*`. They use single segments, with ids after `?`:
- `/saas-meetly` (dashboard)
- `/saas-meetly-clients` (+ `-data` Yajra), `/saas-meetly-client?ref=` (+ `-live`, POST `-action` plan/suspend/activate/hours/notes)
- `/saas-meetly-payments`, `/saas-meetly-payment?id=` (+ `-proof`, POST `-approve`, `-reject`, `-recheck`, `-resend`), POST `/saas-meetly-event-retry`
- `/saas-meetly-settings` (+ POST `-plans`, `-pay`, `-test`)
- `/saas-meetly-support`, `/saas-meetly-ticket?id=` (+ POST `-save`)

Views are in `resources/views/meetly/` (styles scoped under `#ml`). The sidebar has a "Meetly" entry with review and support badges.

**Command & schedule**: `meetly:run` runs every minute (`withoutOverlapping(10)`). It expires pending checkouts past 72 h, follows up PayPal orders nobody came back from, and delivers due event retries.

**Config & env**: `config/meetly.php` holds the plan defaults, the hour pack, the expiry and retry schedule, and the support categories. Env keys:
- `MEETLY_API_TOKEN` (empty → the API answers 503 and no event is sent)
- `MEETLY_APP_URL`
- optional `MEETLY_STORE_NAME` (default `Meetly`, a permanent match key)
- optional `MEETLY_PAYPAL_CLIENT_ID` / `_SECRET` / `_MODE`

Secrets live only in the environment.

**Tests**: `tests/Feature/Meetly/*` with `phpunit.meetly.xml`. They run on in-memory SQLite with the real migration. Meetly (`meetly.test`), PayPal's sandbox and the AI (`api.anthropic.com`) are faked with one `Http::fake`, and stray requests are refused. `MeetlyTestCase` refuses to run on anything but SQLite in memory. Run: `vendor/bin/phpunit -c phpunit.meetly.xml`. Never run the default suite, migrations or tinker against `.env` (production).

### 10.11 Lead Finder Flows (2026-12-14; the Email Flow folded in 2026-12-15)

**Flows are the only way Lead Finder emails go out.** The old Email Flow page and its sequence sender are gone: each account's sequence became the flow "Email Flow" (source `email_flow`, migration `2026_12_14_160020`, see database-architect §2.5g). Sidebar Lead Finder: Dashboard, **Flows**, Find Leads, Leads, Batch Search, Templates, Inbox, Settings. GET `/outreach-flow` (`outreach.flow`) only redirects to `/outreach-ai-flows`.

**Purpose**: an "AI-powered if/else" for Lead Finder cold email. The admin draws a flow per account (`usersId`): Start → Send email (template / written here / AI-written; follow-ups thread as "Re:") → Wait (minutes/hours/days, weekdays only) → Wait for a reply (Replied / No reply after X) → AI decision (an instruction + named choices + always "Anything else") → AI reply (instruction + facts; waits for the admin's OK unless the step says "send on its own", then a random human-like delay) → Notify me / mark the lead → End / Go to. Lives in `app/Modules/OutreachEngine` (module routes, `outreach::` views).

**Pages** (`AiFlowsController`, sidebar Lead Finder > Flows): `/outreach-ai-flows` = the Flows page: the sending card (automatic sending switch with a confirm modal, sent today / cap, slow start, hours, next email, reason badge, link to Settings), the setup list, the flows table (On/Off, AI, "From Email Flow", "No new leads" badges), the pipeline (Find → their email → the Reoon check with the held-back modal and pauses → Ready → In a flow / Emails sent / Waiting for you → Replied + no reply / bounced / unsubscribed), the spam check (test inboxes; sends Email 1 of the ON flow) and the latest activity; its sending / pipeline / spam-check / activity data come from `FlowController` (`/outreach-flow-data`, `-sending`, `-seeds-save`, `-spamcheck-start`, `-spamcheck-status`), polled every 15 s. `/outreach-ai-flow-edit?id=` (builder + flow settings + per-step numbers + leads table with a timeline modal; Start has "Let new leads in"; a template Send step has "Edit this template", a TinyMCE modal over the step editor saving through `-template` / `-template-save`), `/outreach-ai-flow-review` (tabs: Replies to approve (edit / Send / Don't send / Write again), Needs you (pick a path / Try again / Stop), For you (notices)). JSON endpoints: `-data`, `-create`, `-get`, `-save` (409 `needsConfirm` when leads sit on removed steps), `-check`, `-switch`, `-delete`, `-try` (throttle 20/min), `-runs`, `-timeline`, `-run-action`, `-review-data`, `-draft-action`, `-notices-seen`.

**Engine** (`Services/Flows/*`): `FlowGraph` (parse, number, validate the JSON), `FlowEngine` (enrol + advance runs, `onInbound()` from `InboundProcessor`), `FlowSender` (sends ready drafts through the normal sender), `FlowAi` (decision / reply / email writer on `LlmService`, no temperature), `FlowThread` (Re: subject, In-Reply-To), `FlowText` (merge fields, opt-out words), `FlowStarters` (templates "Cold email + AI replies", "Follow-ups only", "From my templates", blank), `FlowStats`, `EmailFlowConversion` (the one-time move of the old Email Flow). Commands: `outreach:flows` (every minute, creates drafts, never sends) and `outreach:process-queue` (sends ONE ready flow draft per run, inside sending hours, daily cap, slow start; nothing when no flow is on). `OutreachDecisionService` keeps only `evaluateWindow()`, `sequence()` (switched-on templates in send order, used by the starter), `sentToday()`, `requiresVerifiedEmail()`.

**Templates in flows**: a template switched off in Templates is skipped where a flow sends it as a follow-up (an event "Skipped"), and stops new leads when it is the flow's Email 1. The Templates page is the library of saved emails.

**Reports tab** (2026-12-15, the user: "for the flows have another tab to have better reporting with graphics to make it easier for the results so far to see"; LinkedIn > Flows and Studio > Flows got the same tab): the Flows page has two tabs, Flows (everything that was on the page, the default) and Reports (`/outreach-ai-flows?tab=reports` opens it; `AiFlowsController::index` passes `tab`; switching rewrites `?tab=` with `history.replaceState`; the Flows tab's 15 s polling skips while Reports shows, and reloads when Flows is shown again). Modals stay outside the tabs. The page loads `build/libs/apexcharts` and `public/axis-charts/axis-charts.js/.css`; the report is fetched only the first time Reports opens (again after 60 s). Files: `Services/Flows/FlowReport.php` (all the numbers), `AiFlowsController::reportData`, views `partials/_flow-reports` (the header card: range 7 / 30 / 90 / All + the flow picker + 7 tiles; then the cards in sections) and `partials/_flow-reports-js` (included after the page script). One JSON endpoint: GET `/outreach-ai-flows-report?range=7|30|90|all&flowId=` (`outreach.aiflows.report`, module routes; a bad range or flowId → 422, a flow not this account's → 404 and the page goes back to all flows, an error → 500 "Could not load the report." and a log line). It shows: tiles (emails sent + to how many businesses, delivered, replies + reply rate, bounces + bounce rate, unsubscribes + rate, in flows now + need you, emails checked safe + rate; sparklines on sent, replies, bounces, unsubscribes); **Over time**: emails sent by day with the daily limit as a dashed line (all flows only: the limit is the account's), replies (own chart), bounces + unsubscribes (stacked), spam check results per test (in the inbox / in spam / not found / could not check, status colours with icons and words; account-wide, so "For all flows" when a flow is picked); **How far they got**: stages found → has an email → checked safe → in a flow → Email 1 sent → a follow-up sent → replied (bars in one hue, "n · % of the first"; for one flow the leads that went into it, from "Went into this flow"), the email check (Reoon) results (safe / catch-all / role address / unknown / invalid / other risky), each email step (sent; replies and bounces; all flows group by position: Email 1, Follow-up N, AI answers to replies, Other emails; one flow by its own steps); **Side by side**: reply rate by flow, by kind of business and by place (meter lists, highest first, top 10 + "(N more not shown)"); **When businesses answer**: first replies by hour (Manila). Every card has "Show as table" and a "No results yet" empty state with a hint; the account with nothing shows a notice above the tiles. Horizontal bars put the figure at the tip with a one-series stacked chart and `plotOptions.bar.dataLabels.total`; value axes from `scale()` (0 to 2-5 round steps, room for the tip label); charts are drawn with `redrawOnWindowResize/ParentResize: false` and redrawn by the tab when its width changes (window resize, sidebar toggle, a resize while hidden; a `ResizeObserver` + `state.drawnWidth`), so no chart redraws at width 0 in a hidden tab or table view. Test `LeadFinderFlowReportTest` (7: the numbers for a seeded mixed account, 7 days and All, one flow, another account's data, an empty account, weekly buckets past 90 days, bad filters + guests + the tab on the page).

**Tests** (`vendor/bin/phpunit -c phpunit.outreach.xml`, AI and mail faked): `LeadFinderAiFlowTest` (flows), `LeadFinderEmailFlowTest` (the email process through flows: Email 1, follow-ups in the thread, cap, slow start, unsubscribe, do-not-email, replies, statuses set by hand, switched-off templates, the Flows page endpoints, the spam check, template editing), `LeadFinderEmailFlowMoveTest` (the move on production-like data, then weeks of the real crons).

### 10.12 Shared flow builder component (`public/ai-flow/`)

`public/ai-flow/ai-flow-builder.js` + `.css`: a reusable visual flow editor (vertical tree, "+" between steps, branch columns side by side, step editor drawer, undo/redo, zoom/fit/pan, Ctrl+S, problems bar, Bootstrap-styled confirm modal). Plain JS, no dependencies, no module-specific code: the page passes the step kinds. **The full API and the flow JSON are documented at the top of the JS file**; read that before using it.

```js
var b = AiFlowBuilder.create(el, {
  kinds: { start: {label, icon, color, fixed: true, addable: false, single: true, fields: [...]},
           send:  {label, group, hint, title(d), summary(d), fields: [...], validate(d), actions: [...]},
           wait_reply: {..., branches: [{key:'replied', label:'Replied'}, {key:'no_reply', label:'No reply'}], continueBranch: 'no_reply'},
           end: {..., terminal: true} },
  flow: {version: 1, steps: [{id:'s1', kind:'start', data:{}}, ...]},
  stats: {nodes: {s2: {text: '12 passed', branches: {replied: 4}}}},
  validate: flow => Promise<{errors:[{nodeId,message}], warnings:[...]}>,
  onSave:   flow => Promise (resolve true = saved)
});
b.getFlow(); b.setFlow(flow, {keepHistory: true}); b.setStats(s); b.isDirty(); b.confirm({title, text, choices});
```

Flow JSON v1: `{"version":1,"steps":[{id, kind, data, branches?:[{key, label, steps:[...]}]}]}`. A branching or terminal step is always last in its lane; an empty lane end means "leaves the flow"; steps are numbered top to bottom, each branch fully before the next. Field types: text, textarea (insertTokens), number, select, multiselect, checkbox, radio, node (pick a step), list (sub-fields, stable `keyField`), note. The server must validate the JSON itself (see `FlowGraph` for Lead Finder's version). Used by Lead Finder (`ai-flow-edit.blade.php` is a full worked example of `kinds`).

---

## 11. Quick Reference Checklist

When creating a new feature, verify:

- [ ] Model extends `BaseModel`
- [ ] Model has `delete_status` in `$fillable` with default `'active'`
- [ ] Model has `scopeActive()` and `scopeForUser()` methods
- [ ] Controller checks user ownership before modify/delete
- [ ] Controller returns JSON for AJAX with `success` boolean
- [ ] View extends `layouts.master`
- [ ] View includes breadcrumb component
- [ ] View uses Toastr for notifications
- [ ] JavaScript uses CSRF token in AJAX calls
- [ ] Routes use `->middleware('auth')`
- [ ] Migration uses camelCase columns, snake_case table name
- [ ] Soft delete uses `delete_status` enum column

---

## 12. Common CSS Classes (Skote/Bootstrap 5)

```css
/* Cards */
.card, .card-body, .card-title, .card-title-desc

/* Buttons */
.btn-primary, .btn-success, .btn-danger, .btn-secondary
.btn-outline-* variants
.btn-sm for small buttons

/* Tables */
.table, .table-bordered, .table-striped, .table-responsive
.table-light (for header)
.align-middle, .table-nowrap

/* Badges */
.badge.bg-success, .badge.bg-danger, .badge.bg-info, .badge.bg-warning

/* Modals */
.modal.fade, .modal-dialog.modal-dialog-centered, .modal-content
.modal-header, .modal-body, .modal-footer

/* Alerts */
.alert.alert-success.alert-dismissible.fade.show
.alert.alert-danger

/* Forms */
.form-control, .form-select, .form-label, .form-check
.is-invalid, .invalid-feedback (validation)

/* Icons (BoxIcons) */
.bx.bx-* (e.g., bx-plus, bx-edit, bx-trash, bx-check-circle)
```

---

## 13. Related Skills & Agent Harmony

### 13.1 Skill Ecosystem

This skill is part of the DS AXIS architect skill system:

| Skill | Purpose | When to Reference |
|-------|---------|-------------------|
| **codebase-architect** (this) | System structure, patterns | WHERE to create files, HOW to structure |
| **database-architect** | Database schema, relationships | WHAT data exists, data types |
| **logic-architect** | Business logic, data flows | HOW logic executes, API integrations |
| **ds-axis-agent-harmony** | Agent collaboration rules | Multi-agent development |
| **pact-skills-updater** | Keep skills synchronized | After changes |

### 13.2 Cross-References

- For database schemas → See `database-architect.md`
- For business logic → See `logic-architect.md`
- For agent workflows → See `ds-axis-agent-harmony.md`

---

*This document should be consulted before implementing any new feature to ensure consistency with the established DS AXIS codebase architecture. For multi-agent development, also reference `ds-axis-agent-harmony.md`.*
