<?php

namespace App\Modules\VetDentistry\Http\Controllers\Events;

use App\Http\Controllers\Controller;
use App\Modules\VetDentistry\Models\VdEvent;
use App\Modules\VetDentistry\Services\Events\EventPlanner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Veterinary Dentistry > AI Event Creator (prepared 2027-01-02): /vd-events, /vd-events-view?id=. */
class EventsController extends Controller
{
    private function ok($data = null, string $message = 'Done.')
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $status = 422)
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    private function installed(): bool
    {
        return Schema::hasTable('vd_events');
    }

    private function event(Request $request): ?VdEvent
    {
        return $this->installed() ? VdEvent::active()->find((int) $request->input('id', $request->query('id'))) : null;
    }

    public function index()
    {
        $now = now('Asia/Manila');
        $events = $this->installed() ? VdEvent::active()->orderBy('startsAt')->get() : collect();

        return view('vd::events.index', [
            'upcoming' => $events->filter(fn ($e) => $e->status === 'planned' && (! $e->endsAt() || $e->endsAt()->gt($now)))->values(),
            'past' => $events->reject(fn ($e) => $e->status === 'planned' && (! $e->endsAt() || $e->endsAt()->gt($now)))->sortByDesc('startsAt')->values(),
            'kinds' => EventPlanner::KINDS,
            'timezones' => EventPlanner::timezones(),
            'defaultTz' => (string) config('vetdentistry.events.timezone', 'America/New_York'),
            'installed' => $this->installed(),
        ]);
    }

    public function show(Request $request)
    {
        $event = $this->event($request);
        if (! $event) {
            return redirect()->route('vd-events.index')->with('error', 'Event not found.');
        }

        return view('vd::events.show', [
            'event' => $event,
            'steps' => EventPlanner::steps($event),
            'stepInfo' => EventPlanner::STEPS,
            'states' => EventPlanner::STATES,
            'kinds' => EventPlanner::KINDS,
            'timezones' => EventPlanner::timezones(),
            'aiReady' => \App\Services\Studio\StudioText::available(),
        ]);
    }

    /** A new event (title, kind, when, how long, what it is) or a change to one. A new one's page asks the AI for its texts (draft) as it opens. */
    public function save(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The AI Event Creator is not set up on this server yet (its table is missing).', 503);
        }
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'title' => 'required|string|max:191',
            'kind' => 'required|in:' . implode(',', array_keys(EventPlanner::KINDS)),
            'startsAt' => 'required|string|max:40',
            'timezone' => 'required|timezone',
            'durationMinutes' => 'required|integer|min:10|max:1440',
            'about' => 'required|string|max:6000',
        ], [
            'title.required' => 'Give the event a title.',
            'startsAt.required' => 'Pick the date and time.',
            'timezone.timezone' => 'Pick a time zone from the list.',
            'durationMinutes.min' => 'An event is at least 10 minutes.',
            'about.required' => 'Say what the event is: the AI writes everything from it.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        try {
            $startsAt = EventPlanner::toManila((string) $request->input('startsAt'), (string) $request->input('timezone'));
        } catch (RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
        $event = $request->filled('id') ? $this->event($request) : null;
        if ($request->filled('id') && ! $event) {
            return $this->fail('Event not found.', 404);
        }
        $uid = (int) Auth::id();
        $fields = [
            'title' => trim((string) $request->input('title')),
            'kind' => (string) $request->input('kind'),
            'about' => trim((string) $request->input('about')),
            'startsAt' => $startsAt->format('Y-m-d H:i:s'),
            'timezone' => (string) $request->input('timezone'),
            'durationMinutes' => (int) $request->input('durationMinutes'),
            'updatedBy' => $uid,
        ];
        if ($event) {
            $event->fill($fields);
            if ($event->status === 'done' && $event->endsAt() && $event->endsAt()->isFuture()) {
                $event->status = 'planned';   // moved to a later time
            }
            $event->save();

            return $this->ok(['id' => $event->id], 'Event saved.');
        }
        $event = VdEvent::create($fields + ['status' => 'planned', 'steps' => EventPlanner::freshSteps(), 'createdBy' => $uid, 'delete_status' => 'active']);
        $ai = \App\Services\Studio\StudioText::available();

        return $this->ok(['id' => $event->id, 'url' => route('vd-events.show', ['id' => $event->id] + ($ai ? ['write' => 1] : []))],
            $ai ? 'Event added. The AI is writing its texts.' : 'Event added. Add an AI key in Studio > Settings > AI and the AI writes its texts.');
    }

    /** The AI writes (or writes again, with an optional note) the event's texts. */
    public function draft(Request $request)
    {
        $event = $this->event($request);
        if (! $event) {
            return $this->fail('Event not found.', 404);
        }
        try {
            EventPlanner::draft($event, $request->filled('note') ? mb_substr((string) $request->input('note'), 0, 1000) : null);
        } catch (\Throwable $e) {
            $event->forceFill(['draftError' => mb_substr($e->getMessage(), 0, 500)])->save();

            return $this->fail($e->getMessage());
        }

        return $this->ok(['drafts' => $event->drafts], 'The AI wrote the texts.');
    }

    /** The replay's link, once it is ready (the "Numbers & replay" step's first part). */
    public function replay(Request $request)
    {
        $event = $this->event($request);
        if (! $event) {
            return $this->fail('Event not found.', 404);
        }
        $url = trim((string) $request->input('replayUrl'));
        if ($url !== '' && ! preg_match('#^https?://\S+$#i', $url)) {
            return $this->fail('That does not look like a link (it starts with https://).');
        }
        $event->replayUrl = $url !== '' ? mb_substr($url, 0, 500) : null;
        $event->replayAt = $url !== '' ? now('Asia/Manila') : null;
        EventPlanner::setStep($event, 'report', $url !== '' ? 'ready' : 'waiting', $url !== ''
            ? 'The replay is in. Sending it through Keap comes once the Keap flow is set up.'
            : 'Add the replay\'s link once it is ready.');
        $event->updatedBy = (int) Auth::id();
        $event->save();

        return $this->ok(null, $url !== '' ? 'Replay saved.' : 'Replay link taken out.');
    }

    /** Cancel (kept, marked canceled) or plan again. */
    public function status(Request $request)
    {
        $event = $this->event($request);
        if (! $event) {
            return $this->fail('Event not found.', 404);
        }
        $to = (string) $request->input('status');
        if (! in_array($to, ['planned', 'canceled'], true)) {
            return $this->fail('Pick planned or canceled.');
        }
        $event->forceFill(['status' => $to, 'updatedBy' => (int) Auth::id()])->save();

        return $this->ok(null, $to === 'canceled' ? 'Event canceled.' : 'Event planned again.');
    }

    public function destroy(Request $request)
    {
        $event = $this->event($request);
        if (! $event) {
            return $this->fail('Event not found.', 404);
        }
        $event->forceFill(['delete_status' => 'deleted', 'updatedBy' => (int) Auth::id()])->save();

        return $this->ok(null, 'Event deleted.');
    }
}
