<?php

namespace App\Modules\VetDentistry\Http\Controllers\Support;

use App\Modules\VetDentistry\Models\VdSupportTemplate;
use App\Modules\VetDentistry\Services\Support\SupportMerge;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/** Email support > Templates: reply templates with merge fields. */
class SupportTemplatesController extends SupportBaseController
{
    public function index()
    {
        return view('vd::support.templates', $this->top('templates') + [
            'fields' => SupportMerge::fields(),
            'urls' => ['data' => route('vd-support.templates-data'), 'save' => route('vd-support.templates-save'), 'delete' => route('vd-support.templates-delete')],
        ]);
    }

    public function data()
    {
        if (! $this->installed()) {
            return $this->fail('Email support is not installed yet (php artisan migrate).', 503);
        }

        return $this->ok('', ['items' => VdSupportTemplate::active()->orderBy('templateOrder')->orderBy('name')->get()->map(fn ($t) => [
            'id' => $t->id, 'name' => $t->name, 'subject' => (string) $t->subject, 'body' => (string) $t->body, 'isOn' => (bool) $t->isOn,
            'order' => (int) $t->templateOrder, 'unknown' => SupportMerge::unknown($t->subject . ' ' . $t->body),
        ])->values()]);
    }

    public function save(Request $request)
    {
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer', 'name' => 'required|string|max:120', 'subject' => 'nullable|string|max:255', 'body' => 'required|string|max:20000',
            'isOn' => 'nullable|boolean', 'order' => 'nullable|integer|min:0|max:9999',
        ], [
            'name.required' => 'Give the template a name.', 'name.max' => 'The name is too long (120 letters at most).',
            'body.required' => 'Write the template\'s words.', 'body.max' => 'The template is too long.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $values = ['name' => trim((string) $request->input('name')), 'subject' => trim((string) $request->input('subject', '')) ?: null,
            'body' => (string) $request->input('body'), 'isOn' => $request->has('isOn') ? $request->boolean('isOn') : true,
            'templateOrder' => (int) $request->input('order', 0), 'updatedBy' => Auth::id()];
        if ($request->filled('id')) {
            $t = VdSupportTemplate::active()->find((int) $request->input('id'));
            if (! $t) {
                return $this->fail('That template was not found.', 404);
            }
            $t->update($values);
        } else {
            $t = VdSupportTemplate::create($values + ['createdBy' => Auth::id(), 'delete_status' => 'active']);
        }
        $unknown = SupportMerge::unknown($t->subject . ' ' . $t->body);

        return $this->ok($unknown ? 'Saved. DS AXIS does not know ' . implode(', ', $unknown) . ': they would be sent as written.' : 'Template saved.', ['id' => $t->id, 'unknown' => $unknown]);
    }

    public function destroy(Request $request)
    {
        $t = VdSupportTemplate::active()->find((int) $request->input('id'));
        if (! $t) {
            return $this->fail('That template was not found.', 404);
        }
        $t->update(['delete_status' => 'deleted', 'updatedBy' => Auth::id()]);

        return $this->ok('Template deleted.');
    }
}
