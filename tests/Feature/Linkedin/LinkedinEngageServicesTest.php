<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinEngage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-02: Engage comments bring in, lightly, how the admin's work helps
 * ("not sellish, but how it can help"): always, only when it fits, or never.
 */
class LinkedinEngageServicesTest extends LinkedinTestCase
{
    private const OFFER = 'We build fast websites and online stores for small businesses, and set up online booking.';

    private int $n = 0;

    private function held(array $over = []): LinkedinEngagement
    {
        $n = ++$this->n;
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $this->campaign()->id, 'profileId' => 'ACoAAAccccccccc' . $n, 'firstName' => 'Maria',
            'lastName' => 'Santos', 'headline' => 'Owner at Santos Grill', 'status' => 'connected', 'delete_status' => 'active']);

        return LinkedinEngagement::create(array_merge(['usersId' => $this->admin()->id, 'campaignId' => $p->campaignId, 'prospectId' => $p->id,
            'activityUrn' => 'urn:li:activity:' . (2000 + $n), 'postUrl' => 'https://www.linkedin.com/feed/update/urn:li:activity:' . (2000 + $n) . '/',
            'postText' => 'Our phones ring all day with people asking if we have a table free tonight. We love it, but it is a lot for a small team!',
            'postedAt' => LinkedinSetting::now()->subHours(5), 'authorName' => 'Maria Santos', 'status' => 'held', 'delete_status' => 'active'], $over));
    }

    private function claude(string ...$texts): void
    {
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    public function test_always_puts_how_my_work_helps_in_every_comment_without_a_pitch_and_in_new_words(): void
    {
        $this->settings(['aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageMention' => 'always', 'engageServices' => self::OFFER]);
        $this->held(['status' => 'commented', 'commentText' => 'Love seeing a busy grill! When we set up online booking for restaurants, the calls drop by half.']);
        $e = $this->held();
        $this->claude('A full house is a great problem, Maria. The restaurants we build sites for often add a simple booking page, and the phone finally gets a rest.');

        $this->assertSame(1, LinkedinEngage::draftPending());
        $this->assertStringStartsWith('A full house is a great problem', $e->fresh()->commentText);
        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];
            $user = (string) $r['messages'][0]['content'];

            return str_contains($system, self::OFFER) && str_contains($system, 'Every comment also shows, lightly, how that work can help')
                && str_contains($system, 'no prices') && str_contains($system, '"DM me"') && str_contains($system, 'never a sales pitch')
                && str_contains($system, 'answer exactly NOFIT')
                && str_contains($user, 'Say it differently') && str_contains($user, 'the calls drop by half');
        });
    }

    public function test_a_post_it_cannot_honestly_tie_to_my_work_is_skipped_not_forced(): void
    {
        $this->settings(['aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageMention' => 'always', 'engageServices' => self::OFFER]);
        $e = $this->held(['postText' => 'Ran my first half marathon this morning. Legs are jelly but the heart is full!']);
        $this->claude('NOFIT', 'NOFIT');

        $this->assertSame(0, LinkedinEngage::draftPending());
        $this->assertSame(['skipped', 'No natural way to bring in what you offer, so the AI left it alone'], [$e->fresh()->status, $e->fresh()->statusNote]);
        $this->assertNull($e->fresh()->commentText);

        // Asked for by hand on the Engage page, it says why and what to change.
        $other = $this->held(['commentText' => 'My own words.']);
        $this->actingAs($this->admin())->postJson(route('linkedin-engage.action'), ['id' => $other->id, 'action' => 'draft'])
            ->assertStatus(422)->assertSee('no natural way to bring in what you offer');
        $this->assertSame(['held', 'My own words.'], [$other->fresh()->status, $other->fresh()->commentText]);
    }

    /** The instructions the AI was sent in the $i-th request (0 = the first). */
    private function systemOf(int $i): string
    {
        return (string) Http::recorded()[$i][0]['system'];
    }

    public function test_only_when_it_fits_never_forces_it_and_off_leaves_my_work_out(): void
    {
        $this->settings(['aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageMention' => 'fits', 'engageServices' => self::OFFER]);
        $this->claude('Busy phones mean people love the food, Maria!', 'What a lovely problem to have, Maria.', 'A full room is the best sound, Maria.',
            'Sounds like a booking page would give your team a break, Maria.');
        $e = $this->held();
        LinkedinEngage::draftPending();
        $this->assertStringContainsString('Only when the post touches on something that work helps with', $this->systemOf(0));
        $this->assertStringContainsString('never force it', $this->systemOf(0));
        $this->assertStringNotContainsString('NOFIT', $this->systemOf(0));
        $this->assertSame('Busy phones mean people love the food, Maria!', $e->fresh()->commentText);

        // Off, or nothing written about what I offer: no mention at all.
        foreach ([1 => ['engageMention' => 'off'], 2 => ['engageMention' => 'always', 'engageServices' => null, 'aiVoice' => null]] as $i => $over) {
            LinkedinSetting::query()->update($over);
            $next = $this->held();
            LinkedinEngage::draftPending();
            $this->assertStringNotContainsString('What this person offers', $this->systemOf($i));
            $this->assertNotNull($next->fresh()->commentText);
        }

        // Without my own services text, "About you and how you write" stands in.
        LinkedinSetting::query()->update(['engageMention' => 'always', 'engageServices' => null, 'aiVoice' => 'I run a web agency for restaurants.']);
        $this->held();
        LinkedinEngage::draftPending();
        $this->assertStringContainsString('(see "About them" above)', $this->systemOf(3));
        $this->assertStringContainsString('I run a web agency for restaurants.', $this->systemOf(3));
    }

    public function test_the_engage_page_saves_it(): void
    {
        $this->settings();
        $this->actingAs($this->admin())->get(route('linkedin-engage.index'))->assertOk()
            ->assertSee('Bring in what you offer')->assertSee('What you offer and how it helps');

        $this->actingAs($this->admin())->postJson(route('linkedin-settings.save'), ['section' => 'engage', 'engageMention' => 'fits', 'engageServices' => '  ' . self::OFFER . '  '])
            ->assertOk();
        $s = LinkedinSetting::forAdmin($this->admin()->id);
        $this->assertSame(['fits', self::OFFER], [$s->engageMention, $s->engageServices]);

        $this->actingAs($this->admin())->postJson(route('linkedin-settings.save'), ['section' => 'engage', 'engageMention' => 'loud'])->assertStatus(422);

        // Asked for with nothing to go on: the save says what is missing.
        LinkedinSetting::query()->update(['aiVoice' => null]);
        $this->actingAs($this->admin())->postJson(route('linkedin-settings.save'), ['section' => 'engage', 'engageMention' => 'always', 'engageServices' => ''])
            ->assertOk()->assertSee('Write what you offer');
    }

    public function test_the_migration_turns_it_on_for_the_settings_there_are_and_off_for_new_ones(): void
    {
        $migration = require base_path('database/migrations/2026_12_02_100000_add_linkedin_engage_services.php');
        $migration->down();
        $mine = LinkedinSetting::forAdmin($this->admin()->id);

        $migration->up();
        $this->assertSame('always', $mine->fresh()->engageMention);
        $this->assertSame('off', LinkedinSetting::forAdmin($this->admin('new@example.test')->id)->engageMention);

        $migration->up(); // run twice: changes nothing
        $this->assertSame('off', LinkedinSetting::forAdmin($this->admin('new@example.test')->id)->fresh()->engageMention);
    }
}
