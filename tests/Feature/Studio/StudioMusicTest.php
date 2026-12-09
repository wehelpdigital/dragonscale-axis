<?php

namespace Tests\Feature\Studio;

use App\Models\StudioMedia;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * 2026-12-10: more music. Kevin MacLeod's catalogue (incompetech.com, read
 * from his pieces.json and searched here), Openverse's moods / lengths /
 * no-credit / related tracks and its optional app token, a credit line on
 * any track, and music written in the browser kept with its recipe.
 */
class StudioMusicTest extends StudioTestCase
{
    private function as(): self
    {
        return $this->actingAs($this->admin());
    }

    private function piece(string $title, array $over = []): array
    {
        return array_merge([
            'title' => $title, 'filename' => $title . '.mp3', 'length' => '00:02:30', 'instruments' => 'Piano, Drums',
            'genre' => '16', 'bpm' => '110', 'description' => 'A tune.', 'feel' => 'Bright, Bouncy', 'uploaded' => '2020-01-01',
            'isrc' => 'USUAN' . strtoupper(substr(md5($title), 0, 7)), 'collection' => null,
        ], $over);
    }

    private function kevin(): array
    {
        $pieces = [
            $this->piece('Sunny Jingle', ['bpm' => '132', 'uploaded' => '2024-05-01']),
            $this->piece('Slow Morning', ['feel' => 'Relaxed, Calming', 'bpm' => '72', 'instruments' => 'Acoustic Guitar', 'length' => '00:01:40']),
            $this->piece('Dark Hall', ['feel' => 'Dark, Eerie', 'genre' => '10', 'bpm' => '80']),
            $this->piece('Jingle Sleigh', ['genre' => '9', 'feel' => 'Bright', 'description' => 'Bells for the holidays.']),
            $this->piece('Bad File', ['filename' => '../etc/passwd.mp3']),
        ];
        Http::fake([
            'incompetech.com/music/royalty-free/pieces.json' => Http::response($pieces),
            'incompetech.com/music/royalty-free/mp3-royaltyfree/*' => Http::response('ID3kevin', 200, ['Content-Type' => 'audio/mpeg']),
        ]);

        return $pieces;
    }

    public function test_kevin_macleods_catalogue_is_searched_by_words_mood_tempo_and_length_and_read_once(): void
    {
        $this->kevin();
        $search = fn (array $q) => collect($this->as()->getJson(route('studio-music.search', $q + ['from' => 'kevin']))->assertOk()->json('data.results'))->pluck('title')->all();

        // nothing asked: what suits a social video first, the unsafe file name left out
        $this->assertSame(['Sunny Jingle', 'Slow Morning', 'Jingle Sleigh', 'Dark Hall'], $search([]));
        $this->assertSame(['Sunny Jingle', 'Jingle Sleigh'], $search(['q' => 'jingle']));      // both titles: the brighter first
        $this->assertSame(['Jingle Sleigh'], $search(['q' => 'holiday']));                    // its genre's name

        $this->assertSame(['Jingle Sleigh'], $search(['q' => 'bells holidays']));             // every word, from the description
        $this->assertSame(['Slow Morning'], $search(['mood' => 'chill']));
        $this->assertSame(['Slow Morning'], $search(['mood' => 'acoustic']));                 // guitar AND a calm feel
        $this->assertSame(['Jingle Sleigh'], $search(['mood' => 'holiday']));
        $this->assertSame(['Sunny Jingle'], $search(['tempo' => 'fast']));
        $this->assertSame(['Slow Morning'], $search(['length' => 'short']));
        $this->assertSame([], $search(['q' => 'nothing-like-this']));

        $row = $this->as()->getJson(route('studio-music.search', ['from' => 'kevin', 'q' => 'sunny']))->json('data.results.0');
        $this->assertSame(['kevin', 'Kevin MacLeod', 150, true, 'CC BY 4.0 (credit needed)'], [$row['from'], $row['creator'], $row['duration'], $row['needsCredit'], $row['licenseLabel']]);
        $this->assertSame('https://incompetech.com/music/royalty-free/mp3-royaltyfree/Sunny%20Jingle.mp3', $row['previewUrl']);
        $this->assertStringContainsString('"Sunny Jingle" by Kevin MacLeod (incompetech.com)', $row['attribution']);
        $this->assertStringContainsString('132 BPM', $row['tags']);

        Http::assertSentCount(1); // the catalogue is read once and kept
    }

