<?php

namespace App\Http\Controllers\Linkedin;

use App\Http\Controllers\Controller;
use App\Models\LinkedinSetting;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * What the LinkedIn pages share (Dashboard, Campaigns, Prospects, Messages,
 * Posts, Comments, Settings): the "not installed yet" guard, the admin's own
 * settings row, and JSON answers in the admin's {success, message, data}
 * shape. Everything here is the signed-in admin's own data (usersId).
 */
abstract class LinkedinController extends Controller
{
    protected function installed(): bool
    {
        try {
            return Schema::hasTable('linkedin_settings') && Schema::hasTable('linkedin_agent_tasks');
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function notInstalled(string $page)
    {
        return response()->view('linkedin.not-installed', ['page' => $page]);
    }

    protected function userId(): int
    {
        return (int) Auth::id();
    }

    protected function settings(): LinkedinSetting
    {
        return LinkedinSetting::forAdmin($this->userId());
    }

    protected function json($data = null, string $message = '', int $status = 200)
    {
        return response()->json(['success' => $status < 400, 'message' => $message, 'data' => $data], $status);
    }

    protected function fail(string $message, int $status = 422, $data = null)
    {
        return response()->json(['success' => false, 'message' => $message, 'data' => $data], $status);
    }

    /** The first validation error, as a JSON failure. */
    protected function invalid($validator)
    {
        return $this->fail((string) $validator->errors()->first(), 422, ['errors' => $validator->errors()]);
    }
}
