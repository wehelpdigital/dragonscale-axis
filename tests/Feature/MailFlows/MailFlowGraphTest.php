<?php

namespace Tests\Feature\MailFlows;

use App\Services\MailFlows\MailFlowGraph;
use App\Services\MailFlows\MailFlows;
use App\Services\MailFlows\MailFlowSender;

class MailFlowGraphTest extends MailFlowsTestCase
{
    public function test_every_ready_made_flow_is_valid(): void
    {
        foreach (MailFlows::AUDIENCES as $audience) {
            $templates = MailFlows::templates($audience);
            $this->assertNotEmpty($templates, $audience);
            foreach ($templates as $key => $t) {
                $g = MailFlowGraph::from($t['graph'])->validate(['audience' => $audience]);
                $this->assertSame([], $g->errors(), $audience . ':' . $key . ' ' . json_encode($g->errors()));
                $this->assertArrayHasKey($g->trigger(), MailFlows::audience($audience)['triggers'], $audience . ':' . $key);
            }
        }
    }

    public function test_a_flow_needs_a_trigger_an_email_and_sound_steps(): void
    {
        $g = MailFlowGraph::from(['steps' => [self::start(''), self::wait('w1', 0)]])->validate(['audience' => 'touristguide']);
        $messages = array_column($g->errors(), 'message');
        $this->assertContains('Pick who goes in (the trigger).', $messages);
        $this->assertSame(1, $g->toArray()['steps'][1]['data']['amount']); // a wait is at least 1
        $this->assertContains('Add at least one "Send an email" step.', $messages);

        // a newsletter needs its group; Salpakan's triggers are not TouristGuide's
        $g = MailFlowGraph::from(['steps' => [self::start('newsletter'), self::email('e1', 'Hi', 'Hello')]])->validate(['audience' => 'touristguide']);
        $this->assertStringContainsString('Pick the group the newsletter goes to.', (string) $g->firstError());
        $g = MailFlowGraph::from(['steps' => [self::start('inactive'), self::email('e1', 'Hi', 'Hello')]])->validate(['audience' => 'touristguide']);
        $this->assertStringContainsString('Pick who goes in (the trigger).', (string) $g->firstError());
        $g = MailFlowGraph::from(['steps' => [self::start('inactive'), self::email('e1', 'Hi', 'Hello')]])->validate(['audience' => 'salpakan']);
        $this->assertTrue($g->isValid());

        // a button link must be a web address or a link word
        $g = MailFlowGraph::from(['steps' => [self::start('inactive'), self::email('e1', 'Hi', 'Hello', ['button' => 'Play', 'buttonUrl' => 'javascript:alert(1)'])]])
            ->validate(['audience' => 'salpakan']);
        $this->assertStringContainsString('button link', (string) $g->firstError());
        $g = MailFlowGraph::from(['steps' => [self::start('inactive'), self::email('e1', 'Hi', 'Hello', ['button' => 'Play', 'buttonUrl' => '{play_link}'])]])
            ->validate(['audience' => 'salpakan']);
        $this->assertTrue($g->isValid());

        // nothing may follow a check: its next steps go inside its paths
        $g = MailFlowGraph::from(['steps' => [self::start('inactive'), self::email('e1', 'Hi', 'Hello'),
            self::check('c1', 'opened', 2, [], []), self::email('e2', 'Again', 'Hello')]])->validate(['audience' => 'salpakan']);
        $this->assertFalse($g->isValid());
        $this->assertSame('c1', $g->errors()[0]['nodeId']);
    }

    public function test_a_go_to_must_land_on_a_step_and_not_loop_without_waiting(): void
    {
        $steps = [self::start('inactive'), self::email('e1', 'Hi', 'Hello'), self::check('c1', 'played_again', 0, [self::end('x1')], [
            ['id' => 'g1', 'kind' => 'goto', 'data' => ['target' => 'nope']],
        ])];
        $this->assertStringContainsString('Pick the step to go to.', (string) MailFlowGraph::from(['steps' => $steps])->validate(['audience' => 'salpakan'])->firstError());

        $steps[2]['branches'][1]['steps'][0]['data']['target'] = 'c1';
        $this->assertStringContainsString('loop with no waiting', (string) MailFlowGraph::from(['steps' => $steps])->validate(['audience' => 'salpakan'])->firstError());

        $steps[2]['branches'][1]['steps'] = [self::wait('w1', 3), ['id' => 'g1', 'kind' => 'goto', 'data' => ['target' => 'c1']]];
        $this->assertTrue(MailFlowGraph::from(['steps' => $steps])->validate(['audience' => 'salpakan'])->isValid());
    }

