<?php

namespace App\Services\Meet;

use App\Models\MeetRecording;
use App\Models\StudioMedia;
use RuntimeException;

/**
 * "Edit a copy" of a meeting recording (2026-12-05).
 *
 * The draft lives in meet_recordings.edit as JSON (version 1); every time is
 * in seconds of the ORIGINAL recording, boxes are fractions (0..1) of the frame:
 *
 *   {version: 1,
 *    cuts:  [{s, e}],                 left out of the copy
 *    mutes: [{s, e}],                 silent in the copy
 *    blurs: [{id, s, e, x, y, w, h, style: blur|pixelate, strength: 0..1, label?}],
 *    updatedAt}
 *
 * The copy is made in the admin's browser (public/meet-app/js/meet-recording-edit.js:
 * Mediabunny streams the original by HTTP ranges, draws each kept frame with
 * its blur boxes, re-encodes, writes to the browser's private disk and uploads
 * it to the Studio library). The original file is never changed.
 *
 * The public episode page can play the copy: its chapter, transcript and
 * quote times are moved through the cuts here (mapTime, snapTime,
 * mapTranscript, mapNotes).
 */
final class MeetEdit
{
    public const MAX_ITEMS = 500;

    /** Seconds an end may pass the recording's length (the file and the clock rarely agree to the frame). */
    public const SLACK = 0.5;

    /** The smallest box side, as a fraction of the frame. */
    public const MIN_BOX = 0.02;

    /** What the cuts must leave, in seconds. */
    public const MIN_KEEP = 1.0;

    public const STYLES = ['blur', 'pixelate'];

    public static function blank(): array
    {
        return ['version' => 1, 'cuts' => [], 'mutes' => [], 'blurs' => [], 'updatedAt' => null];
    }

    /** The recording's draft edit, or null. */
    public static function of(MeetRecording $rec): ?array
    {
        $edit = $rec->json('edit');

        return $edit ? array_merge(self::blank(), $edit) : null;
    }

    /**
     * The edit as sent (JSON text or an array), checked and tidied: times
     * rounded, overlapping cuts and mutes merged, blurs sorted. Throws a
     * RuntimeException whose message is fit for the screen.
     *
     * $duration: the recording's length in seconds (0 when unknown).
     */
    public static function clean($input, float $duration): array
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (! is_array($input) || ($input !== [] && array_is_list($input))) {
            throw new RuntimeException('The edit is not in the right shape.');
        }
        $limit = $duration > 0 ? $duration + self::SLACK : 86400.0;
        $names = ['cuts' => 'cut', 'mutes' => 'muted part', 'blurs' => 'blur'];
        foreach ($names as $key => $one) {
            $list = $input[$key] ?? [];
            if (! is_array($list) || ($list !== [] && ! array_is_list($list))) {
                throw new RuntimeException('The edit\'s ' . $key . ' must be a list.');
            }
            if (count($list) > self::MAX_ITEMS) {
                throw new RuntimeException('An edit can have at most ' . self::MAX_ITEMS . ' of each kind (' . count($list) . ' ' . $key . ' were sent).');
            }
        }

        $cuts = self::merge(self::ranges($input['cuts'] ?? [], $limit, 'Cut'));
        $mutes = self::merge(self::ranges($input['mutes'] ?? [], $limit, 'Muted part'));

        $blurs = [];
        $ids = [];
        foreach ($input['blurs'] ?? [] as $i => $b) {
            $n = $i + 1;
            if (! is_array($b)) {
                throw new RuntimeException('Blur ' . $n . ' is not in the right shape.');
            }
            [$s, $e] = self::range($b, $limit, 'Blur ' . $n);
            $box = [];
            foreach (['x', 'y', 'w', 'h'] as $k) {
                if (! isset($b[$k]) || ! is_numeric($b[$k]) || ! is_finite((float) $b[$k])) {
                    throw new RuntimeException('Blur ' . $n . ' has no box on the picture.');
                }
                $box[$k] = (float) $b[$k];
            }
            if ($box['w'] < self::MIN_BOX || $box['h'] < self::MIN_BOX) {
                throw new RuntimeException('Blur ' . $n . '\'s box is too small. Make it bigger.');
            }
            if ($box['x'] < -0.001 || $box['y'] < -0.001 || $box['x'] + $box['w'] > 1.001 || $box['y'] + $box['h'] > 1.001) {
                throw new RuntimeException('Blur ' . $n . '\'s box goes off the picture.');
            }
            $x = min(1 - self::MIN_BOX, max(0.0, $box['x']));
            $y = min(1 - self::MIN_BOX, max(0.0, $box['y']));
            $w = min(1 - $x, $box['w']);
            $h = min(1 - $y, $box['h']);

            $style = isset($b['style']) ? (string) $b['style'] : 'blur';
            if (! in_array($style, self::STYLES, true)) {
                throw new RuntimeException('Blur ' . $n . ' has to be a blur or pixelate.');
            }
            $strength = $b['strength'] ?? 0.7;
            if (! is_numeric($strength) || (float) $strength < 0 || (float) $strength > 1) {
                throw new RuntimeException('Blur ' . $n . '\'s strength has to be between 0 and 1.');
            }

            $id = isset($b['id']) && is_scalar($b['id']) ? trim((string) $b['id']) : '';
            if (! preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) || isset($ids[$id])) {
                do {
                    $id = 'b' . substr(md5($n . '|' . $s . '|' . microtime() . '|' . mt_rand()), 0, 10);
                } while (isset($ids[$id]));
            }
            $ids[$id] = true;

