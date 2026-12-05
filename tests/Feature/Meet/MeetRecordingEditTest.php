<?php

namespace Tests\Feature\Meet;

use App\Models\MeetRecording;
use App\Models\StudioMedia;
use App\Services\Meet\MeetEdit;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** "Edit a copy" of a recording (2026-12-05): the draft, the copy, and the episode page playing it. */
class MeetRecordingEditTest extends MeetTestCase
{
    use MakesMeetRecordings;

    private function edit(array $over = []): array
    {
        return array_merge([
            'version' => 1,
            'cuts' => [['s' => 10, 'e' => 20]],
            'mutes' => [],
            'blurs' => [],
        ], $over);
    }

    private function save(MeetRecording $rec, $edit)
    {
        return $this->actingAs($this->admin())->postJson(route('meet-recording-edit.save'), ['id' => $rec->id, 'edit' => $edit]);
    }

    public function test_the_editor_page_renders_for_the_owner_only(): void
    {
        $rec = $this->recording();

        $html = $this->actingAs($this->admin())->get(route('meet-recording-edit.index', ['id' => $rec->id]))->assertOk()->getContent();
        $this->assertStringContainsString('meet-app/js/meet-recording-edit.js?v=', $html);
        $this->assertStringContainsString('meet-app/css/meet-recording-edit.css?v=', $html);
        $this->assertStringContainsString('studio-app/js/studio-core.js', $html);
        $this->assertStringContainsString('window.MEET_EDIT', $html);
        $this->assertStringContainsString('id="meetEdit"', $html);
        $this->assertStringContainsString('Episode 1: AI for small business', $html);
        $this->assertStringContainsString(str_replace('/', '\/', route('meet-recording-edit.save')), $html); // in window.MEET_EDIT
        $this->assertStringNotContainsString('meet-core.js', $html); // the meeting room's scripts are not loaded

        $this->actingAs($this->admin('other@example.test'))->get(route('meet-recording-edit.index', ['id' => $rec->id]))->assertRedirect(route('meet-recordings.index'));
        auth()->logout();
        $this->get(route('meet-recording-edit.index', ['id' => $rec->id]))->assertRedirect();
    }

    public function test_the_recording_page_links_the_editor_and_its_data_carries_the_edit(): void
    {
        $rec = $this->recording();
        $html = $this->actingAs($this->admin())->get(route('meet-recording.show', ['id' => $rec->id]))->assertOk()->getContent();
        $this->assertStringContainsString('id="mrEditCopy"', $html);
        $this->assertStringContainsString('href="' . e(route('meet-recording-edit.index', ['id' => $rec->id])) . '"', $html);
        $this->assertStringContainsString('id="mrEditedCard"', $html);

        $d = $this->actingAs($this->admin())->getJson(route('meet-recording.data', ['id' => $rec->id]))->assertOk()->json('data');
        $this->assertNull($d['edit']);
        $this->assertNull($d['editedMedia']);
        $this->assertFalse($d['episodeUsesEdit']);
        $this->assertSame(200.0, (float) $d['lengthSec']);
        $this->assertSame(route('meet-recording-edit.index', ['id' => $rec->id]), $d['links']['edit']);
        $this->assertNull($d['links']['editedScheduler']);
    }