    public function test_unknown_settings_are_cleaned_away(): void
    {
        $g = MailFlowGraph::from(['steps' => [
            ['id' => 's1', 'kind' => 'start', 'data' => ['trigger' => 'inactive', 'days' => 99999, 'evil' => '<script>']],
            ['id' => 'bad id!', 'kind' => 'email', 'data' => ['mode' => 'whatever', 'subject' => str_repeat('x', 900), 'body' => 'Hi']],
            ['id' => 'q', 'kind' => 'hack', 'data' => []],
        ]]);
        $steps = $g->toArray()['steps'];
        $this->assertCount(2, $steps);
        $this->assertArrayNotHasKey('evil', $steps[0]['data']);
        $this->assertLessThanOrEqual(365, $steps[0]['data']['days']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $steps[1]['id']);
        $this->assertSame('write', $steps[1]['data']['mode']);
        $this->assertLessThanOrEqual(300, mb_strlen($steps[1]['data']['subject']));
    }

    public function test_words_fill_in_with_their_fallbacks(): void
    {
        $values = ['first_name' => 'Ana', 'town' => '', 'dashboard_link' => 'https://touristguide.test/dashboard'];
        $this->assertSame('Hi Ana', MailFlowSender::fill('Hi {first_name|there}', $values));
        $this->assertSame('in your area', MailFlowSender::fill('in {town|your area}', $values));
        $this->assertSame('Go: https://touristguide.test/dashboard', MailFlowSender::fill('Go: {business_link|{dashboard_link}}', $values));
        $this->assertSame('Hello !', MailFlowSender::fill('Hello {unknown}!', $values));
    }

    public function test_an_email_is_rendered_safely_with_counted_links_and_an_unsubscribe(): void
    {
        $step = self::email('e1', 'Welcome {first_name|there}', "Hi **{first_name}**,\n\n- one\n- two\n\nSee [our guide](https://touristguide.test/guide) or https://touristguide.test/x.\n\n<script>alert(1)</script>",
            ['button' => 'Open', 'buttonUrl' => '{site_link}'])['data'];
        $values = MailFlowSender::values('touristguide', null, ['first_name' => 'Ana']);
        $settings = MailFlows::settings('touristguide');
        $settings['postalAddress'] = 'Makati City';
        $token = str_repeat('a', 32);

        $mail = MailFlowSender::render('touristguide', $step, $values, $token, $settings);
        $this->assertSame('Welcome Ana', $mail['subject']);
        $this->assertStringContainsString('<strong>Ana</strong>', $mail['html']);
        $this->assertStringContainsString('<li style="margin:0 0 6px">one</li>', $mail['html']);
        $this->assertStringNotContainsString('<script>', $mail['html']);
        $this->assertStringContainsString('&lt;script&gt;', $mail['html']);
        $this->assertStringContainsString('Makati City', $mail['html']);
        // every link is counted, signed, and the unsubscribe + open pixel carry the token
        $sig = MailFlowSender::sign($token, 'https://touristguide.test/guide');
        $this->assertStringContainsString(e(route('mailflow.click', ['t' => $token, 'u' => 'https://touristguide.test/guide', 's' => $sig])), $mail['html']);
        $this->assertStringContainsString(e(route('mailflow.unsubscribe', ['t' => $token])), $mail['html']);
        $this->assertStringContainsString(e(route('mailflow.open', ['t' => $token])), $mail['html']);
        $this->assertStringContainsString('Unsubscribe: ' . route('mailflow.unsubscribe', ['t' => $token]), $mail['text']);

        // a preview (no token) shows the links as they are and no pixel
        $preview = MailFlowSender::render('touristguide', $step, $values, null, $settings);
        $this->assertStringContainsString('href="https://touristguide.test/guide"', $preview['html']);
        $this->assertStringNotContainsString('mail-open', $preview['html']);
    }

    public function test_salpakan_calls_players_by_their_username(): void
    {
        $values = MailFlowSender::values('salpakan', null, []);
        $this->assertArrayHasKey('play_link', $values);
        $c = MailFlows::contact('salpakan', 'Kapitan@Example.test', 'KapitanTikbalang', ['games_played' => '40']);
        $this->assertSame('kapitan@example.test', $c->email);
        $values = MailFlowSender::values('salpakan', $c);
        $this->assertSame('KapitanTikbalang', $values['first_name']);
        $this->assertSame('40', $values['games_played']);
    }
}
