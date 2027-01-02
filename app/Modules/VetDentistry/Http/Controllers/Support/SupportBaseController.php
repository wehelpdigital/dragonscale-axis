<?php

namespace App\Modules\VetDentistry\Http\Controllers\Support;

use App\Http\Controllers\Controller;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\Keap\KeapClient;
use App\Modules\VetDentistry\Services\Support\SupportCourse;
use App\Modules\VetDentistry\Services\Support\SupportTickets;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/** Email support's pages: the JSON answers ({success, message, data}) and what every page's top needs. */
abstract class SupportBaseController extends Controller
{
    protected function ok(string $message = '', array $data = []): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    protected function fail(string $message, int $status = 422, array $data = []): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => $data], $status);
    }

    protected function installed(): bool
    {
        return Schema::hasTable('vd_support_tickets') && Schema::hasTable('vd_support_settings');
    }

    /** The page tabs and the facts every Email support page shows. */
    protected function top(string $tab): array
    {
        $installed = $this->installed();

        return [
            'tab' => $tab,
            'installed' => $installed,
            'waiting' => $installed ? SupportTickets::waitingCount() : 0,
            'keapReady' => $installed && KeapClient::configured(),
            'courseSite' => $installed ? SupportCourse::site() : null,
            'courseMissing' => SupportCourse::missing(),
            'wpPage' => Route::has('vd-wordpress.index') ? route('vd-wordpress.index') : null,
        ];
    }

    protected function ticket($id): ?VdSupportTicket
    {
        return ctype_digit((string) $id) ? VdSupportTicket::active()->find((int) $id) : null;
    }
}
