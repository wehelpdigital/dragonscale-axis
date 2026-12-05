<?php

namespace Tests\Feature\Meet;

/**
 * 2026-12-06: an hour of 1080p meeting is ~2.7 GB, over the library's 2 GB
 * video limit: a recording would have been refused after the meeting.
 * Meeting recordings and their edited copies (source "meet") get 16 GB;
 * everything else keeps 2 GB.
 */
class MeetUploadLimitTest extends MeetTestCase
{
    private function start(string $source, int $size)
    {
        return $this->actingAs($this->admin())->postJson(route('studio-upload.start'), [
            'kind' => 'video', 'name' => 'Friday Tech Talks.mp4', 'mime' => 'video/mp4', 'size' => $size, 'source' => $source,
        ]);
    }

    public function test_an_hour_long_meeting_recording_is_accepted_but_other_videos_keep_2_gb(): void
    {
        $threeGb = 3 * 1024 * 1024 * 1024;

        $this->start('meet', $threeGb)->assertOk()->assertJsonPath('success', true);
        $this->start('upload', $threeGb)->assertJsonPath('success', false);
        $this->start('meet', 17 * 1024 * 1024 * 1024)->assertJsonPath('success', false);
    }

    public function test_the_copy_editor_is_told_the_meeting_limit(): void
    {
        $this->assertSame(16 * 1024 * 1024 * 1024, (int) config('studio.upload.max_bytes.meet_video'));
    }
}