    public function test_the_draft_autosaves_tidied(): void
    {
        $rec = $this->recording();
        $res = $this->save($rec, [
            'cuts' => [['s' => 50, 'e' => 60], ['s' => 10.12345, 'e' => 20], ['s' => 15, 'e' => 30], ['s' => 30, 'e' => 31]],
            'mutes' => [['s' => 70, 'e' => 75]],
            'blurs' => [
                ['id' => 'later', 's' => 100, 'e' => 120, 'x' => 0.5, 'y' => 0.5, 'w' => 0.5, 'h' => 0.5, 'style' => 'pixelate', 'strength' => 1, 'label' => '  Their   screen  '],
                ['id' => 'b1', 's' => 5, 'e' => 15, 'x' => 0, 'y' => 0, 'w' => 0.25, 'h' => 0.2, 'style' => 'blur', 'strength' => 0.4],
            ],
            'updatedAt' => 'ignored',
        ])->assertOk()->assertJsonPath('success', true);

        $edit = $res->json('data.edit');
        $this->assertSame([['s' => 10.123, 'e' => 31], ['s' => 50, 'e' => 60]], $edit['cuts']); // overlapping and touching cuts joined
        $this->assertSame([['s' => 70, 'e' => 75]], $edit['mutes']);
        $this->assertSame(['b1', 'later'], array_column($edit['blurs'], 'id')); // by start
        $this->assertSame('Their screen', $edit['blurs'][1]['label']);
        $this->assertSame('pixelate', $edit['blurs'][1]['style']);
        $this->assertArrayNotHasKey('label', $edit['blurs'][0]);
        $this->assertSame(1, $edit['version']);
        $this->assertSame('2026-11-25 10:00:00', $edit['updatedAt']);
        $this->assertEqualsWithDelta(200 - 20.877 - 10, $res->json('data.keptSec'), 0.001);
        $this->assertSame($edit, $rec->fresh()->json('edit'));

        // JSON text is fine too (the page's last save on leaving is a form post)
        $this->save($rec, json_encode(['cuts' => [['s' => 1, 'e' => 2]]]))->assertOk();
        $this->assertSame([['s' => 1, 'e' => 2]], $rec->fresh()->json('edit')['cuts']);
        $this->assertSame([], $rec->fresh()->json('edit')['blurs']);

        // the data the pages read
        $d = $this->actingAs($this->admin())->getJson(route('meet-recording.data', ['id' => $rec->id]))->json('data');
        $this->assertSame([['s' => 1, 'e' => 2]], $d['edit']['cuts']);
    }