    public function test_a_kevin_macleod_track_comes_into_the_library_once_with_his_credit(): void
    {
        $pieces = $this->kevin();
        $id = $pieces[0]['isrc'];

        $media = $this->as()->postJson(route('studio-music.import'), ['from' => 'kevin', 'id' => $id])->assertOk()->json('data');
        $this->assertSame(['audio', 'library', 150.0], [$media['kind'], $media['source'], (float) $media['duration']]);
        $this->assertStringStartsWith('"Sunny Jingle" by Kevin MacLeod', $media['attribution']);
        $this->assertSame('CC BY 4.0 (credit needed)', $media['license']);
        $this->assertSame('ID3kevin', Storage::disk('public')->get(StudioMedia::find($media['id'])->path));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://incompetech.com/music/royalty-free/mp3-royaltyfree/Sunny%20Jingle.mp3');

        $again = $this->as()->postJson(route('studio-music.import'), ['from' => 'kevin', 'id' => $id])->assertOk()->json('data');
        $this->assertSame($media['id'], $again['id']);
        $this->as()->postJson(route('studio-music.import'), ['from' => 'kevin', 'id' => 'USUAN0000000'])->assertStatus(422)->assertJsonPath('message', 'That track is not in Kevin MacLeod\'s list any more.');
        $this->as()->postJson(route('studio-music.import'), ['from' => 'kevin', 'id' => '../x'])->assertStatus(422);
    }

    public function test_when_incompetech_does_not_answer_the_search_says_so(): void
    {
        Http::fake(['incompetech.com/*' => Http::response('down', 503)]);

        $this->as()->getJson(route('studio-music.search', ['from' => 'kevin']))->assertStatus(502)
            ->assertJsonPath('message', 'Kevin MacLeod\'s music list (incompetech.com) did not load. Try again shortly, or search the other free music.');
    }

    public function test_openverse_moods_lengths_no_credit_and_related_tracks(): void
    {
        $id = '0a1b2c3d-4e5f-6789-abcd-ef0123456789';
        $track = ['id' => $id, 'title' => 'Sunny Farm', 'creator' => 'Ana', 'url' => 'https://prod-1.storage.jamendo.com/x.mp3', 'license' => 'by', 'license_version' => '4.0',
            'attribution' => '"Sunny Farm" by Ana is licensed under CC BY 4.0.', 'duration' => 125000, 'source' => 'jamendo', 'genres' => ['pop', 'indie']];
        Http::fake([
            'api.openverse.org/v1/audio/' . $id . '/related/' => Http::response(['results' => [array_merge($track, ['id' => 'b' . substr($id, 1)]), array_merge($track, ['id' => 'nc', 'license' => 'by-nc'])]]),
            'api.openverse.org/v1/audio/*' => Http::response(['results' => [$track], 'result_count' => 240, 'page_count' => 12]),
        ]);

        $data = $this->as()->getJson(route('studio-music.search', ['mood' => 'happy', 'length' => 'short']))->assertOk()->json('data');
        $this->assertSame([true, 240, 'openverse', 'pop, indie'], [$data['hasMore'], $data['total'], $data['results'][0]['from'], $data['results'][0]['tags']]);
        Http::assertSent(fn (Request $r) => $r['q'] === 'happy' && $r['length'] === 'shortest,short' && $r['category'] === 'music' && $r['license_type'] === 'commercial,modification');

        $this->as()->getJson(route('studio-music.search', ['q' => 'piano', 'credit' => 'none', 'page' => 12]))->assertOk()->assertJsonPath('data.hasMore', false);
        Http::assertSent(fn (Request $r) => ($r['q'] ?? '') === 'piano' && ($r['license'] ?? '') === 'cc0,pdm' && ($r['source'] ?? '') === 'freesound' && ! isset($r['category']));

        $related = $this->as()->getJson(route('studio-music.search', ['related' => $id]))->assertOk()->json('data.results');
        $this->assertCount(1, $related); // the NC one left out
        $this->as()->getJson(route('studio-music.search', ['related' => 'not an id']))->assertStatus(502);
    }

