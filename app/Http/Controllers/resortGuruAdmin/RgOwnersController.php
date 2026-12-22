<?php

namespace App\Http\Controllers\resortGuruAdmin;

use App\Http\Controllers\Controller;
use App\Support\RgAccounts;
use App\Support\RgInsights;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * TouristGuidePh > Clients: the site's member accounts, read and changed on the site itself (App\Support\
 * RgAccounts, its /axis/api/accounts), because they live in its production database: the list, a client's
 * page, the account type (regular client by default, store owner, admin), status, name and phone, a new
 * password, and new accounts. Nothing here reads or writes the shared database's old rg_owners copy.
 */
class RgOwnersController extends Controller
{
    public function index(Request $request)
    {
        $filters = [
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 120),
            'role' => array_key_exists((string) $request->query('role'), RgAccounts::ROLES) ? (string) $request->query('role') : '',
            'status' => array_key_exists((string) $request->query('status'), RgAccounts::STATUSES) ? (string) $request->query('status') : '',
            'page' => max(1, (int) $request->query('page', 1)),
        ];
        $res = RgAccounts::list($filters + ['per' => 25]);

        return view('resortGuruAdmin.owners', [
            'filters' => $filters,
            'result' => $res['ok'] ? $res['data'] : null,
            'error' => $res['ok'] ? null : $res['error'],
            'site' => RgInsights::url(),
            'source' => RgInsights::source(),
            'canSwitch' => RgInsights::canSwitch(),
        ]);
    }

    public function create()
    {
        return view('resortGuruAdmin.owners-add', ['site' => RgInsights::url()]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:120',
            'email' => 'required|email|max:191',
            'phone' => 'nullable|string|max:32',
            'role' => 'required|in:' . implode(',', array_keys(RgAccounts::ROLES)),
            'password' => 'nullable|string|min:8|max:100',
        ], [
            'name.required' => 'Enter the client\'s name.',
            'email.required' => 'Enter the client\'s email.',
            'password.min' => 'A password needs at least 8 characters (or leave it empty to make one up).',
        ]);
        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $res = RgAccounts::create($validator->validated() + ['by' => Auth::user()?->name]);
        if (!$res['ok']) {
            $errors = !empty($res['errors']) ? collect($res['errors'])->map(fn ($m) => (array) $m)->all() : ['site' => [$res['error']]];
            return redirect()->back()->withErrors($errors)->withInput();
        }
        $account = $res['data']['account'];

        return redirect()->route('resort-guru-owners.show', ['id' => $account['id']])
            ->with('success', 'Client created as ' . (RgAccounts::ROLES[$account['role']] ?? 'a client') . '.')
            ->with('new_password', $res['data']['password'] ?? null)
            ->with('warning', $res['data']['message'] ?? null);
    }

    public function show(Request $request)
    {
        $id = (int) $request->query('id');
        $res = $id > 0 ? RgAccounts::get($id) : ['ok' => false, 'status' => 404, 'error' => 'No client was picked.'];

        return view('resortGuruAdmin.owners-show', [
            'id' => $id,
            'owner' => $res['ok'] ? $res['data']['account'] : null,
            'error' => $res['ok'] ? null : $res['error'],
            'site' => RgInsights::url(),
        ]);
    }

    public function update(Request $request)
    {
        $id = (int) $request->input('id');
        $validator = Validator::make($request->all(), [
            'id' => 'required|integer|min:1',
            'name' => 'required|string|max:120',
            'phone' => 'nullable|string|max:32',
            'status' => 'required|in:' . implode(',', array_keys(RgAccounts::STATUSES)),
        ], [
            'name.required' => 'Enter the client\'s name.',
        ]);
        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }
        $data = $validator->validated();
        unset($data['id']);
        $res = RgAccounts::update($id, $data + ['by' => Auth::user()?->name]);
        if (!$res['ok']) {
            return redirect()->back()->withErrors(['site' => [$res['error']]])->withInput();
        }

        return redirect()->route('resort-guru-owners.show', ['id' => $id])->with('success', 'Client updated on the site.');
    }

    /** The account type: traveler (regular client), business (store owner) or admin. */
    public function role(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|integer|min:1',
            'role' => 'required|in:' . implode(',', array_keys(RgAccounts::ROLES)),
            'hide_businesses' => 'nullable|boolean',
        ], [
            'role.required' => 'Pick an account type.',
            'role.in' => 'Pick Regular client, Store owner or Admin.',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }
        $res = RgAccounts::setRole((int) $request->input('id'), (string) $request->input('role'), $request->input('hide_businesses') === null ? true : $request->boolean('hide_businesses'), Auth::user()?->name);
        if (!$res['ok']) {
            return response()->json(['success' => false, 'message' => $res['error']], ($res['status'] ?? 0) === 422 ? 422 : 502);
        }
        $result = $res['data']['result'];
        $label = RgAccounts::ROLES[$result['to']] ?? $result['to'];
        $message = !$result['changed'] ? 'Already ' . $label . '. Nothing changed.' : 'Now ' . $label . '.';
        if ($result['hidden'] > 0) {
            $message .= ' ' . $result['hidden'] . ' ' . ($result['hidden'] === 1 ? 'business was' : 'businesses were') . ' hidden from the site.';
        }
        if ($result['shown'] > 0) {
            $message .= ' ' . $result['shown'] . ' ' . ($result['shown'] === 1 ? 'business is' : 'businesses are') . ' checked again and shown when it passes.';
        }

        return response()->json(['success' => true, 'message' => $message, 'data' => $res['data']['account']]);
    }

    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|integer|min:1',
            'password' => 'nullable|string|min:8|max:100',
        ], [
            'password.min' => 'A password needs at least 8 characters (or leave it empty to make one up).',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }
        $res = RgAccounts::setPassword((int) $request->input('id'), $request->input('password') ?: null, Auth::user()?->name);
        if (!$res['ok']) {
            return response()->json(['success' => false, 'message' => $res['error']], ($res['status'] ?? 0) === 422 ? 422 : 502);
        }

        return response()->json(['success' => true, 'message' => 'New password set.', 'temporary_password' => $res['data']['password']]);
    }
}
