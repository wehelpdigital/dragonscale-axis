<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The AI with each provider's current models, and the comments it writes for
 * LinkedIn > Engage without being asked (the admin only approves them).
 */
class LinkedinAiWritesTest extends LinkedinTestCase
{
    private function claude(string ...$texts): array
    {
        // One fake for the whole test: Http::fake() stubs are matched in order, so a later one never answers.
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }

        return ['api.anthropic.com/*' => $sequence];
    }

    private int $n = 0;

    private function held(array $over = []): LinkedinEngagement
    {
        $n = ++$this->n;
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $this->campaign()->id, 'profileId' => 'ACoAAAbbbbbbbbb' . $n, 'firstName' => 'Maria',
            'lastName' => 'Santos', 'headline' => 'Owner at Santos Grill', 'status' => 'connected', 'delete_status' => 'active']);

        return LinkedinEngagement::create(array_merge(['usersId' => $this->admin()->id, 'campaignId' => $p->campaignId, 'prospectId' => $p->id,
            'activityUrn' => 'urn:li:activity:' . (1000 + $n), 'postUrl' => 'https://www.linkedin.com/feed/update/urn:li:activity:' . (1000 + $n) . '/',
            'postText' => 'We just opened our second branch in Cebu after three years of saving up. Thank you to everyone!',
            'postedAt' => LinkedinSetting::now()->subHours(5), 'authorName' => 'Maria Santos', 'status' => 'held', 'delete_status' => 'active'], $over));
    }

    public function test_claude_is_asked_without_a_temperature_and_with_room_to_think(): void
    {
        // Current Claude models answer 400 to a temperature, and think before they write.
        $this->settings(['aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test']);
        Http::fake($this->claude('Hello from the LinkedIn module!'));

        $this->actingAs($this->admin())->postJson(route('linkedin-settings.test-ai'))->assertOk()->assertJsonPath('message', 'The AI answered: Hello from the LinkedIn module!');
        Http::assertSent(function (Request $r) {
            return ! array_key_exists('temperature', $r->data()) && $r['model'] === 'claude-sonnet-5-5' && $r['max_tokens'] >= 4096
                && $r['output_config'] === ['effort' => 'low'] && $r['fallbacks'] === 'default' && $r->hasHeader('anthropic-beta', 'server-side-fallback-2026-07-01');
        });
    }

    public function test_a_failing_ai_says_why_instead_of_a_blank_error(): void
    {
        $this->settings(['aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test']);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401)
            ->push(['content' => [['type' => 'thinking', 'thinking' => '']], 'stop_reason' => 'max_tokens'])]);

        // 422, not 502: a proxy may swap a 502 for its own page, and the page then only said "The AI did not answer."
        $this->actingAs($this->admin())->postJson(route('linkedin-settings.test-ai'))->assertStatus(422)->assertJsonPath('message', 'Claude answered 401: invalid x-api-key');

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-action'), ['id' => $this->held()->id, 'action' => 'draft'])->assertStatus(422)->assertSee('thinking and wrote nothing');
    }

    public function test_gemini_gets_room_to_think_and_its_thoughts_are_left_out(): void
    {
        $this->settings(['aiProvider' => 'gemini', 'aiApiKey' => 'AIza-test']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [
            ['text' => 'Let me think about a greeting.', 'thought' => true], ['text' => 'Hello there!'],
        ]], 'finishReason' => 'STOP']]])]);

        $this->actingAs($this->admin())->postJson(route('linkedin-settings.test-ai'))->assertOk()->assertJsonPath('message', 'The AI answered: Hello there!');
        Http::assertSent(fn (Request $r) => $r['generationConfig']['maxOutputTokens'] >= 4096 && $r->hasHeader('x-goog-api-key', 'AIza-test')
            && ! str_contains($r->url(), 'key=') && str_contains($r->url(), 'gemini-2.5-flash:generateContent'));
    }

    public function test_openai_reasoning_models_get_no_temperature(): void
    {
        $this->settings(['aiProvider' => 'openai', 'aiApiKey' => 'sk-test', 'aiModel' => 'gpt-5-mini']);
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'Hi!'], 'finish_reason' => 'stop']]])]);
        $this->actingAs($this->admin())->postJson(route('linkedin-settings.test-ai'))->assertOk();
        Http::assertSent(fn (Request $r) => ! array_key_exists('temperature', $r->data()) && $r['max_completion_tokens'] >= 4096);

        $this->settings(['aiModel' => 'gpt-4o-mini']);
        $this->actingAs($this->admin())->postJson(route('linkedin-settings.test-ai'))->assertOk();
        Http::assertSent(fn (Request $r) => $r['model'] === 'gpt-4o-mini' && $r['temperature'] === 0.2 && $r['max_completion_tokens'] === 60);
    }

    public function test_the_engage_page_has_the_ai_write_each_blank_comment_and_keeps_it(): void
    {
        $this->settings(['aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageApproval' => 'review']);
        $e = $this->held(['statusNote' => 'No AI set up: write the comment']);
        Http::fake($this->claude('Congratulations on the Cebu branch, Maria! Three years of saving shows real discipline.', 'SKIP'));

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-action'), ['id' => $e->id, 'action' => 'draft', 'auto' => 1])
            ->assertOk()->assertJsonPath('data.saved', true);
        $e->refresh();
        $this->assertSame(['held', 'Written by the AI: check it, then approve'], [$e->status, $e->statusNote], 'still waits for the approval');
        $this->assertStringStartsWith('Congratulations on the Cebu branch', $e->commentText);

        // Opening the page again does not pay for it twice.
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-action'), ['id' => $e->id, 'action' => 'draft', 'auto' => 1])->assertOk();
        Http::assertSentCount(1);

        // The AI may decline a post: it leaves the list.
        $sad = $this->held(['postText' => 'Rest in peace, dad. We will miss you every single day.']);
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-action'), ['id' => $sad->id, 'action' => 'draft', 'auto' => 1])->assertOk()->assertJsonPath('data.skipped', true);
        $this->assertSame('skipped', $sad->fresh()->status);

        // The page loads its writer.
        $this->actingAs($this->admin())->get($this->postsFlowUrl())->assertOk()->assertSee('function autoWrite()', false)->assertSee("action: 'draft', auto: 1", false);
    }

    public function test_the_server_writes_them_too_and_tries_the_failed_ones_again_once_the_ai_works(): void
    {
        $this->settings(['aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageApproval' => 'review']);
        $fresh = $this->held();
        $failed = $this->held(['attempts' => 3, 'lastError' => 'Claude answered 400: `temperature` is deprecated for this model.',
            'statusNote' => 'The AI could not write a comment; write one here']);
        Http::fake($this->claude('Thoughtful growth, Maria. How did you pick Cebu?', 'Hello!', 'What made Cebu the right city for the second branch?'));

        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertSame(['Thoughtful growth, Maria. How did you pick Cebu?', 'Written by the AI: check it, then approve'], [$fresh->fresh()->commentText, $fresh->fresh()->statusNote]);
        $this->assertNull($failed->fresh()->commentText, 'three failures: left alone');

        $this->actingAs($this->admin())->postJson(route('linkedin-settings.test-ai'))->assertOk()->assertSee('It is now writing the 1 comment it could not write before.');
        $this->assertSame([0, null, null], [$failed->fresh()->attempts, $failed->fresh()->lastError, $failed->fresh()->statusNote]);
        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertSame('What made Cebu the right city for the second branch?', $failed->fresh()->commentText);
        $this->assertSame('held', $failed->fresh()->status);
    }
}
