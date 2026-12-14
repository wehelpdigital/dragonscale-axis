<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\Flows\LinkedinFlowGraph;
use App\Services\Linkedin\Flows\LinkedinFlowStarters;

/**
 * LinkedIn > Flows: the pages, the ready-made flows, saving and checking a flow, and
 * switching it on (extension, AI, a flow with problems).
 */
class LinkedinFlowsTest extends LinkedinTestCase
{
    private function flow(array $steps, array $over = []): LinkedinFlow
    {
        return LinkedinFlow::create(array_merge([
            'usersId' => $this->admin()->id,
            'name' => 'Test flow',
            'status' => 'off',
            'graph' => LinkedinFlowGraph::from(['version' => 1, 'steps' => $steps])->toJson(),
            'replyRule' => 'continue',
            'delete_status' => 'active',
        ], $over));
    }

    private function simple(string $text = 'Hi {first_name}, thanks for connecting!'): array
    {
        return [
            ['id' => 's1', 'kind' => 'start', 'data' => ['campaigns' => false, 'contacts' => true, 'perDay' => 5]],
            ['id' => 'm1', 'kind' => 'message', 'data' => ['mode' => 'write', 'text' => $text]],
            ['id' => 'e1', 'kind' => 'end', 'data' => []],
        ];
    }

    public function test_the_pages_open_and_the_sidebar_has_flows(): void
    {
        $this->settings();
        $flow = $this->flow($this->simple());

        $this->actingAs($this->admin())->get(route('linkedin-flows.index'))->assertOk()
            ->assertSee('New flow')->assertSee('Warm up, then connect')->assertSee('Connect + AI conversation')->assertSee('Commenters on my posts')
            ->assertSee(route('linkedin-flows.index'), false)->assertSee('t-linkedin-flows', false);
        $this->actingAs($this->admin())->get(route('linkedin-flows.edit', ['id' => $flow->id]))->assertOk()
            ->assertSee('ai-flow/ai-flow-builder.js', false)->assertSee('About me and my work')->assertSee('People in this flow');
        $this->actingAs($this->admin())->get(route('linkedin-flows.review'))->assertOk()->assertSee('Waiting for your OK');
        $this->actingAs($this->admin())->get(route('linkedin-flows.edit', ['id' => 999]))->assertRedirect(route('linkedin-flows.index'));
    }

    public function test_the_pages_use_no_browser_dialogs(): void
    {
        foreach (['flows', 'flow-edit', 'flow-review'] as $view) {
            $source = file_get_contents(resource_path('views/linkedin/' . $view . '.blade.php'));
            // AiFlowBuilder.confirm() is the builder's own modal; a bare or window. alert/confirm/prompt is the browser's
            $this->assertDoesNotMatchRegularExpression('/(?<![.\w])(alert|confirm|prompt)\s*\(|window\.(alert|confirm|prompt)/', $source, $view . ' uses a browser dialog');
            $this->assertStringNotContainsString('text-muted', $source, $view);
        }
    }