    public function test_openverse_gets_the_apps_own_token_when_one_is_set_up(): void
    {
        config(['studio.music.openverse_client_id' => 'ov-id', 'studio.music.openverse_client_secret' => 'ov-secret']);
        Http::fake([
            'api.openverse.org/v1/auth_tokens/token/' => Http::response(['access_token' => 'ov-token', 'expires_in' => 36000]),
            'api.openverse.org/v1/audio/*' => Http::response(['results' => [], 'result_count' => 0, 'page_count' => 0]),
        ]);

        $this->as()->getJson(route('studio-music.search', ['q' => 'calm']))->assertOk();
        $this->as()->getJson(route('studio-music.search', ['q' => 'jazz']))->assertOk();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'auth_tokens/token') && $r['grant_type'] === 'client_credentials' && $r['client_id'] === 'ov-id');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'v1/audio/') && $r->hasHeader('Authorization', 'Bearer ov-token'));
        $this->assertCount(1, collect(Http::recorded())->filter(fn ($x) => str_contains($x[0]->url(), 'auth_tokens'))); // kept, not asked again
    }

    public function test_a_track_gets_a_credit_line_and_music_made_in_the_browser_keeps_its_recipe(): void
    {
        $song = $this->media('audio', 1200, ['source' => 'upload', 'name' => 'From Audio Library.mp3']);
        $photo = $this->media('image');

        $data = $this->as()->postJson(route('studio-media.action'), ['id' => $song->id, 'action' => 'credit', 'credit' => "  Music: Dreams  by\nJoakim Karud  "])->assertOk()->json('data');
        $this->assertSame(['Music: Dreams by Joakim Karud', 'Credit given'], [$data['attribution'], $data['license']]);
        $this->as()->postJson(route('studio-media.action'), ['id' => $song->id, 'action' => 'credit', 'credit' => str_repeat('x', 401)])->assertStatus(422);
        $this->as()->postJson(route('studio-media.action'), ['id' => $photo->id, 'action' => 'credit', 'credit' => 'x'])->assertStatus(422);
        $this->as()->postJson(route('studio-media.action'), ['id' => $song->id, 'action' => 'credit', 'credit' => ''])->assertOk()->assertJsonPath('data.attribution', null);

        $start = $this->as()->postJson(route('studio-upload.start'), ['kind' => 'audio', 'name' => 'Lo-fi beat.m4a', 'mime' => 'audio/mp4', 'size' => 10, 'source' => 'upload',
            'meta' => ['beat' => ['style' => 'Lofi<script>', 'seed' => 42, 'bpm' => 900, 'key' => 'D minor;'], 'license' => 'forged']])->assertOk()->json('data');
        $media = StudioMedia::find($start['media']['id']);
        $this->assertSame(['style' => 'lofiscript', 'seed' => 42, 'bpm' => 300, 'key' => 'D minor'], $media->meta['beat']);
        $this->assertSame('Made in the Studio (free, no credit)', $media->meta['license']);
    }

    public function test_the_pages_that_make_media_get_the_music_choices(): void
    {
        $opts = \App\Services\Studio\StudioMusic::options();
        $this->assertContains(['key' => 'holiday', 'label' => 'Christmas'], $opts['moods']);
        $this->assertSame(['short', 'medium', 'long'], array_column($opts['lengths'], 'key'));
        $this->assertSame(['slow', 'medium', 'fast'], array_column($opts['tempos'], 'key'));
    }
}
