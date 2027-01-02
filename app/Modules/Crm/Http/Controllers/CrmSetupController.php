<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmContactTag;
use App\Modules\Crm\Models\CrmField;
use App\Modules\Crm\Models\CrmTag;
use App\Modules\Crm\Services\Crm;
use App\Modules\Crm\Services\CrmCollector;
use App\Modules\Crm\Services\CrmFlows;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * CRM > Fields & tags and CRM > Settings (2027-01-02): the custom fields every contact has
 * ({key} in emails), the tags, and what Lead Finder brings into the CRM by itself.
 */
class CrmSetupController extends Controller
{
    /** Merge field words the custom fields may not take (the standard ones and the flows' own). */
    public const RESERVED = ['first_name', 'last_name', 'name', 'email', 'business_name', 'job_title', 'phone', 'website', 'town', 'province', 'country',
        'category', 'address', 'site_link', 'unsubscribe_link', 'unsubscribe_url'];

    private function json(bool $ok, string $message, array $data = [], int $code = 200)
    {
        return response()->json(['success' => $ok, 'message' => $message, 'data' => $data], $ok ? $code : ($code === 200 ? 422 : $code));
    }

    // ==================== fields & tags ====================

    public function fields()
    {
        if (! Crm::installed()) {
            return view('crm::pending');
        }
        Crm::leadTag();
        $used = CrmContactTag::query()->join('crm_contacts', 'crm_contacts.id', '=', 'crm_contact_tags.contactId')
            ->where('crm_contacts.delete_status', 'active')->selectRaw('tagId, COUNT(*) n')->groupBy('tagId')->pluck('n', 'tagId');

        return view('crm::setup.fields', [
            'fields' => Crm::fields()->map(fn ($f) => ['id' => $f->id, 'key' => $f->fieldKey, 'label' => $f->label, 'type' => $f->type,
                'options' => (array) ($f->options ?? []), 'help' => $f->help])->values(),
            'types' => CrmField::TYPES,
            'tags' => CrmTag::active()->orderBy('tagOrder')->orderBy('name')->get()->map(fn ($t) => ['id' => $t->id, 'name' => $t->name,
                'color' => $t->color ?: '#556ee6', 'key' => $t->tagKey, 'count' => (int) ($used[$t->id] ?? 0),
                'url' => route('crm.contacts', ['tag' => $t->id])])->values(),
            'colors' => CrmTag::COLORS,
        ]);
    }

    /** The key a label becomes: "Company size" -> company_size (letters and _ only, 40 at most). */
    public static function keyOf(string $label): string
    {
        $k = strtolower(\Illuminate\Support\Str::ascii($label));
        $k = trim(preg_replace('/[^a-z]+/', '_', $k), '_');

        return substr($k !== '' ? $k : 'field', 0, 40);
    }

    public function fieldSave(Request $request)
    {
        $label = trim(preg_replace('/\s+/u', ' ', (string) $request->input('label', '')));
        if ($label === '' || mb_strlen($label) > 80) {
            return $this->json(false, 'Name the field (80 characters at most).');
        }
        $type = (string) $request->input('type', 'text');
        if (! isset(CrmField::TYPES[$type])) {
            return $this->json(false, 'Pick the kind of field.');
        }
        $options = [];
        if ($type === 'select') {
            $raw = $request->input('options', '');
            $list = is_array($raw) ? $raw : preg_split('/\r\n|\r|\n/', (string) $raw);
            $options = array_values(array_unique(array_filter(array_map(fn ($o) => mb_substr(trim((string) $o), 0, 100), $list), fn ($o) => $o !== '')));
            if (count($options) < 2) {
                return $this->json(false, 'Give at least two choices, one a line.');
            }
            $options = array_slice($options, 0, 100);
        }
        $help = mb_substr(trim((string) $request->input('help', '')), 0, 255) ?: null;

        $field = (int) $request->input('id') > 0 ? CrmField::active()->find((int) $request->input('id')) : null;
        if ((int) $request->input('id') > 0 && ! $field) {
            return $this->json(false, 'That field was not found.', [], 404);
        }
        if ($field) {
            // the key stays: emails and flows use {key}
            $field->update(['label' => $label, 'type' => $type, 'options' => $type === 'select' ? $options : null, 'help' => $help]);

            return $this->json(true, 'Saved "' . $label . '".', ['id' => $field->id]);
        }

        $base = self::keyOf((string) ($request->input('key') ?: $label));
        $key = $base;
        $n = 2;
        while (in_array($key, self::RESERVED, true) || CrmField::where('fieldKey', $key)->exists()) {
            $key = substr($base, 0, 36) . '_' . self::suffix($n++);
        }
        $field = CrmField::create(['fieldKey' => $key, 'label' => $label, 'type' => $type, 'options' => $type === 'select' ? $options : null, 'help' => $help,
            'fieldOrder' => (int) CrmField::max('fieldOrder') + 1, 'createdBy' => Auth::id(), 'delete_status' => 'active']);

        return $this->json(true, 'Added "' . $label . '". In emails it is {' . $key . '}.', ['id' => $field->id, 'key' => $key]);
    }

    /** 2 -> b, 3 -> c ... (keys are letters only). */
    private static function suffix(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $n--;
            $s = chr(97 + ($n % 26)) . $s;
            $n = intdiv($n, 26);
        }