    public function test_every_ready_made_flow_checks_clean_and_starts_off(): void
    {
        $this->settings();
        foreach (array_keys(LinkedinFlowStarters::list()) as $key) {
            $graph = LinkedinFlowGraph::from(LinkedinFlowStarters::graph($key))->validate([]);
            if ($key === LinkedinFlowStarters::BLANK) {
                $this->assertFalse($graph->isValid(), 'a blank flow has nothing to do yet');
                continue;
            }
            if ($key === LinkedinFlowStarters::COMMENTS) {
                $this->assertSame([], \App\Services\Linkedin\Flows\LinkedinPostsFlow::read(\App\Services\Linkedin\Flows\LinkedinPostsFlow::graph(LinkedinSetting::first()))[0]);
                continue;
            }
            if (! empty(LinkedinFlowStarters::graph($key)['steps'][0]['data']['search'])) {
                // People from a LinkedIn search (what a campaign did): typed in its Start before it can be switched on.
                $this->assertSame(['Type some keywords or a job title to search for, or paste the address of a LinkedIn people search.'],
                    array_column($graph->errors(), 'message'));
                continue;
            }
            $this->assertSame([], $graph->errors(), $key . ': ' . json_encode($graph->errors()));
        }

        // The comment flow: one per admin, made from the comment settings, off.
        $id = $this->actingAs($this->admin())->postJson(route('linkedin-flows.create'), ['starter' => 'comments'])->assertOk()->json('data.id');
        $this->assertSame(['posts', 'off'], [LinkedinFlow::find($id)->kind, LinkedinFlow::find($id)->status]);
        $this->assertSame($id, $this->actingAs($this->admin())->postJson(route('linkedin-flows.create'), ['starter' => 'comments'])->json('data.id'), 'the one there is opened');
        $this->assertSame(1, LinkedinFlow::where('kind', 'posts')->count());

        $res = $this->actingAs($this->admin())->postJson(route('linkedin-flows.create'), ['starter' => 'conversation'])->assertOk();
        $flow = LinkedinFlow::findOrFail($res->json('data.id'));
        $this->assertSame('off', $flow->status);
        $this->assertSame('Connect + AI conversation', $flow->name);
        $this->assertStringContainsString('decision', $flow->graph);
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.create'), ['starter' => 'nope'])->assertStatus(422);
    }

    public function test_starter_instructions_are_plain_and_never_name_the_style_reference(): void
    {
        foreach (['warmup', 'conversation', 'commenters'] as $key) {
            $json = json_encode(LinkedinFlowStarters::graph($key));
            $this->assertStringNotContainsStringIgnoringCase('pagulayan', $json);
            $this->assertStringContainsString('Never salesy', $json);
        }
    }

    public function test_saving_checks_the_flow_and_a_flow_that_is_on_must_stay_without_problems(): void
    {
        $this->settings(['aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test']);
        $flow = $this->flow($this->simple());
        $broken = json_encode(['version' => 1, 'steps' => $this->simple('')]);

        $res = $this->actingAs($this->admin())->postJson(route('linkedin-flows.save'), ['id' => $flow->id, 'name' => 'Welcome', 'graph' => $broken])->assertOk();
        $this->assertSame('Write the message.', $res->json('data.errors.0.message'));
        $this->assertSame('m1', $res->json('data.errors.0.nodeId'));
        $this->assertSame('Welcome', $flow->fresh()->name);

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.switch'), ['id' => $flow->id, 'on' => 1])->assertStatus(422)->assertSee('Fix this first');
        $this->assertSame('off', $flow->fresh()->status);

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.save'), ['id' => $flow->id, 'name' => 'Welcome', 'graph' => json_encode(['version' => 1, 'steps' => $this->simple()])])
            ->assertOk()->assertJsonPath('message', 'Flow saved.');
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.switch'), ['id' => $flow->id, 'on' => 1])->assertOk();
        $this->assertTrue($flow->fresh()->isOn());

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.save'), ['id' => $flow->id, 'name' => 'Welcome', 'graph' => $broken])
            ->assertStatus(422)->assertSee('The flow is on');
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.check'), ['graph' => $broken])->assertOk()->assertJsonPath('data.valid', false);
    }

    public function test_switching_on_needs_the_extension_and_the_ai_for_ai_steps(): void
    {
        $flow = $this->flow([
            ['id' => 's1', 'kind' => 'start', 'data' => ['contacts' => true, 'campaigns' => false]],
            ['id' => 'm1', 'kind' => 'message', 'data' => ['mode' => 'ai', 'instruction' => 'Say thanks for connecting.']],
        ]);
        LinkedinSetting::forAdmin($this->admin()->id);
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.switch'), ['id' => $flow->id, 'on' => 1])->assertStatus(422)->assertSee('Connect the Chrome extension first');

        $this->settings();
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.switch'), ['id' => $flow->id, 'on' => 1])->assertStatus(422)->assertSee('Add an AI provider');

        LinkedinSetting::forAdmin($this->admin()->id)->forceFill(['aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test'])->save();
        $res = $this->actingAs($this->admin())->postJson(route('linkedin-flows.switch'), ['id' => $flow->id, 'on' => 1])->assertOk();
        $this->assertStringContainsString('The flow is on', $res->json('message'));
    }

