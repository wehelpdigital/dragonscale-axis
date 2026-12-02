<?php

namespace Tests\Feature\Meet;

use App\Models\MeetClip;
use App\Models\MeetRecording;
use App\Models\StudioSetting;
use App\Services\Meet\MeetClipFinder;
use App\Services\Meet\MeetPost;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MeetClipFinderTest extends MeetTestCase
{
    use MakesMeetRecordings;

    private function ideas(): string
    {
        return "Here are the moments:\n```json\n" . json_encode([
            // good: 00:21 is inside line 3 (20-29.5): starts at 20, ends at the end of line 7 (69.5)
            ['start' => '00:21', 'end' => '01:08', 'title' => 'Price by value, not hours', 'hook' => 'Stop charging *per hour*', 'caption' => "Your hours are not the product.\nWhat would you charge?", 'hashtags' => 'pricing, #freelance #pricing', 'score' => 9, 'why' => 'A clear, bold tip.'],
            // overlaps the first, lower score: dropped
            ['start' => '00:40', 'end' => '01:30', 'title' => 'Overlap', 'hook' => 'Overlap', 'caption' => '', 'hashtags' => '#a', 'score' => 6, 'why' => ''],
            // too short (8 s): runs on to the first line end that makes 20 s
            ['start' => '02:00', 'end' => '02:08', 'title' => 'Finding clients', 'hook' => 'Where clients *hide*', 'caption' => 'Go where they are.', 'hashtags' => '#clients', 'score' => 7, 'why' => 'Practical.'],
            // ends before it starts: dropped
            ['start' => '02:50', 'end' => '02:40', 'title' => 'Broken', 'hook' => 'Broken', 'score' => 8],
            // past the end of the recording: dropped
            ['start' => '05:00', 'end' => '05:40', 'title' => 'Ghost', 'hook' => 'Ghost', 'score' => 10],
            // overlaps the clip already made by hand
            ['start' => '02:40', 'end' => '03:10', 'title' => 'Dup of manual', 'hook' => 'Dup', 'score' => 8],
        ]) . "\n```";
    }

    public function test_clip_ideas_are_checked_snapped_deduplicated_and_replace_old_unmade_ideas(): void
    {
        $this->claude();
        $rec = $this->recording(['transcript' => json_encode($this->transcript()), 'transcriptStatus' => 'done']);
        $base = ['recordingId' => $rec->id, 'usersId' => $rec->usersId, 'delete_status' => 'active'];
        $oldIdea = MeetClip::create($base + ['startSec' => 10, 'endSec' => 40, 'title' => 'Old idea', 'source' => 'ai', 'status' => 'idea']);
        $made = MeetClip::create($base + ['startSec' => 100, 'endSec' => 130, 'title' => 'Made reel', 'source' => 'ai', 'status' => 'made']);
        $manual = MeetClip::create($base + ['startSec' => 160, 'endSec' => 189.5, 'title' => 'Mine', 'source' => 'manual', 'status' => 'idea']);
        Http::fake(['api.anthropic.com/v1/messages' => Http::response($this->claudeSays($this->ideas()))]);

        $clips = MeetClipFinder::clips($rec);

        $this->assertSame(['Price by value, not hours', 'Finding clients'], array_map(fn ($c) => $c->title, $clips));
        $this->assertSame([20.0, 69.5], [$clips[0]->startSec, $clips[0]->endSec]);
        $this->assertSame('Stop charging *per hour*', $clips[0]->hook);
        $this->assertSame('#pricing #freelance', $clips[0]->hashtags);
        $this->assertSame(9, $clips[0]->score);
        $this->assertSame('A clear, bold tip.', $clips[0]->reason);
        $this->assertSame(['ai', 'idea'], [$clips[0]->source, $clips[0]->status]);
        $this->assertSame([120.0, 149.5], [$clips[1]->startSec, $clips[1]->endSec]);

        $this->assertSame('deleted', $oldIdea->fresh()->delete_status);
        $this->assertSame('active', $made->fresh()->delete_status);
        $this->assertSame('active', $manual->fresh()->delete_status);
        $this->assertSame(4, MeetClip::active()->where('recordingId', $rec->id)->count());

        Http::assertSent(function (Request $r) {
            $user = $r['messages'][0]['content'];

            return str_contains($r['system'], 'Reels') && str_contains($r['system'], '20 to 75 seconds')
                && str_contains($user, '[00:00] Ana: Line 1 about pricing') && str_contains($user, '[03:10] Ben: Line 20');
        });
    }

    public function test_long_transcripts_are_read_in_forty_minute_windows(): void
    {
        $this->claude();
        $lines = [];
        for ($i = 0; $i < 600; $i++) { // 100 minutes, a line every 10 s
            $lines[] = ['s' => $i * 10.0, 'e' => $i * 10 + 9, 'text' => 'Talking point ' . $i, 'speaker' => 'Ana'];
        }
        $rec = $this->recording(['transcript' => json_encode($lines), 'durationMs' => 6000 * 1000]);
        $asked = [];
        Http::fake(function (Request $r) use (&$asked) {
            $asked[] = $r['messages'][0]['content'];
            preg_match('/from (\d+):(\d+)/', $r['messages'][0]['content'], $m);
            $from = (int) $m[1] * 60;

            return Http::response($this->claudeSays(json_encode([['start' => sprintf('%02d:%02d', intdiv($from + 30, 60), ($from + 30) % 60), 'end' => sprintf('%02d:%02d', intdiv($from + 70, 60), ($from + 70) % 60), 'title' => 'At ' . $from, 'hook' => 'Hook', 'score' => 5]])));
        });

        $clips = MeetClipFinder::clips($rec);

        $this->assertCount(3, $asked); // 0-40, 40-80, 80-100 minutes
        $this->assertStringContainsString('part 1 of 3', $asked[0]);
        $this->assertStringContainsString('[39:50] Ana: Talking point 239', $asked[0]);
        $this->assertStringNotContainsString('[40:00]', $asked[0]);
        $this->assertStringContainsString('from 80:00 to 100:00', $asked[2]);
        $this->assertSame([30.0, 2430.0, 4830.0], collect($clips)->pluck('startSec')->sort()->values()->all());
    }

    public function test_snapping_keeps_clips_between_20_and_75_seconds(): void
    {
        $seg = $this->transcript();
        // inside a line: back to its start; the end to the end of its line
        $this->assertSame([30.0, 59.5], MeetClipFinder::snap($seg, 33, 55, 200));
        // too long: ends on the last line end that fits in 75 s
        $this->assertSame([0.0, 69.5], MeetClipFinder::snap($seg, 0, 120, 200));
        // inside the recording
        $this->assertSame([180.0, 199.5], MeetClipFinder::snap($seg, 181, 199, 199.5));
        $this->assertNull(MeetClipFinder::idea(['start' => '00:10', 'end' => '00:05', 'title' => 'x'], $seg, 200));
        $this->assertNull(MeetClipFinder::idea(['start' => '04:00', 'end' => '04:30', 'title' => 'x'], $seg, 200));
        $this->assertSame('#AI #Negosyo #tips', MeetClipFinder::hashtags(['#AI', 'Negosyo', '#tips', '#ai']));
    }

    public function test_show_notes_get_checked_chapters_and_a_youtube_description(): void
    {
        $this->claude();
        $rec = $this->recording(['transcript' => json_encode($this->transcript())]);
        $answer = "Sure! Here are the notes:\n```json\n" . json_encode([
            'title' => 'AI for small business: pricing and clients',
            'summary' => 'Ana and Ben talk about pricing.',
            'description' => "In this episode we talk about pricing.\n\n00:00 Intro\n01:00 Pricing\n\nTell us in the comments!",
            'chapters' => [
                ['start' => '01:00', 'title' => 'Pricing by value'],
                ['start' => '00:05', 'title' => 'Intro'],
                ['start' => '01:04', 'title' => 'Too close'],
                ['start' => '02:30', 'title' => 'Finding clients'],
                ['start' => '09:00', 'title' => 'Past the end'],
            ],
            'takeaways' => ['Charge for value.', '', 'Go where your clients are.'],
            'quotes' => [['start' => '00:45', 'text' => '"Your hours are not the product."', 'speaker' => ''], ['text' => 'No time given', 'speaker' => 'Ben']],
            'tags' => ['#pricing', 'freelancing', 'Pricing', 'small business'],
        ]) . "\n```";
        Http::fake(['api.anthropic.com/*' => Http::response($this->claudeSays($answer))]);

        $notes = MeetClipFinder::notes($rec);

        $this->assertSame('AI for small business: pricing and clients', $notes['title']);
        $this->assertSame([['t' => 0, 'title' => 'Intro'], ['t' => 60.0, 'title' => 'Pricing by value'], ['t' => 150.0, 'title' => 'Finding clients']], $notes['chapters']);
        $this->assertSame("In this episode we talk about pricing.\n\nTell us in the comments!\n\nChapters\n00:00 Intro\n01:00 Pricing by value\n02:30 Finding clients", $notes['description']);
        $this->assertSame(['Charge for value.', 'Go where your clients are.'], $notes['takeaways']);
        $this->assertSame(['t' => 45.0, 'text' => 'Your hours are not the product.', 'speaker' => 'Ana'], $notes['quotes'][0]);
        $this->assertSame(['t' => null, 'text' => 'No time given', 'speaker' => 'Ben'], $notes['quotes'][1]);
        $this->assertSame(['pricing', 'freelancing', 'small business'], $notes['tags']);
    }

    public function test_notes_need_a_transcript_and_a_json_object(): void
    {
        $this->claude();
        $rec = $this->recording();
        try {
            MeetClipFinder::notes($rec);
            $this->fail('Notes without a transcript.');
        } catch (RuntimeException $e) {
            $this->assertSame('Make the transcript first.', $e->getMessage());
        }
        $rec->update(['transcript' => json_encode($this->transcript())]);
        Http::fake(['api.anthropic.com/*' => Http::response($this->claudeSays('[1, 2, 3]'))]);
        $this->expectExceptionMessage('The AI did not give usable show notes.');
        MeetClipFinder::notes($rec->fresh());
    }

    // ------------------------------------------------------------------
    // MeetPost::run (meet:run)
    // ------------------------------------------------------------------

    private function fakeClaudeForClipsAndNotes(): void
    {
        Http::fake(function (Request $r) {
            if (str_contains($r['system'], 'show notes')) {
                return Http::response($this->claudeSays(json_encode(['title' => 'Notes title', 'summary' => 'S', 'description' => 'D', 'chapters' => [['start' => '00:00', 'title' => 'Intro']], 'takeaways' => ['T'], 'quotes' => [], 'tags' => ['x']])));
            }

            return Http::response($this->claudeSays(json_encode([['start' => '00:00', 'end' => '00:30', 'title' => 'Opening', 'hook' => 'Hi', 'score' => 7]])));
        });
    }

    public function test_run_transcribes_then_finds_clips_and_writes_notes(): void
    {
        $this->claude();
        $rec = $this->recording(['transcriptStatus' => 'queued', 'durationMs' => 40000]);
        $this->caption($rec, 0.5, 12, 'Welcome to Friday Tech Talks, today we talk pricing');
        $this->caption($rec, 13, 30, 'Thanks Ana, glad to be here and talk about clients', 'Ben', 'p-ben');
        $this->fakeClaudeForClipsAndNotes();

        MeetPost::run();

        $rec->refresh();
        $this->assertSame('done', $rec->transcriptStatus);
        $this->assertSame('captions', $rec->transcriptSource);
        $this->assertCount(2, $rec->json('transcript'));
        $this->assertSame('done', $rec->aiStatus);
        $this->assertNull($rec->aiError);
        $this->assertSame('Notes title', $rec->json('notes')['title']);
        $this->assertSame(['Opening'], MeetClip::active()->where('recordingId', $rec->id)->pluck('title')->all());
    }

    public function test_run_leaves_the_ai_alone_when_the_room_or_settings_turn_auto_clips_off(): void
    {
        $this->claude();
        $room = $this->room(['settings' => array_merge(\App\Models\MeetRoom::DEFAULT_SETTINGS, ['autoClips' => false])]);
        $rec = $this->recording(['transcriptStatus' => 'queued'], $room);
        $this->caption($rec, 1, 5, 'Hello');
        Http::fake();

        MeetPost::run();
        $this->assertSame(['done', 'none'], [$rec->fresh()->transcriptStatus, $rec->fresh()->aiStatus]);

        StudioSetting::put('meet.ai.autoClips', '0');
        $other = $this->recording(['transcriptStatus' => 'queued']);
        $this->caption($other, 1, 5, 'Hello again');
        MeetPost::run();
        $this->assertSame(['done', 'none'], [$other->fresh()->transcriptStatus, $other->fresh()->aiStatus]);
        Http::assertNothingSent();
    }

    public function test_run_records_failures_and_requeues_stuck_jobs(): void
    {
        // no key and no captions: the transcript fails with a message for the admin
        $failing = $this->recording(['transcriptStatus' => 'queued']);
        MeetPost::run();
        $failing->refresh();
        $this->assertSame('failed', $failing->transcriptStatus);
        $this->assertStringContainsString('add an OpenAI or Gemini key', $failing->transcriptError);

        // a job left running for 40 minutes is taken again; one running for 5 minutes is left alone
        $stuck = $this->recording(['transcriptStatus' => 'running']);
        $this->caption($stuck, 1, 4, 'Stuck but fine');
        $busy = $this->recording(['transcriptStatus' => 'running']);
        DB::table('meet_recordings')->where('id', $stuck->id)->update(['updated_at' => now('Asia/Manila')->subMinutes(40)->format('Y-m-d H:i:s')]);
        DB::table('meet_recordings')->where('id', $busy->id)->update(['updated_at' => now('Asia/Manila')->subMinutes(5)->format('Y-m-d H:i:s')]);
        $aiStuck = $this->recording(['aiStatus' => 'running', 'transcript' => json_encode($this->transcript())]);
        DB::table('meet_recordings')->where('id', $aiStuck->id)->update(['updated_at' => now('Asia/Manila')->subMinutes(31)->format('Y-m-d H:i:s')]);

        MeetPost::run();

        $this->assertSame('done', $stuck->fresh()->transcriptStatus);
        $this->assertSame('running', $busy->fresh()->transcriptStatus);
        // re-queued and run: with no AI key it fails, with the reason
        $aiStuck->refresh();
        $this->assertSame('failed', $aiStuck->aiStatus);
        $this->assertStringContainsString('Add an AI key', $aiStuck->aiError);
    }

    public function test_one_transcript_per_run_oldest_first(): void
    {
        $a = $this->recording(['transcriptStatus' => 'queued']);
        $b = $this->recording(['transcriptStatus' => 'queued']);
        $this->caption($a, 1, 3, 'First');
        $this->caption($b, 1, 3, 'Second');
        DB::table('meet_recordings')->where('id', $b->id)->update(['updated_at' => now('Asia/Manila')->subMinutes(3)->format('Y-m-d H:i:s')]);

        MeetPost::run();
        $this->assertSame(['queued', 'done'], [$a->fresh()->transcriptStatus, $b->fresh()->transcriptStatus]);
        MeetPost::run();
        $this->assertSame('done', $a->fresh()->transcriptStatus);
        $this->assertSame(0, MeetRecording::where('transcriptStatus', 'queued')->count());
    }
}
