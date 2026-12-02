<?php

namespace Tests\Feature\Meet;

use App\Models\MeetClip;
use App\Models\MeetRecording;
use App\Models\StudioMedia;
use App\Models\StudioProject;
use Illuminate\Support\Facades\Http;

class MeetRecordingPagesTest extends MeetTestCase
{
    use MakesMeetRecordings;

    public function test_the_list_page_and_json_show_only_the_admins_own_recordings(): void
    {
        $mine = $this->recording(['title' => 'My Friday episode', 'transcriptStatus' => 'done', 'aiStatus' => 'running']);
        MeetClip::create(['recordingId' => $mine->id, 'usersId' => $mine->usersId, 'startSec' => 1, 'endSec' => 30, 'title' => 'A', 'source' => 'ai', 'status' => 'made', 'delete_status' => 'active']);
        MeetClip::create(['recordingId' => $mine->id, 'usersId' => $mine->usersId, 'startSec' => 40, 'endSec' => 70, 'title' => 'B', 'source' => 'ai', 'status' => 'idea', 'delete_status' => 'active']);
        MeetClip::create(['recordingId' => $mine->id, 'usersId' => $mine->usersId, 'startSec' => 80, 'endSec' => 90, 'title' => 'gone', 'source' => 'ai', 'status' => 'idea', 'delete_status' => 'deleted']);
        $other = $this->admin('other@example.test');
        $this->recording(['title' => 'Someone else\'s talk'], null, $other);
        $this->recording(['title' => 'Removed one', 'delete_status' => 'deleted']);

        $this->actingAs($this->admin())->get(route('meet-recordings.index'))->assertOk()
            ->assertSee('Recordings & clips', false)->assertSee('My Friday episode')
            ->assertDontSee('Someone else')->assertDontSee('Removed one');

        $rows = $this->actingAs($this->admin())->getJson(route('meet-recordings.data'))->assertOk()->assertJsonPath('success', true)->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('My Friday episode', $rows[0]['title']);
        $this->assertSame(['done', 'running', 2, 1], [$rows[0]['transcriptStatus'], $rows[0]['aiStatus'], $rows[0]['clips'], $rows[0]['made']]);
        $this->assertSame('Friday Tech Talks', $rows[0]['room']['title']);
        $this->assertSame(route('meet-recording.show', ['id' => $mine->id]), $rows[0]['url']);

        $this->get(route('meet-recordings.index'))->assertOk(); // still signed in
        auth()->logout();
        $this->get(route('meet-recordings.index'))->assertRedirect();
    }

    public function test_the_recording_page_and_its_data(): void
    {
        $this->claude();
        $audio = $this->audio();
        $rec = $this->recording(['audioMediaId' => $audio->id, 'transcript' => json_encode($this->transcript(3)), 'transcriptStatus' => 'done', 'transcriptSource' => 'openai',
            'notes' => json_encode(['title' => 'Notes', 'chapters' => []])]);
        MeetClip::create(['recordingId' => $rec->id, 'usersId' => $rec->usersId, 'startSec' => 10, 'endSec' => 40, 'title' => 'Hook clip', 'hook' => 'Big *idea*', 'source' => 'ai', 'status' => 'idea', 'score' => 8, 'delete_status' => 'active']);

        $html = $this->actingAs($this->admin())->get(route('meet-recording.show', ['id' => $rec->id]))->assertOk()->getContent();
        $this->assertStringContainsString('meet-app/js/meet-recording.js?v=', $html);
        $this->assertStringContainsString('studio-app/js/studio-core.js', $html);
        $this->assertStringContainsString('meta name="csrf-token"', $html);
        $this->assertStringContainsString('Episode 1: AI for small business', $html);

        $d = $this->actingAs($this->admin())->getJson(route('meet-recording.data', ['id' => $rec->id]))->assertOk()->json('data');
        $this->assertSame(['id', 'title', 'status', 'error', 'startedAtMs', 'durationMs', 'date', 'width', 'height', 'transcriptSource', 'transcriptStatus', 'transcriptError', 'aiStatus', 'aiError', 'isPublic', 'publicUrl', 'embed'], array_keys($d['recording']));
        $this->assertSame(route('studio-media.file', ['id' => $rec->mediaId]), $d['video']['url']);
        $this->assertSame($audio->id, $d['audio']['id']);
        $this->assertSame(['p-ana' => 'Ana', 'p-ben' => 'Ben'], $d['speakers']['names']);
        $this->assertSame([[0, ['p-ana' => [0, 0, 0.5, 1], 'p-ben' => [0.5, 0, 0.5, 1]]]], $d['layout']);
        $this->assertCount(3, $d['transcript']);
        $this->assertSame('Notes', $d['notes']['title']);
        $this->assertSame('Hook clip', $d['clips'][0]['title']);
        $this->assertSame($this->brand()->id, $d['room']['brandId']);
        $this->assertSame($this->brand()->themeId, $d['themeId']);
        $this->assertSame(route('studio-scheduler.index', ['media' => $rec->mediaId, 'brand' => $this->brand()->id]), $d['links']['scheduler']);
        $this->assertSame(route('studio-editor.save'), $d['links']['editorSave']);
        $this->assertSame(route('studio-project.create'), $d['links']['projectCreate']);
        $this->assertSame(route('studio-upload.start'), $d['studio']['routes']['uploadStart']);
        $this->assertStringEndsWith('studio-app/vendor/mediabunny.min.js', $d['studio']['mediabunnyUrl']);
        $this->assertSame(['text' => true, 'transcribe' => 'captions', 'transcribeSetting' => 'auto'], $d['ai']);
        $this->assertSame(180, $d['reel']['maxSeconds']);

        // someone else's recording
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->getJson(route('meet-recording.data', ['id' => $rec->id]))->assertNotFound();
        $this->actingAs($other)->get(route('meet-recording.show', ['id' => $rec->id]))->assertRedirect(route('meet-recordings.index'));
        $this->actingAs($other)->postJson(route('meet-recording.action'), ['id' => $rec->id, 'action' => 'rename', 'title' => 'Mine now'])->assertNotFound();
        $this->assertSame('Episode 1: AI for small business', $rec->fresh()->title);
    }

