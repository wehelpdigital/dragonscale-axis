<?php

namespace Tests\Feature\VetDentistry;

use App\Modules\VetDentistry\Models\VdEvent;
use App\Modules\VetDentistry\Services\Events\EventPlanner;
use App\Modules\VetDentistry\Services\Events\EventWorker;
use Illuminate\Support\Facades\Http;

/**
 * Veterinary Dentistry > AI Event Creator (2027-01-02), prepared as the owner asked ("just prepare this,
 * the idea is that you set the date and what event and it will create"): an event is its date and what
 * it is; the AI writes its page, Zoom topic, Keap emails and a group post; its four steps (page, Zoom,
 * Keap, numbers & replay) wait for their details.
 */
class VdEventsTest extends VetDentistryTestCase
{
    private function drafts(): array
    {
        return [
            'page' => ['headline' => 'Extractions without the guesswork', 'subhead' => 'A live webinar for clinic teams', 'body' => 'Join us.', 'bullets' => ['Nerve blocks', 'Flap design'], 'cta' => 'Save my seat'],
            'zoom' => ['topic' => 'Extractions without the guesswork', 'agenda' => "Welcome\nCases\nQ&A"],
            'emails' => [
                ['key' => 'confirm', 'when' => 'right after sign-up', 'subject' => 'You are in', 'body' => 'Hi {first_name}, see you there: {join_link}'],
                ['key' => 'reminder_day', 'when' => '1 day before', 'subject' => 'Tomorrow', 'body' => 'Hi {first_name}'],
                ['key' => 'replay', 'when' => 'when the replay is ready', 'subject' => 'The replay', 'body' => '{replay_link}'],
            ],
            'social' => 'New webinar for vets: extractions without the guesswork. [registration link]',
        ];
    }

    public function test_an_event_is_saved_in_its_own_time_zone_and_the_ai_writes_its_texts(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('vd-events.save'), ['title' => '', 'kind' => 'webinar'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('vd-events.save'), ['title' => 'Extractions', 'kind' => 'party', 'startsAt' => '2027-02-10 19:00',
            'timezone' => 'America/New_York', 'durationMinutes' => 60, 'about' => 'x'])->assertStatus(422);

        $this->withAi();
        $r = $this->actingAs($admin)->postJson(route('vd-events.save'), ['title' => 'Extractions without the guesswork', 'kind' => 'webinar',
            'startsAt' => '2027-02-10 19:00', 'timezone' => 'America/New_York', 'durationMinutes' => 90,
            'about' => 'A live webinar on surgical extractions in dogs and cats for general practice teams.'])->assertOk();
        $event = VdEvent::findOrFail($r->json('data.id'));
        // 7 PM in New York is 8 AM the next day in Manila; the page then asks the AI (write=1), nothing is written while saving
        $this->assertSame('2027-02-11 08:00:00', $event->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2027-02-10 19:00', $event->localStart()->format('Y-m-d H:i'));
        $this->assertStringContainsString('write=1', (string) $r->json('data.url'));
        $this->assertSame(['waiting', 'waiting', 'waiting', 'waiting'], array_column(EventPlanner::steps($event), 'state'));
        Http::assertNothingSent();

        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->aiAnswer("Here it is:\n" . json_encode($this->drafts())))
            ->push($this->aiAnswer('Sorry, I cannot.'))]);
        $this->actingAs($admin)->postJson(route('vd-events.draft'), ['id' => $event->id, 'note' => 'Mention the wet lab in March.'])->assertOk();
        $event->refresh();
        $this->assertSame('Extractions without the guesswork', $event->drafts['page']['headline']);
        $this->assertCount(3, $event->drafts['emails']);
        $steps = EventPlanner::steps($event);
        $this->assertSame(['drafted', 'drafted', 'drafted'], [$steps['page']['state'], $steps['zoom']['state'], $steps['keap']['state']]);
        Http::assertSent(fn ($req) => str_contains((string) $req->body(), 'Mention the wet lab in March.'));

        // an answer that is not the object asked for changes nothing
        $this->actingAs($admin)->postJson(route('vd-events.draft'), ['id' => $event->id])->assertStatus(422);
        $this->assertSame('Extractions without the guesswork', $event->fresh()->drafts['page']['headline']);
    }

    public function test_the_replay_status_and_the_minute_after_the_event(): void
    {
        $admin = $this->admin();
        $event = VdEvent::create(['title' => 'Q&A night', 'kind' => 'open_house', 'about' => 'Questions.', 'startsAt' => now('Asia/Manila')->addHour(),
            'durationMinutes' => 60, 'timezone' => 'Asia/Manila', 'status' => 'planned', 'steps' => EventPlanner::freshSteps(), 'createdBy' => $admin->id, 'delete_status' => 'active']);

        $this->actingAs($admin)->postJson(route('vd-events.replay'), ['id' => $event->id, 'replayUrl' => 'javascript:alert(1)'])->assertStatus(422);

        // still before its end: nothing changes; after it, it is done and waits for the replay
        EventWorker::minute(now('Asia/Manila'));
        $this->assertSame('planned', $event->fresh()->status);
        $this->travel(3)->hours();
        EventWorker::minute(now('Asia/Manila'));
        $this->assertSame('done', $event->fresh()->status);

        $this->actingAs($admin)->postJson(route('vd-events.replay'), ['id' => $event->id, 'replayUrl' => 'https://zoom.us/rec/share/abc'])->assertOk();
        $this->assertSame('https://zoom.us/rec/share/abc', $event->fresh()->replayUrl);

        $this->actingAs($admin)->postJson(route('vd-events.status'), ['id' => $event->id, 'status' => 'lost'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('vd-events.delete'), ['id' => $event->id])->assertOk();
        $this->assertSame('deleted', $event->fresh()->delete_status);
        $this->actingAs($admin)->postJson(route('vd-events.draft'), ['id' => $event->id])->assertStatus(404);

        // a sub account without the AI Event Creator cannot reach it
        $this->actingAs($this->subAccount(['vd.support']))->postJson(route('vd-events.save'), [])->assertStatus(403);
    }
}
