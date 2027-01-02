<?php

namespace App\Modules\VetDentistry\Http\Controllers\Support;

use App\Modules\VetDentistry\Models\VdSupportAction;
use App\Modules\VetDentistry\Services\Keap\KeapClient;
use App\Modules\VetDentistry\Services\Support\SupportActions;
use App\Modules\VetDentistry\Services\Support\SupportCourse;
use App\Modules\VetDentistry\Services\WordPress\WpError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Email support > Course access: an email -> the course site's account (last login, Keap tags, each
 * course with access, progress and the tags it needs) and, behind a confirm window, "Give access":
 * apply the course's Keap tags then ask the course site to read the tags again (preferred: Keap stays
 * the one place access comes from), or enrol directly. Also used from a ticket (ticketId: the ticket's timeline).
 */
class SupportAccessController extends SupportBaseController
{
    public function index(Request $request)
    {
        $email = strtolower(trim((string) $request->query('email', '')));

        return view('vd::support.access', $this->top('access') + [
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
            'urls' => ['lookup' => route('vd-support.access-lookup'), 'act' => route('vd-support.access-act'), 'keap' => route('vd-support.keap'), 'settings' => route('vd-support.settings')],
        ]);
    }

    public function lookup(Request $request)
    {
        $email = strtolower(trim((string) $request->query('email', '')));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->fail('Type an email address.');
        }
        if (! SupportCourse::site()) {
            return $this->fail(SupportCourse::missing()['message'], 422, ['missing' => SupportCourse::missing()]);
        }
        try {
            $data = SupportCourse::lookup($email, $request->boolean('fresh'));
        } catch (WpError $e) {
            return $this->fail('The course site: ' . $e->getMessage());
        }

        return $this->ok('', ['email' => $email, 'course' => $data, 'keap' => $this->keap($email, $data)]);
    }

    public function act(Request $request)
    {
        $v = Validator::make($request->all(), [
            'action' => 'required|in:give_tags,enroll,unenroll,sync', 'email' => 'required|email|max:190', 'courseId' => 'nullable|integer|min:1', 'ticketId' => 'nullable|integer',
        ], [
            'action.in' => 'Unknown action.', 'email.required' => 'Which email?', 'email.email' => 'That is not an email address.', 'courseId.integer' => 'Pick a course.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $user = Auth::user();
        $ticket = $request->filled('ticketId') ? $this->ticket($request->input('ticketId')) : null;
        $email = strtolower(trim((string) $request->input('email')));
        $action = (string) $request->input('action');
        try {
            $data = SupportCourse::lookup($email, true);
        } catch (WpError $e) {
            return $this->fail('The course site: ' . $e->getMessage());
        }
        if (empty($data['found'])) {
            return $this->fail('The course site has no account with ' . $email . '.');
        }
        $course = null;
        if ($action !== 'sync') {
            foreach ($data['courses'] ?? [] as $c) {
                if ($c['id'] === (int) $request->input('courseId')) {
                    $course = $c;
                }
            }
            if (! $course) {
                return $this->fail('That course is not on the course site.');
            }
        }

        $done = [];
        try {
            switch ($action) {
                case 'enroll':
                case 'unenroll':
                    $done[] = SupportActions::runNow($ticket, $action === 'enroll' ? 'wp_enroll' : 'wp_unenroll', ['email' => $email, 'courseId' => $course['id'], 'courseTitle' => $course['title']], $user);
                    break;
                case 'sync':
                    $done[] = SupportActions::runNow($ticket, 'wp_sync_tags', ['email' => $email], $user);
                    break;
                case 'give_tags':
                    $keap = $this->keap($email, $data);
                    if (! $keap['contactId']) {
                        return $this->fail($keap['error'] ?: 'No Keap contact has ' . $email . ': enrol directly instead.');
                    }
                    if (! $course['tags_needed']) {
                        return $this->fail('This course needs no Keap tag on the course site: enrol directly instead.');
                    }
                    $missing = array_values(array_diff($course['tags_needed'], $keap['tagIds']));
                    foreach ($missing as $tagId) {
                        $a = SupportActions::runNow($ticket, 'keap_apply_tag', ['contactId' => $keap['contactId'], 'tagId' => $tagId, 'tagName' => $keap['names'][$tagId] ?? '', 'email' => $email], $user);
                        $done[] = $a;
                        if ($a->status !== 'done') {
                            break 2;
                        }
                    }
                    $done[] = SupportActions::runNow($ticket, 'wp_sync_tags', ['email' => $email], $user);
                    break;
            }
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
        $bad = array_values(array_filter($done, fn (VdSupportAction $a) => $a->status !== 'done'));
        try {
            $fresh = SupportCourse::lookup($email, true);
        } catch (\Throwable $e) {
            $fresh = $data;
        }
        $payload = ['course' => $fresh, 'keap' => $this->keap($email, $fresh), 'steps' => array_map(fn ($a) => ['label' => $a->label, 'status' => $a->status, 'error' => $a->error], $done)];
        if ($bad) {
            return $this->fail(($bad[0]->status === 'unknown' ? 'Not sure it was done: ' : 'Not done: ') . $bad[0]->label . '. ' . $bad[0]->error, 422, $payload);
        }
        $now = $course ? collect($fresh['courses'] ?? [])->firstWhere('id', $course['id']) : null;
        $msg = match ($action) {
            'give_tags' => ($now && $now['access']) ? 'Done: ' . $email . ' can open "' . $course['title'] . '" now.' : 'The tags were applied and the course site read them, but it does not show access yet: check the course\'s tags on the course site, or enrol directly.',
            'enroll' => 'Done: ' . $email . ' can open "' . $course['title'] . '".',
            'unenroll' => 'Done: ' . $email . ' can no longer open "' . $course['title'] . '".',
            default => 'The course site read ' . $email . '\'s Keap tags again.',
        };

        return $this->ok($msg, $payload);
    }

    /** The Keap side for "give access by tag": the contact, its tags, the names of the tags the courses need. */
    private function keap(string $email, array $course): array
    {
        $out = ['ready' => KeapClient::configured(), 'contactId' => null, 'name' => null, 'tagIds' => [], 'names' => [], 'error' => null];
        if (! $out['ready']) {
            $out['error'] = 'Keap is not connected (Email support > Settings).';

            return $out;
        }
        try {
            $client = KeapClient::make();
            $id = (string) ($course['keap']['contact_id'] ?? '');
            if ($id === '') {
                $id = (string) ($client->findByEmail($email)[0]['id'] ?? '');
            }
            if ($id === '') {
                $out['error'] = 'No Keap contact has ' . $email . '.';

                return $out;
            }
            $out['contactId'] = $id;
            $tags = $client->contactTags($id);
            $out['tagIds'] = array_column($tags, 'id');
            $out['url'] = KeapClient::contactUrl($id);
            $needed = [];
            foreach ($course['courses'] ?? [] as $c) {
                $needed = array_merge($needed, $c['tags_needed'] ?? []);
            }
            foreach (array_unique($needed) as $tid) {
                $tag = $client->tag((string) $tid);
                $out['names'][(string) $tid] = $tag['name'] ?? ('Tag ' . $tid);
            }
        } catch (\Throwable $e) {
            $out['error'] = 'Keap: ' . $e->getMessage();
        }

        return $out;
    }
}
