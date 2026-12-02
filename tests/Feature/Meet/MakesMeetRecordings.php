<?php

namespace Tests\Feature\Meet;

use App\Models\MeetCaption;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\StudioMedia;
use App\Models\User;

/** Rooms, recordings and captions for the post-production tests (Meet recordings, transcripts, clips). */
trait MakesMeetRecordings
{
    protected const STARTED = 1764640800000; // the recording's start, unix ms

    protected function room(array $over = [], ?User $owner = null): MeetRoom
    {
        return MeetRoom::create(array_merge([
            'usersId' => ($owner ?: $this->admin())->id,
            'code' => MeetRoom::newCode(),
            'title' => 'Friday Tech Talks',
            'mode' => 'talk',
            'brandId' => $this->brand()->id,
            'settings' => MeetRoom::DEFAULT_SETTINGS,
            'delete_status' => 'active',
        ], $over));
    }

    protected function recording(array $over = [], ?MeetRoom $room = null, ?User $owner = null): MeetRecording
    {
        $owner = $owner ?: $this->admin();
        $room = $room ?: $this->room([], $owner);
        $video = array_key_exists('mediaId', $over) ? null : $this->media('video', 2000, ['usersId' => $owner->id, 'source' => 'meet', 'width' => 1920, 'height' => 1080, 'durationMs' => 200000]);

        return MeetRecording::create(array_merge([
            'roomId' => $room->id,
            'usersId' => $owner->id,
            'title' => 'Episode 1: AI for small business',
            'status' => 'ready',
            'startedAtMs' => self::STARTED,
            'durationMs' => 200000,
            'width' => 1920,
            'height' => 1080,
            'mediaId' => $video?->id,
            'speakers' => json_encode(['names' => ['p-ana' => 'Ana', 'p-ben' => 'Ben'], 'track' => [[0, 'p-ana'], [6000, 'p-ben'], [12000, null], [14000, 'p-ana']]]),
            'layout' => json_encode([[0, ['p-ana' => [0, 0, 0.5, 1], 'p-ben' => [0.5, 0, 0.5, 1]]]]),
            'transcriptStatus' => 'none',
            'aiStatus' => 'none',
            'delete_status' => 'active',
        ], $over));
    }

    protected function audio(int $bytes = 1200, array $over = []): StudioMedia
    {
        return $this->media('audio', $bytes, array_merge(['source' => 'meet', 'mime' => 'audio/webm', 'name' => 'meeting-audio.webm'], $over));
    }

    /** A live caption at [fromSec, toSec] of the recording. */
    protected function caption(MeetRecording $rec, float $from, float $to, string $text, string $name = 'Ana', string $peer = 'p-ana'): MeetCaption
    {
        return MeetCaption::create([
            'roomId' => $rec->roomId,
            'peerId' => $peer,
            'name' => $name,
            'text' => $text,
            'startMs' => (int) ($rec->startedAtMs + $from * 1000),
            'endMs' => (int) ($rec->startedAtMs + $to * 1000),
            'lang' => 'en-US',
        ]);
    }

    /** A transcript of 20 ten-second lines, alternating speakers. */
    protected function transcript(int $lines = 20): array
    {
        $out = [];
        for ($i = 0; $i < $lines; $i++) {
            $out[] = ['s' => $i * 10.0, 'e' => $i * 10 + 9.5, 'text' => 'Line ' . ($i + 1) . ' about pricing your services and finding clients.', 'speaker' => $i % 2 ? 'Ben' : 'Ana'];
        }

        return $out;
    }

    protected function claude(): void
    {
        \App\Models\StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
    }

    /** A Claude answer with $text. */
    protected function claudeSays(string $text): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn'];
    }
}