    public function test_bad_edits_are_refused_with_a_plain_message(): void
    {
        $rec = $this->recording(); // 200 s
        $box = ['s' => 1, 'e' => 2, 'x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.2];
        $cases = [
            ['nope', 'The edit is not in the right shape.'],
            [[['s' => 1, 'e' => 2]], 'The edit is not in the right shape.'],
            [['cuts' => 'all of it'], 'The edit\'s cuts must be a list.'],
            [['cuts' => ['a' => ['s' => 1, 'e' => 2]]], 'The edit\'s cuts must be a list.'],
            [['cuts' => array_fill(0, 501, ['s' => 1, 'e' => 2])], 'An edit can have at most 500 of each kind (501 cuts were sent).'],
            [['cuts' => [['s' => -1, 'e' => 2]]], 'Cut 1 starts before the recording does.'],
            [['cuts' => [['s' => 5, 'e' => 5]]], 'Cut 1 has to end after it starts.'],
            [['cuts' => [['s' => 5]]], 'Cut 1 needs a start and an end.'],
            [['mutes' => [['s' => 1, 'e' => 2], ['s' => 190, 'e' => 200.6]]], 'Muted part 2 ends after the recording does (03:20).'],
            [['cuts' => [['s' => 0, 'e' => 199.5]]], 'The cuts leave nothing of the recording. Keep at least a second.'],
            [['blurs' => [array_merge($box, ['w' => 0.01])]], 'Blur 1\'s box is too small. Make it bigger.'],
            [['blurs' => [array_merge($box, ['x' => 0.9, 'w' => 0.2])]], 'Blur 1\'s box goes off the picture.'],
            [['blurs' => [array_merge($box, ['y' => -0.2])]], 'Blur 1\'s box goes off the picture.'],
            [['blurs' => [['s' => 1, 'e' => 2, 'x' => 0.1]]], 'Blur 1 has no box on the picture.'],
            [['blurs' => [array_merge($box, ['style' => 'emoji'])]], 'Blur 1 has to be a blur or pixelate.'],
            [['blurs' => [array_merge($box, ['strength' => 2])]], 'Blur 1\'s strength has to be between 0 and 1.'],
            [['blurs' => [array_merge($box, ['e' => 500])]], 'Blur 1 ends after the recording does (03:20).'],
        ];
        foreach ($cases as [$edit, $message]) {
            $this->save($rec, $edit)->assertStatus(422)->assertJsonPath('success', false)->assertJsonPath('message', $message);
        }
        $this->assertNull($rec->fresh()->edit);

        // half a second past the end is fine (the clock and the file rarely agree to the frame); duplicate ids are replaced
        $res = $this->save($rec, ['cuts' => [['s' => 190, 'e' => 200.4]], 'blurs' => [array_merge($box, ['id' => 'same']), array_merge($box, ['id' => 'same', 's' => 3, 'e' => 4]), array_merge($box, ['id' => 'bad id!'])]])->assertOk();
        $ids = array_column($res->json('data.edit.blurs'), 'id');
        $this->assertCount(3, array_unique($ids));
        $this->assertContains('same', $ids);
        $this->assertNotContains('bad id!', $ids);
    }

    public function test_only_the_owner_can_save_or_link(): void
    {
        $rec = $this->recording();
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->postJson(route('meet-recording-edit.save'), ['id' => $rec->id, 'edit' => $this->edit()])->assertNotFound();
        $this->actingAs($other)->postJson(route('meet-recording.action'), ['id' => $rec->id, 'action' => 'useEdit', 'on' => 1])->assertNotFound();
        $this->assertNull($rec->fresh()->edit);

        // someone else's file cannot become my copy
        $theirs = $this->media('video', 900, ['usersId' => $other->id]);
        $this->actingAs($this->admin())->postJson(route('meet-recording.action'), ['id' => $rec->id, 'action' => 'edited', 'mediaId' => $theirs->id])->assertNotFound()
            ->assertJsonPath('message', 'That file is not in your library.');
        $this->assertNull($rec->fresh()->editedMediaId);
    }

    public function test_the_copy_is_linked_shown_on_the_episode_page_and_unlinked(): void
    {
        $rec = $this->recording();
        $as = $this->actingAs($this->admin());
        $url = route('meet-recording.action');
        $this->save($rec, $this->edit(['blurs' => [['id' => 'b1', 's' => 1, 'e' => 5, 'x' => 0, 'y' => 0, 'w' => 0.3, 'h' => 0.3, 'style' => 'blur', 'strength' => 0.6]]]))->assertOk();

        // not yet made: the switch cannot go on, other files are refused
        $as->postJson($url, ['id' => $rec->id, 'action' => 'useEdit', 'on' => 1])->assertStatus(422)->assertJsonPath('message', 'Make the edited copy first.');
        $photo = $this->media('image', 300);
        $as->postJson($url, ['id' => $rec->id, 'action' => 'edited', 'mediaId' => $photo->id])->assertNotFound();
        $uploading = $this->media('video', 300, ['status' => 'uploading']);
        $as->postJson($url, ['id' => $rec->id, 'action' => 'edited', 'mediaId' => $uploading->id])->assertNotFound();
        $as->postJson($url, ['id' => $rec->id, 'action' => 'edited'])->assertNotFound();

        $copy = $this->media('video', 1200, ['source' => 'meet', 'name' => 'Episode 1 (edited).mp4', 'width' => 1920, 'height' => 1080, 'durationMs' => 190000, 'thumbPath' => 'studio/1/thumbs/copy.jpg']);
        $made = $as->postJson($url, ['id' => $rec->id, 'action' => 'edited', 'mediaId' => $copy->id, 'edit' => $this->edit(['cuts' => [['s' => 10, 'e' => 20]]])])
            ->assertOk()->assertJsonPath('message', 'The edited copy is saved')->json('data');
        $fresh = $rec->fresh();
        $this->assertSame($copy->id, $fresh->editedMediaId);
        $this->assertNotNull($fresh->editedAt);
        $this->assertFalse($fresh->episodeUsesEdit);
        $this->assertSame([['s' => 10, 'e' => 20]], $copy->fresh()->meta['meetCuts']); // the cuts it was made with
        $this->assertSame($rec->id, $copy->fresh()->meta['meetRecordingId']);
        $this->assertSame(['id', 'url', 'downloadUrl', 'durationMs', 'thumb', 'sizeBytes', 'name', 'width', 'height'], array_keys($made['editedMedia']));
        $this->assertSame([$copy->id, route('studio-media.file', ['id' => $copy->id]), route('studio-media.file', ['id' => $copy->id, 'download' => 1]), 190000, 1200],
            [$made['editedMedia']['id'], $made['editedMedia']['url'], $made['editedMedia']['downloadUrl'], $made['editedMedia']['durationMs'], $made['editedMedia']['sizeBytes']]);
        $this->assertSame(route('studio-media.file', ['id' => $copy->id, 'thumb' => 1]), $made['editedMedia']['thumb']);

        $d = $as->getJson(route('meet-recording.data', ['id' => $rec->id]))->json('data');
        $this->assertSame($copy->id, $d['editedMedia']['id']);
        $this->assertSame('Nov 25, 2026 10:00 AM', $d['editedAt']);
        $this->assertSame(route('studio-scheduler.index', ['media' => $copy->id, 'brand' => $this->brand()->id]), $d['links']['editedScheduler']);
        $this->assertSame(route('studio-scheduler.index', ['media' => $rec->mediaId, 'brand' => $this->brand()->id]), $d['links']['scheduler']); // the original's is unchanged
        $this->assertSame($rec->mediaId, $d['video']['id']); // reels still cut from the original

        $as->postJson($url, ['id' => $rec->id, 'action' => 'useEdit', 'on' => 1])->assertOk()->assertJsonPath('data.episodeUsesEdit', true);
        $this->assertTrue($rec->fresh()->episodeUsesEdit);

        // the copy deleted from the library: the episode falls back to the original
        $copy->update(['delete_status' => 'deleted']);
        $this->assertFalse($as->getJson(route('meet-recording.data', ['id' => $rec->id]))->json('data.episodeUsesEdit'));
        $copy->update(['delete_status' => 'active']);

        $as->postJson($url, ['id' => $rec->id, 'action' => 'useEdit', 'on' => 0])->assertOk()->assertJsonPath('data.episodeUsesEdit', false);
        $as->postJson($url, ['id' => $rec->id, 'action' => 'useEdit', 'on' => 1])->assertOk();

        $dropped = $as->postJson($url, ['id' => $rec->id, 'action' => 'dropEdit'])->assertOk()->json('data');
        $this->assertNull($dropped['editedMedia']);
        $this->assertFalse($dropped['episodeUsesEdit']);
        $this->assertSame([['s' => 10, 'e' => 20]], $dropped['edit']['cuts']); // the draft stays for "Edit again"
        $fresh = $rec->fresh();
        $this->assertNull($fresh->editedMediaId);
        $this->assertNull($fresh->editedAt);
        $this->assertFalse($fresh->episodeUsesEdit);
        // nothing is deleted: the copy stays in the library, the original is untouched
        $this->assertSame('active', StudioMedia::find($copy->id)->delete_status);
        $this->assertSame('active', StudioMedia::find($rec->mediaId)->delete_status);
        $this->assertSame($rec->mediaId, $fresh->mediaId);
    }

    public function test_times_of_the_original_map_onto_the_copy(): void
    {
        $cuts = [['s' => 10.0, 'e' => 20.0], ['s' => 50.0, 'e' => 55.0]];

        $this->assertSame(5.0, MeetEdit::mapTime(5, $cuts));
        $this->assertNull(MeetEdit::mapTime(12, $cuts));
        $this->assertSame(10.0, MeetEdit::mapTime(20, $cuts)); // the first moment after a cut
        $this->assertSame(30.0, MeetEdit::mapTime(40, $cuts));
        $this->assertSame(45.0, MeetEdit::mapTime(60, $cuts));
        $this->assertSame(10.0, MeetEdit::snapTime(15, $cuts)); // inside a cut: where the cut was
        $this->assertSame(40.0, MeetEdit::snapTime(52, $cuts));
        $this->assertSame(40.0, MeetEdit::snapTime(50, $cuts));
        $this->assertSame(7.0, MeetEdit::mapTime(7, []));
        $this->assertSame(185.0, MeetEdit::keptLength($cuts, 200));
        $this->assertSame(4.0, MeetEdit::keptOf(8, 22, $cuts)); // 2 s before + 2 s after the cut

        $lines = [
            ['s' => 2.0, 'e' => 8.0, 'text' => 'Kept', 'speaker' => 'Ana'],
            ['s' => 11.0, 'e' => 19.0, 'text' => 'Inside the cut', 'words' => [[11, 12, 'Inside']]],
            ['s' => 18.0, 'e' => 25.0, 'text' => 'Half cut', 'words' => [[18.0, 19.0, 'Half'], [21.0, 22.0, 'cut']]],
            ['s' => 48.0, 'e' => 57.0, 'text' => 'Around the second cut'],
            ['s' => 60.0, 'e' => 62.0, 'text' => 'After'],
        ];
        $mapped = MeetEdit::mapTranscript($lines, $cuts);
        $this->assertSame(['Kept', 'Half cut', 'Around the second cut', 'After'], array_column($mapped, 'text'));
        $this->assertSame([2.0, 8.0], [$mapped[0]['s'], $mapped[0]['e']]);
        $this->assertSame('Ana', $mapped[0]['speaker']);
        $this->assertSame([10.0, 15.0], [$mapped[1]['s'], $mapped[1]['e']]);
        $this->assertSame([[11.0, 12.0, 'cut']], $mapped[1]['words']); // the cut word is gone
        $this->assertSame([38.0, 42.0], [$mapped[2]['s'], $mapped[2]['e']]);
        $this->assertSame([45.0, 47.0], [$mapped[3]['s'], $mapped[3]['e']]);
        $this->assertSame($lines, MeetEdit::mapTranscript($lines, []));

        $notes = MeetEdit::mapNotes([
            'title' => 'T',
            'chapters' => [['t' => 0, 'title' => 'Intro'], ['t' => 15, 'title' => 'Cut away'], ['t' => 30, 'title' => 'Pricing']],
            'quotes' => [['t' => 12, 'text' => 'Said in a cut'], ['t' => 40, 'text' => 'Kept'], ['text' => 'No time']],
            'tags' => ['x'],
        ], $cuts);
        $this->assertSame([[0.0, 'Intro'], [10.0, 'Cut away'], [20.0, 'Pricing']], array_map(fn ($c) => [$c['t'], $c['title']], $notes['chapters']));
        $this->assertSame(['Kept', 'No time'], array_column($notes['quotes'], 'text'));
        $this->assertSame(30.0, $notes['quotes'][0]['t']);
        $this->assertSame(['x'], $notes['tags']);
    }

    public function test_the_episode_page_plays_the_copy_with_moved_times_when_chosen(): void
    {
        $rec = $this->recording([
            'title' => 'Pricing with Ana',
            'isPublic' => true,
            'publicToken' => Str::random(32),
            'transcript' => json_encode([
                ['s' => 2.0, 'e' => 8.0, 'text' => 'Welcome to the show.', 'speaker' => 'Ana'],
                ['s' => 12.0, 'e' => 18.0, 'text' => 'Something to leave out entirely.', 'speaker' => 'Ben'],
                ['s' => 40.0, 'e' => 44.0, 'text' => 'Charge for the result.', 'speaker' => 'Ana'],
            ]),
            'notes' => json_encode(['title' => 'N', 'summary' => 'S', 'description' => 'About pricing.', 'chapters' => [['t' => 0, 'title' => 'Intro'], ['t' => 40, 'title' => 'Pricing']],
                'quotes' => [['t' => 13, 'text' => 'The cut quote', 'speaker' => 'Ben'], ['t' => 41, 'text' => 'Charge for the result', 'speaker' => 'Ana']], 'tags' => []]),
        ]);
        Storage::disk('public')->put('studio/1/thumbs/copy.jpg', 'COPYJPEG');
        $copy = $this->media('video', 1000, ['source' => 'meet', 'durationMs' => 125000, 'thumbPath' => 'studio/1/thumbs/copy.jpg', 'meta' => ['meetCuts' => [['s' => 10, 'e' => 20], ['s' => 100, 'e' => 165]]]]);
        $token = $rec->publicToken;

        // linked but not chosen: the original as before
        $rec->update(['editedMediaId' => $copy->id, 'episodeUsesEdit' => false]);
        $html = $this->get(route('meet-public.episode', ['e' => $token]))->assertOk()->getContent();
        $this->assertStringContainsString('data-t="40"', $html);
        $this->assertStringContainsString('Something to leave out entirely.', $html);
        $this->assertStringContainsString('3 min', $html);
        $this->assertStringContainsString('/studio-public/' . $rec->mediaId . '/', $this->get(route('meet-public.media', ['e' => $token]))->headers->get('Location'));

        // chosen: the copy plays, the times follow the cuts
        $rec->update(['episodeUsesEdit' => true]);
        $html = $this->get(route('meet-public.episode', ['e' => $token]))->assertOk()->getContent();
        $this->assertStringContainsString('data-t="30"', $html); // the chapter and the line at 40 s are at 30 s on the copy
        $this->assertStringNotContainsString('data-t="40"', $html);
        $this->assertStringNotContainsString('Something to leave out entirely.', $html);
        $this->assertStringNotContainsString('The cut quote', $html);
        $this->assertStringContainsString('Charge for the result', $html);
        $this->assertStringContainsString('2 min', $html); // the copy's length (125 s)
        $this->assertStringContainsString('/studio-public/' . $copy->id . '/', $this->get(route('meet-public.media', ['e' => $token]))->headers->get('Location'));
        $thumb = $this->get(route('meet-public.media', ['e' => $token, 'part' => 'thumb']))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame('copy.jpg', $thumb->baseResponse->getFile()->getFilename()); // the copy's poster

        // a copy that is gone from the library: the original again
        $copy->update(['delete_status' => 'deleted']);
        $this->assertStringContainsString('/studio-public/' . $rec->mediaId . '/', $this->get(route('meet-public.media', ['e' => $token]))->headers->get('Location'));
        $this->assertStringContainsString('Something to leave out entirely.', $this->get(route('meet-public.episode', ['e' => $token]))->getContent());
    }
}
