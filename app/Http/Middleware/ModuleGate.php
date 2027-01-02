<?php

namespace App\Http\Middleware;

use App\Support\ModuleAccess;
use Closure;
use Illuminate\Http\Request;

/**
 * Sub accounts open only their modules (2027-01-02, config/modules.php, App\Support\ModuleAccess):
 * every other page is refused, deny by default. The home page sends them to their first module
 * (or to /no-access when nothing is ticked). Admin accounts and signed-out visitors pass.
 */
class ModuleGate
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || ! ModuleAccess::isSub($user) || ModuleAccess::pathAllowed($request, $user)) {
            return $next($request);
        }
        if ($request->isMethod('GET') && $request->is('/', 'dashboard', 'home', 'index')) {
            return redirect()->to(ModuleAccess::homeUrl($user) ?: url('/no-access'));
        }
        $message = 'Your account cannot open this part of DS AXIS. Ask an admin to tick it for you on Admin Users.';
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['success' => false, 'message' => $message], 403);
        }

        return response()->view('errors.module-gate', ['message' => $message, 'home' => ModuleAccess::homeUrl($user)], 403);
    }
}