            $row = [
                'id' => $id,
                's' => $s,
                'e' => $e,
                'x' => round($x, 4),
                'y' => round($y, 4),
                'w' => round($w, 4),
                'h' => round($h, 4),
                'style' => $style,
                'strength' => round((float) $strength, 3),
            ];
            $label = isset($b['label']) && is_scalar($b['label']) ? trim(preg_replace('/\s+/u', ' ', (string) $b['label'])) : '';
            if ($label !== '') {
                $row['label'] = mb_substr($label, 0, 60);
            }
            $blurs[] = $row;
        }
        usort($blurs, fn ($a, $b) => [$a['s'], $a['e']] <=> [$b['s'], $b['e']]);

        if ($duration > 0 && self::keptLength($cuts, $duration) < self::MIN_KEEP) {
            throw new RuntimeException('The cuts leave nothing of the recording. Keep at least a second.');
        }

        return [
            'version' => 1,
            'cuts' => $cuts,
            'mutes' => $mutes,
            'blurs' => $blurs,
            'updatedAt' => now()->format('Y-m-d H:i:s'),
        ];
    }

    /** [{s, e}] sorted, overlapping or touching ranges joined. */
    public static function merge(array $ranges): array
    {
        usort($ranges, fn ($a, $b) => [$a['s'], $a['e']] <=> [$b['s'], $b['e']]);
        $out = [];
        foreach ($ranges as $r) {
            $last = count($out) - 1;
            if ($last >= 0 && $r['s'] <= $out[$last]['e'] + 0.001) {
                $out[$last]['e'] = max($out[$last]['e'], $r['e']);
            } else {
                $out[] = ['s' => $r['s'], 'e' => $r['e']];
            }
        }

        return $out;
    }

    /** Seconds the copy keeps of a $duration-long recording. */
    public static function keptLength(array $cuts, float $duration): float
    {
        $gone = 0.0;
        foreach ($cuts as $c) {
            $s = max(0.0, (float) $c['s']);
            $e = min($duration, (float) $c['e']);
            if ($e > $s) {
                $gone += $e - $s;
            }
        }

        return max(0.0, $duration - $gone);
    }

    // ------------------------------------------------------------------
    // Original time → time on the copy
    // ------------------------------------------------------------------

    /** $t of the original on the copy (cut time before it taken off); null when $t is inside a cut. */
    public static function mapTime(float $t, array $cuts): ?float
    {
        $gone = 0.0;
        foreach ($cuts as $c) {
            if ($t < $c['s']) {
                break;
            }
            if ($t < $c['e']) {
                return null;
            }
            $gone += $c['e'] - $c['s'];
        }

        return round(max(0.0, $t - $gone), 3);
    }

    /** Like mapTime, but a time inside a cut lands where the cut was (its start on the copy). */
    public static function snapTime(float $t, array $cuts): float
    {
        $gone = 0.0;
        foreach ($cuts as $c) {
            if ($t < $c['s']) {
                break;
            }
            if ($t < $c['e']) {
                return round(max(0.0, $c['s'] - $gone), 3);
            }
            $gone += $c['e'] - $c['s'];
        }

        return round(max(0.0, $t - $gone), 3);
    }

    /** Seconds of [s, e] that are not cut. */
    public static function keptOf(float $s, float $e, array $cuts): float
    {
        $kept = max(0.0, $e - $s);
        foreach ($cuts as $c) {
            $a = max($s, (float) $c['s']);
            $b = min($e, (float) $c['e']);
            if ($b > $a) {
                $kept -= $b - $a;
            }
        }

        return max(0.0, $kept);
    }

    /**
     * Transcript lines ({s, e, text, speaker?, words?: [[s, e, w]]}) on the
     * copy: a line entirely inside cuts is dropped, the others move; words
     * that were cut are dropped.
     */
    public static function mapTranscript(array $lines, array $cuts): array
    {
        if (! $cuts) {
            return array_values($lines);
        }
        $out = [];
        foreach ($lines as $line) {
            if (! is_array($line) || ! isset($line['s']) || ! is_numeric($line['s'])) {
                continue;
            }
            $s = (float) $line['s'];
            $e = isset($line['e']) && is_numeric($line['e']) ? max($s, (float) $line['e']) : $s;
            $kept = $e > $s ? self::keptOf($s, $e, $cuts) : (self::mapTime($s, $cuts) === null ? 0.0 : 1.0);
            if ($kept <= 0.05) {
                continue;
            }
            $line['s'] = self::snapTime($s, $cuts);
            $line['e'] = max($line['s'], self::snapTime($e, $cuts));
            if (isset($line['words']) && is_array($line['words'])) {
                $words = [];
                foreach ($line['words'] as $w) {
                    if (! is_array($w) || ! isset($w[0]) || ! is_numeric($w[0])) {
                        continue;
                    }
                    $at = self::mapTime((float) $w[0], $cuts);
                    if ($at === null) {
                        continue;
                    }
                    $w[0] = $at;
                    if (isset($w[1]) && is_numeric($w[1])) {
                        $w[1] = max($at, self::snapTime((float) $w[1], $cuts));
                    }
                    $words[] = $w;
                }
                $line['words'] = $words;
            }
            $out[] = $line;
        }

        return $out;
    }

    /**
     * Show notes on the copy: chapters move (one inside a cut moves to where
     * the cut was), quotes said inside a cut are left out, the rest move.
     */
    public static function mapNotes(array $notes, array $cuts): array
    {
        if (! $cuts) {
            return $notes;
        }
        if (isset($notes['chapters']) && is_array($notes['chapters'])) {
            $chapters = [];
            foreach ($notes['chapters'] as $c) {
                if (! is_array($c)) {
                    continue;
                }
                if (isset($c['t']) && is_numeric($c['t'])) {
                    $c['t'] = self::snapTime((float) $c['t'], $cuts);
                }
                $chapters[] = $c;
            }
            usort($chapters, fn ($a, $b) => (float) ($a['t'] ?? 0) <=> (float) ($b['t'] ?? 0));
            $notes['chapters'] = $chapters;
        }
        if (isset($notes['quotes']) && is_array($notes['quotes'])) {
            $quotes = [];
            foreach ($notes['quotes'] as $q) {
                if (! is_array($q)) {
                    continue;
                }
                if (isset($q['t']) && is_numeric($q['t'])) {
                    $at = self::mapTime((float) $q['t'], $cuts);
                    if ($at === null) {
                        continue;
                    }
                    $q['t'] = $at;
                }
                $quotes[] = $q;
            }
            $notes['quotes'] = $quotes;
        }

        return $notes;
    }

    /**
     * The cuts the copy was made with (kept in the copy's library meta when
     * it was linked), else the draft's.
     */
    public static function cutsOf(MeetRecording $rec, ?StudioMedia $copy): array
    {
        $meta = $copy ? (array) $copy->meta : [];
        if (isset($meta['meetCuts']) && is_array($meta['meetCuts'])) {
            return self::merge(array_values(array_filter($meta['meetCuts'], fn ($c) => is_array($c) && isset($c['s'], $c['e']) && is_numeric($c['s']) && is_numeric($c['e']) && $c['e'] > $c['s'])));
        }
        $edit = self::of($rec);

        return $edit ? (array) $edit['cuts'] : [];
    }

    // ------------------------------------------------------------------

    /** @return array<int, array{s: float, e: float}> */
    private static function ranges(array $list, float $limit, string $what): array
    {
        $out = [];
        foreach ($list as $i => $r) {
            if (! is_array($r)) {
                throw new RuntimeException($what . ' ' . ($i + 1) . ' is not in the right shape.');
            }
            [$s, $e] = self::range($r, $limit, $what . ' ' . ($i + 1));
            $out[] = ['s' => $s, 'e' => $e];
        }

        return $out;
    }

    /** [s, e] of one item, checked: 0 <= s < e <= the recording's end. */
    private static function range(array $r, float $limit, string $name): array
    {
        if (! isset($r['s'], $r['e']) || ! is_numeric($r['s']) || ! is_numeric($r['e']) || ! is_finite((float) $r['s']) || ! is_finite((float) $r['e'])) {
            throw new RuntimeException($name . ' needs a start and an end.');
        }
        $s = round((float) $r['s'], 3);
        $e = round((float) $r['e'], 3);
        if ($s < 0) {
            throw new RuntimeException($name . ' starts before the recording does.');
        }
        if ($e <= $s) {
            throw new RuntimeException($name . ' has to end after it starts.');
        }
        if ($e > $limit) {
            throw new RuntimeException($name . ' ends after the recording does (' . MeetTranscriber::clock($limit - self::SLACK) . ').');
        }

        return [$s, $e];
    }
}