        return $s;
    }

    public function fieldDelete(Request $request)
    {
        $field = CrmField::active()->find((int) $request->input('id'));
        if (! $field) {
            return $this->json(false, 'That field was not found.', [], 404);
        }
        // the values stay in the contacts (a field made again with the same key shows them again)
        $field->update(['delete_status' => 'deleted', 'fieldKey' => substr($field->fieldKey, 0, 30) . '_del' . $field->id]);

        return $this->json(true, 'Deleted "' . $field->label . '".');
    }

    public function fieldMove(Request $request)
    {
        $ids = array_values(array_filter(array_map('intval', (array) $request->input('order', []))));
        foreach ($ids as $i => $id) {
            CrmField::where('id', $id)->update(['fieldOrder' => $i + 1]);
        }

        return $this->json(true, 'Order saved.');
    }

    public function tagSave(Request $request)
    {
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $request->input('name', ''))), 0, 60);
        if ($name === '') {
            return $this->json(false, 'Name the tag.');
        }
        $color = (string) $request->input('color', '');
        if (! preg_match('/^#[0-9a-f]{6}$/i', $color)) {
            $color = CrmTag::COLORS[CrmTag::count() % count(CrmTag::COLORS)];
        }
        $tag = (int) $request->input('id') > 0 ? CrmTag::active()->find((int) $request->input('id')) : null;
        if ((int) $request->input('id') > 0 && ! $tag) {
            return $this->json(false, 'That tag was not found.', [], 404);
        }
        $twin = CrmTag::active()->where('name', $name)->when($tag, fn ($q) => $q->where('id', '!=', $tag->id))->first();
        if ($twin) {
            return $this->json(false, 'There is a tag "' . $name . '" already.');
        }
        if ($tag) {
            $tag->update(['name' => $name, 'color' => $color]);
        } else {
            $tag = CrmTag::create(['name' => $name, 'color' => $color, 'tagOrder' => (int) CrmTag::max('tagOrder') + 1, 'createdBy' => Auth::id(), 'delete_status' => 'active']);
        }

        return $this->json(true, 'Saved the tag "' . $name . '".', ['tag' => ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color]]);
    }

    public function tagDelete(Request $request)
    {
        $tag = CrmTag::active()->find((int) $request->input('id'));
        if (! $tag) {
            return $this->json(false, 'That tag was not found.', [], 404);
        }
        if ($tag->tagKey === CrmTag::LEAD) {
            return $this->json(false, 'The tag "' . $tag->name . '" is the one Lead Finder gives its people; rename it, or switch it off in Settings.');
        }
        $n = CrmContactTag::where('tagId', $tag->id)->count();
        CrmContactTag::where('tagId', $tag->id)->delete();
        $tag->update(['delete_status' => 'deleted']);

        return $this->json(true, 'Deleted the tag "' . $tag->name . '"' . ($n ? ' (taken off ' . $n . ' ' . ($n === 1 ? 'contact' : 'contacts') . ')' : '') . '.');
    }

    // ==================== settings ====================

    public function settings()
    {
        if (! Crm::installed()) {
            return view('crm::pending');
        }
        $bySource = CrmContact::active()->selectRaw('source, COUNT(*) n')->groupBy('source')->pluck('n', 'source');

        return view('crm::setup.settings', [
            's' => Crm::settings(),
            'companies' => Crm::companies(),
            'lastRun' => Crm::state('lastRun'),
            'bySource' => $bySource,
            'sources' => CrmContact::SOURCES,
            'leadFinder' => CrmCollector::leadFinderThere(),
            'flows' => collect(Crm::companies())->map(fn ($c, $k) => ['name' => $c['name'], 'color' => $c['color'],
                'url' => route(CrmFlows::routes(CrmFlows::audienceOf($k)) . '-flows')])->values(),
        ]);
    }

    public function settingsSave(Request $request)
    {
        $in = [];
        foreach (['collect', 'collectReplied', 'collectOpened', 'collectDelivered', 'collectChecked', 'collectStopped', 'tagLead'] as $flag) {
            $in[$flag] = $request->boolean($flag);
        }
        $days = (int) $request->input('deliveredDays', 3);
        if ($days < 1 || $days > 30) {
            return $this->json(false, 'The days to wait for a bounce are 1 to 30.');
        }
        $in['deliveredDays'] = $days;
        $main = (string) $request->input('noCompanyBusiness', '');
        $in['noCompanyBusiness'] = Crm::company($main) ? $main : '';

        Crm::saveSettings($in);

        return $this->json(true, 'Settings saved. The next look at Lead Finder (every 5 minutes) uses them.', ['settings' => Crm::settings()]);
    }

    /** Looks at Lead Finder now (20 seconds at most), instead of waiting for the next 5 minutes. */
    public function collectNow()
    {
        if (! CrmCollector::leadFinderThere()) {
            return $this->json(false, 'Lead Finder\'s tables are not there yet.');
        }
        if (! Crm::settings()['collect']) {
            return $this->json(false, 'Bringing people in from Lead Finder is switched off (the first switch above).');
        }
        $r = (new CrmCollector())->run(20);

        return $this->json(true, 'Looked at ' . number_format($r['looked']) . ' addresses: ' . $r['added'] . ' new ' . ($r['added'] === 1 ? 'contact' : 'contacts') . ', '
            . $r['updated'] . ' brought up to date.' . ($r['done'] ? '' : ' There is more: the rest comes in the next minutes by itself.'), $r);
    }
}