    public function test_actions_queue_rename_publish_and_remove(): void
    {
        $rec = $this->recording();
        $as = $this->actingAs($this->admin());
        $url = route('meet-recording.action');

        // findClips needs a transcript (and an AI key)
        $as->postJson($url, ['id' => $rec->id, 'action' => 'findClips'])->assertStatus(422)->assertJsonPath('message', 'Make the transcript first.');
        $as->postJson($url, ['id' => $rec->id, 'action' => 'transcribe'])->assertOk()->assertJsonPath('data.transcriptStatus', 'queued');
        $rec->update(['transcript' => json_encode($this->transcript(2)), 'transcriptStatus' => 'done']);
        $as->postJson($url, ['id' => $rec->id, 'action' => 'findClips'])->assertStatus(422)->assertJsonPath('message', 'Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
        $this->claude();
        $as->postJson($url, ['id' => $rec->id, 'action' => 'findClips'])->assertOk();
        $this->assertSame('queued', $rec->fresh()->aiStatus);
        $as->postJson($url, ['id' => $rec->id, 'action' => 'bogus'])->assertStatus(422);

        $as->postJson($url, ['id' => $rec->id, 'action' => 'rename', 'title' => ''])->assertStatus(422);
        $as->postJson($url, ['id' => $rec->id, 'action' => 'rename', 'title' => 'Episode 2'])->assertOk();
        $this->assertSame('Episode 2', $rec->fresh()->title);

        $pub = $as->postJson($url, ['id' => $rec->id, 'action' => 'public'])->assertOk()->json('data');
        $token = $rec->fresh()->publicToken;
        $this->assertSame(32, strlen($token));
        $this->assertSame(route('meet-public.episode', ['e' => $token]), $pub['publicUrl']);
        $this->assertStringContainsString('<iframe src="' . e(route('meet-public.episode', ['e' => $token]) . '&embed=1') . '"', $pub['embed']);
        $as->postJson($url, ['id' => $rec->id, 'action' => 'private'])->assertOk()->assertJsonPath('data.isPublic', false);
        $this->assertFalse($rec->fresh()->isPublic);
        // the same link comes back when it is made public again
        $as->postJson($url, ['id' => $rec->id, 'action' => 'public'])->assertOk();
        $this->assertSame($token, $rec->fresh()->publicToken);

        // transcribe with nothing to transcribe
        $empty = $this->recording(['mediaId' => null]);
        $as->postJson($url, ['id' => $empty->id, 'action' => 'transcribe'])->assertStatus(422);
        $as->postJson($url, ['id' => $empty->id, 'action' => 'public'])->assertStatus(422);

        $clip = MeetClip::create(['recordingId' => $rec->id, 'usersId' => $rec->usersId, 'startSec' => 1, 'endSec' => 30, 'title' => 'A', 'source' => 'ai', 'status' => 'idea', 'delete_status' => 'active']);
        $as->postJson($url, ['id' => $rec->id, 'action' => 'delete'])->assertOk()->assertJsonPath('data.redirect', route('meet-recordings.index'));
        $this->assertSame('deleted', $rec->fresh()->delete_status);
        $this->assertSame('deleted', $clip->fresh()->delete_status);
        // the video stays in the library
        $this->assertSame('active', StudioMedia::find($rec->mediaId)->delete_status);
    }

    public function test_show_notes_are_written_on_request(): void
    {
        $this->claude();
        $rec = $this->recording(['transcript' => json_encode($this->transcript(6)), 'transcriptStatus' => 'done']);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->claudeSays('{"title": "Pricing talk", "summary": "S", "description": "About pricing.", "chapters": [{"start": "00:00", "title": "Intro"}, {"start": "00:30", "title": "Pricing"}], "takeaways": ["Charge more"], "quotes": [], "tags": ["pricing"]}'))
            ->push(['error' => ['message' => 'Overloaded']], 529)]);

        $res = $this->actingAs($this->admin())->postJson(route('meet-recording.action'), ['id' => $rec->id, 'action' => 'notes'])->assertOk();

        $this->assertSame("About pricing.\n\nChapters\n00:00 Intro\n00:30 Pricing", $res->json('data.notes.description'));
        $this->assertSame('Pricing talk', $rec->fresh()->json('notes')['title']);

        $this->actingAs($this->admin())->postJson(route('meet-recording.action'), ['id' => $rec->id, 'action' => 'notes'])
            ->assertStatus(502)->assertJsonPath('message', 'Claude answered 529: Overloaded');
    }

    public function test_clips_are_added_edited_marked_made_and_removed(): void
    {
        $rec = $this->recording(['durationMs' => 120000]);
        $as = $this->actingAs($this->admin());

        $new = $as->postJson(route('meet-clip.save'), ['recordingId' => $rec->id, 'startSec' => 12.345, 'endSec' => 42, 'title' => 'From here', 'hashtags' => 'ai, negosyo'])
            ->assertOk()->json('data');
        $this->assertSame(['manual', 'idea', 12.35, 42, '#ai #negosyo'], [$new['source'], $new['status'], $new['startSec'], $new['endSec'], $new['hashtags']]);

        $as->postJson(route('meet-clip.save'), ['recordingId' => $rec->id, 'startSec' => 50, 'endSec' => 40])->assertStatus(422)->assertJsonPath('message', 'The clip has to end after it starts.');
        $as->postJson(route('meet-clip.save'), ['recordingId' => $rec->id, 'startSec' => 100, 'endSec' => 130])->assertStatus(422);
        $as->postJson(route('meet-clip.save'), ['recordingId' => $rec->id, 'startSec' => 0, 'endSec' => 119.5 + 0.4])->assertOk();

        // an AI idea that is edited becomes the admin's own (a new AI pass keeps it)
        $idea = MeetClip::create(['recordingId' => $rec->id, 'usersId' => $rec->usersId, 'startSec' => 60, 'endSec' => 90, 'title' => 'AI', 'source' => 'ai', 'status' => 'idea', 'score' => 7, 'delete_status' => 'active']);
        $as->postJson(route('meet-clip.save'), ['recordingId' => $rec->id, 'id' => $idea->id, 'startSec' => 61, 'endSec' => 88, 'title' => 'Better title', 'hook' => 'New *hook*'])->assertOk()
            ->assertJsonPath('data.source', 'manual')->assertJsonPath('data.title', 'Better title')->assertJsonPath('data.score', 7);

        $media = $this->media('video', 900, ['source' => 'meet']);
        $project = StudioProject::create(['usersId' => $this->admin()->id, 'name' => 'Reel', 'presetKey' => 'reels', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'delete_status' => 'active']);
        $made = $as->postJson(route('meet-clip.action'), ['id' => $idea->id, 'action' => 'made', 'mediaId' => $media->id, 'projectId' => $project->id])->assertOk()->json('data');
        $this->assertSame(['made', $media->id, $project->id, route('studio-editor.index', ['id' => $project->id])], [$made['status'], $made['mediaId'], $made['projectId'], $made['editorUrl']]);

        // someone else's file, project or clip
        $other = $this->admin('other@example.test');
        $theirs = $this->media('video', 900, ['usersId' => $other->id]);
        $as->postJson(route('meet-clip.action'), ['id' => $idea->id, 'action' => 'made', 'mediaId' => $theirs->id])->assertNotFound();
        $this->actingAs($other)->postJson(route('meet-clip.action'), ['id' => $idea->id, 'action' => 'delete'])->assertNotFound();
        $this->actingAs($other)->postJson(route('meet-clip.save'), ['recordingId' => $rec->id, 'startSec' => 1, 'endSec' => 20])->assertNotFound();

        $this->actingAs($this->admin())->postJson(route('meet-clip.action'), ['id' => $idea->id, 'action' => 'delete'])->assertOk();
        $this->assertSame('deleted', $idea->fresh()->delete_status);
    }

    // ------------------------------------------------------------------
    // Public pages
    // ------------------------------------------------------------------

    private function published(array $over = [], ?\App\Models\MeetRoom $room = null): MeetRecording
    {
        $rec = $this->recording(array_merge([
            'title' => 'Pricing with Ana and Ben',
            'isPublic' => true,
            'publicToken' => \Illuminate\Support\Str::random(32),
            'transcript' => json_encode($this->transcript(3)),
            'notes' => json_encode(['title' => 'N', 'summary' => 'Ana and Ben on pricing.', 'description' => "Everything about pricing.\n\nChapters\n00:00 Intro\n00:20 Pricing", 'chapters' => [['t' => 0, 'title' => 'Intro'], ['t' => 20, 'title' => 'Pricing']], 'takeaways' => ['Charge for value'], 'quotes' => [], 'tags' => ['pricing']]),
        ], $over), $room);
        StudioMedia::where('id', $rec->mediaId)->update(['thumbPath' => 'studio/1/thumbs/t.jpg']);
        \Illuminate\Support\Facades\Storage::disk('public')->put('studio/1/thumbs/t.jpg', 'JPEGDATA');

        return $rec;
    }

    public function test_a_public_episode_page_needs_no_login_and_private_ones_are_not_found(): void
    {
        $rec = $this->published();
        $token = $rec->publicToken;

        $html = $this->get(route('meet-public.episode', ['e' => $token]))->assertOk()->getContent();
        $this->assertStringContainsString('<h1>Pricing with Ana and Ben</h1>', $html);
        $this->assertStringContainsString('src="' . e(route('meet-public.media', ['e' => $token])) . '"', $html);
        $this->assertStringContainsString('Everything about pricing.', $html);
        $this->assertStringNotContainsString('00:20 Pricing', $html); // the chapter lines are a list of their own
        $this->assertStringContainsString('data-t="20"', $html);
        $this->assertStringContainsString('Charge for value', $html);
        $this->assertStringContainsString('<summary>Transcript</summary>', $html);
        $this->assertStringContainsString('anee.io', $html); // the room's company

        $embed = $this->get(route('meet-public.episode', ['e' => $token, 'embed' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('<body class="embed">', $embed);
        $this->assertStringNotContainsString('Charge for value', $embed);

        $rec->update(['isPublic' => false]);
        $this->get(route('meet-public.episode', ['e' => $token]))->assertNotFound()->assertSee('This episode is not available');
        $this->get(route('meet-public.episode', ['e' => 'nope']))->assertNotFound();
        $this->get(route('meet-public.media', ['e' => $token]))->assertNotFound();
    }

    public function test_the_media_link_redirects_to_a_fresh_signed_file_and_serves_the_poster(): void
    {
        $rec = $this->published();
        $res = $this->get(route('meet-public.media', ['e' => $rec->publicToken]))->assertStatus(302);
        $to = $res->headers->get('Location');
        $this->assertStringContainsString('/studio-public/' . $rec->mediaId . '/', $to);
        $this->assertStringContainsString('signature=', $to);
        // the signed link plays without a login
        $this->get($to)->assertOk();

        $this->get(route('meet-public.media', ['e' => $rec->publicToken, 'part' => 'thumb']))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // a deleted recording, or one whose file is gone, is not found
        StudioMedia::where('id', $rec->mediaId)->update(['delete_status' => 'deleted']);
        $this->get(route('meet-public.media', ['e' => $rec->publicToken]))->assertNotFound();
    }

    public function test_the_series_page_lists_a_rooms_public_episodes_when_the_series_is_on(): void
    {
        $room = $this->room(['seriesToken' => str_repeat('s', 32), 'description' => 'Weekly talks for builders.', 'settings' => array_merge(\App\Models\MeetRoom::DEFAULT_SETTINGS, ['publicSeries' => true])]);
        $this->published(['title' => 'Older episode', 'startedAtMs' => self::STARTED - 86400000], $room);
        $this->published(['title' => 'Newer episode'], $room);
        $this->recording(['title' => 'Private episode'], $room);

        $html = $this->get(route('meet-public.series', ['s' => $room->seriesToken]))->assertOk()->getContent();
        $this->assertStringContainsString('Weekly talks for builders.', $html);
        $this->assertStringNotContainsString('Private episode', $html);
        $this->assertLessThan(strpos($html, 'Older episode'), strpos($html, 'Newer episode'));

        $room->update(['settings' => array_merge(\App\Models\MeetRoom::DEFAULT_SETTINGS, ['publicSeries' => false])]);
        $this->get(route('meet-public.series', ['s' => $room->seriesToken]))->assertNotFound();
        $this->get(route('meet-public.series', ['s' => 'short']))->assertNotFound();
    }
}
