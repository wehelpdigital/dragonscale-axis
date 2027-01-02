<?php

namespace App\Modules\VetDentistry\Http\Controllers\Support;

use App\Modules\VetDentistry\Models\VdSupportPrompt;
use App\Modules\VetDentistry\Services\Support\SupportAi;
use App\Modules\VetDentistry\Services\Support\SupportLookups;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Email support > Teach the AI: what the AI reads before every draft (every switched-on entry, in
 * order): the one "About us and our tone" entry, then when-it-applies / what-to-look-up / what-to-do /
 * never entries.
 */
class SupportPromptsController extends SupportBaseController
{
    public function index()
    {
        return view('vd::support.prompts', $this->top('prompts') + [
            'tools' => SupportLookups::TOOLS,
            'aiReady' => $this->installed() && SupportAi::available(),
            'urls' => ['data' => route('vd-support.prompts-data'), 'save' => route('vd-support.prompts-save'), 'delete' => route('vd-support.prompts-delete'),
                'order' => route('vd-support.prompts-order')],
        ]);
    }

    public function data()
    {
        if (! $this->installed()) {
            return $this->fail('Email support is not installed yet (php artisan migrate).', 503);
        }
        $this->ensureAbout();

        return $this->ok('', [
            'items' => VdSupportPrompt::active()->orderByRaw("case when kind = 'about' then 0 else 1 end")->orderBy('promptOrder')->orderBy('id')->get()->map(fn ($p) => [
                'id' => $p->id, 'kind' => $p->kind, 'title' => $p->title, 'whenText' => (string) $p->whenText, 'lookText' => (string) $p->lookText,
                'doText' => (string) $p->doText, 'avoidText' => (string) $p->avoidText, 'isOn' => (bool) $p->isOn,
            ])->values(),
            'preview' => SupportAi::prompts(),
        ]);
    }

    public function save(Request $request)
    {
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer', 'title' => 'required|string|max:160', 'whenText' => 'nullable|string|max:4000', 'lookText' => 'nullable|string|max:4000',
            'doText' => 'nullable|string|max:8000', 'avoidText' => 'nullable|string|max:4000', 'isOn' => 'nullable|boolean',
        ], [
            'title.required' => 'Give it a short title, e.g. "The customer cannot log in".', 'title.max' => 'The title is too long (160 letters at most).',
            '*.max' => 'That is too long: keep each box shorter.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $values = ['title' => trim((string) $request->input('title'))];
        foreach (['whenText', 'lookText', 'doText', 'avoidText'] as $k) {
            $values[$k] = trim((string) $request->input($k, '')) ?: null;
        }
        if ($request->has('isOn')) {
            $values['isOn'] = $request->boolean('isOn');
        }
        $values['updatedBy'] = Auth::id();
        if (trim(($values['whenText'] ?? '') . ($values['lookText'] ?? '') . ($values['doText'] ?? '') . ($values['avoidText'] ?? '')) === '') {
            return $this->fail('Write at least what to do.');
        }
        if ($request->filled('id')) {
            $p = VdSupportPrompt::active()->find((int) $request->input('id'));
            if (! $p) {
                return $this->fail('That entry was not found.', 404);
            }
            $p->update($values);
        } else {
            $p = VdSupportPrompt::create($values + ['kind' => 'rule', 'isOn' => $values['isOn'] ?? true,
                'promptOrder' => (int) VdSupportPrompt::active()->max('promptOrder') + 1, 'createdBy' => Auth::id(), 'delete_status' => 'active']);
        }

        return $this->ok($p->isOn ? 'Saved. The AI reads it before every draft.' : 'Saved (switched off: the AI does not read it).', ['id' => $p->id]);
    }

    public function destroy(Request $request)
    {
        $p = VdSupportPrompt::active()->find((int) $request->input('id'));
        if (! $p) {
            return $this->fail('That entry was not found.', 404);
        }
        if ($p->kind === 'about') {
            return $this->fail('"About us and our tone" stays: change its words instead.');
        }
        $p->update(['delete_status' => 'deleted', 'updatedBy' => Auth::id()]);

        return $this->ok('Deleted.');
    }

    public function order(Request $request)
    {
        $ids = array_values(array_filter(array_map('intval', (array) $request->input('ids', []))));
        foreach ($ids as $i => $id) {
            VdSupportPrompt::active()->where('kind', 'rule')->whereKey($id)->update(['promptOrder' => $i + 1]);
        }

        return $this->ok('Order saved.');
    }

    private function ensureAbout(): void
    {
        if (! VdSupportPrompt::active()->where('kind', 'about')->exists()) {
            VdSupportPrompt::create(['kind' => 'about', 'title' => 'About us and our tone', 'doText' => 'Write warm, short, plain English.', 'isOn' => true,
                'promptOrder' => 0, 'createdBy' => Auth::id(), 'delete_status' => 'active']);
        }
    }
}
