<?php

namespace App\Http\Controllers;

use App\Support\ModuleAccess;

/** /no-access: what a sub account sees when no module is ticked for it (2027-01-02, config/modules.php). */
class ModuleAccessController extends Controller
{
    public function noAccess()
    {
        $home = ModuleAccess::homeUrl();
        if ($home) {
            return redirect()->to($home);
        }

        return view('errors.module-gate', [
            'nothing' => true,
            'home' => null,
            'message' => 'No part of DS AXIS is ticked for your account yet. Ask an admin to tick what you work on (Admin Users > Edit).',
        ]);
    }
}