    public function test_switching_on_says_when_messages_are_switched_off(): void
    {
        $this->settings(['messagesEnabled' => false]);
        $flow = $this->flow($this->simple());

        $res = $this->actingAs($this->admin())->postJson(route('linkedin-flows.switch'), ['id' => $flow->id, 'on' => 1])->assertOk();
        $this->assertStringContainsString('Messages are switched off', $res->json('message'));
        $this->actingAs($this->admin())->getJson(route('linkedin-flows.data'))->assertOk()->assertJsonPath('data.setup.messages', false);
    }

    public function test_steps_taken_out_ask_before_the_flow_stops_for_people_there(): void
    {
        $this->settings();
        $flow = $this->flow($this->simple(), ['status' => 'on']);
        $run = LinkedinFlowRun::create(['usersId' => $this->admin()->id, 'flowId' => $flow->id, 'profileId' => 'ACoAAAperson0001', 'activeKey' => LinkedinFlowRun::key($this->admin()->id, 'ACoAAAperson0001'),
            'source' => 'contact', 'name' => 'Ana Cruz', 'status' => 'active', 'currentNodeId' => 'm1', 'currentKind' => 'message', 'visits' => 1, 'delete_status' => 'active']);
        $without = json_encode(['version' => 1, 'steps' => [$this->simple()[0], ['id' => 'm2', 'kind' => 'message', 'data' => ['mode' => 'write', 'text' => 'Hello!']]]]);

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.save'), ['id' => $flow->id, 'name' => 'Test flow', 'graph' => $without])
            ->assertStatus(409)->assertJsonPath('data.needsConfirm', true);
        $this->assertSame('active', $run->fresh()->status);

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.save'), ['id' => $flow->id, 'name' => 'Test flow', 'graph' => $without, 'confirm' => 1])->assertOk();
        $this->assertSame('stopped', $run->fresh()->status);
        $this->assertNull($run->fresh()->activeKey, 'a stopped run frees the person, but they never go into a flow again');
    }

    public function test_the_checks_catch_what_would_go_wrong(): void
    {
        $graph = LinkedinFlowGraph::from(['version' => 1, 'steps' => [
            ['id' => 's1', 'kind' => 'start', 'data' => ['campaigns' => true]],
            ['id' => 'm1', 'kind' => 'message', 'data' => ['mode' => 'write', 'text' => 'Hi!']],
            ['id' => 'd1', 'kind' => 'decision', 'data' => ['branches' => []], 'branches' => [
                ['key' => 'other', 'steps' => [['id' => 'g1', 'kind' => 'goto', 'data' => ['target' => 'd1']]]],
            ]],
        ]])->validate([]);
        $messages = array_column($graph->errors(), 'message');
        $this->assertContains('Add at least one choice for the AI (for example "Interested").', $messages);
        $this->assertContains('This jump makes a loop with no waiting in it. Add a Wait or a "Wait for a reply" step in the loop.', $messages);
        $this->assertContains('Only your 1st-degree connections can get a message. Put this under "Accepted" or "Are we connected? > Yes"; anyone else is moved on without a message.',
            array_column($graph->warnings(), 'message'));

        // a step that branches is always last in its lane
        $bad = LinkedinFlowGraph::from(['version' => 1, 'steps' => [
            ['id' => 's1', 'kind' => 'start', 'data' => ['contacts' => true]],
            ['id' => 'w1', 'kind' => 'wait_reply', 'data' => []],
            ['id' => 'm1', 'kind' => 'message', 'data' => ['mode' => 'write', 'text' => 'Hi!']],
        ]])->validate([]);
        $this->assertContains('Nothing can come after this step. Put the next steps inside its paths.', array_column($bad->errors(), 'message'));

        // new kinds warn about the extension version
        $old = LinkedinFlowGraph::from(['version' => 1, 'steps' => [
            ['id' => 's1', 'kind' => 'start', 'data' => ['contacts' => true]],
            ['id' => 'v1', 'kind' => 'view_profile', 'data' => []],
        ]])->validate(['version' => '1.7.1']);
        $this->assertStringContainsString('1.8.0', $old->warnings()[0]['message']);
    }
}
