<?php

namespace App\Services\Linkedin\Flows;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinFlow;
use App\Models\LinkedinSetting;

/**
 * The comment flow: LinkedIn > Flows > "Comment on people's posts" (linkedin_flows.kind =
 * posts), what LinkedIn > Engage was until 2026-12-15. It is pool-based, not per person: fresh
 * posts every day, so nobody goes "into" it and it runs beside the people flows (the one live
 * flow per person rule is about people flows). Its four fixed steps are Engage's settings,
 * which stay in linkedin_settings (the planner's Engage steps, LinkedinEngage and
 * LinkedinEngageReplies read them, unchanged):
 *
 *   New posts from my people   engageContacts (connections + home feed), engageMaxPostAgeDays,
 *                              dailyPostChecks; a search flow's people at the stage its Start
 *                              says (engageMode on its search record)
 *   The AI comments            dailyCommentMin..Max a day at today's random times,
 *                              engageInstructions, engageServices, engageMention, engageLike,
 *                              engageApproval (send by itself = auto)
 *   Answer replies to me       engageReplies (watch my comment's thread up to 10 days)
 *   End
 *
 * linkedin_settings are the truth: graph() builds the steps from them every time, read()
 * checks what the builder sent and apply() writes it back. engageEnabled follows the flow's
 * switch (LinkedinFlows::syncEngage).
 */
final class LinkedinPostsFlow
{
    public const NAME = 'Comment on people\'s posts';

    public const KINDS = ['posts_start', 'post_comment', 'post_replies', 'end'];

    public static function graph(LinkedinSetting $s): array
    {
        return ['version' => LinkedinFlowGraph::VERSION, 'steps' => [
            ['id' => 'p1', 'kind' => 'posts_start', 'data' => [
                'contacts' => (bool) $s->engageContacts,
                'maxAgeDays' => (int) $s->engageMaxPostAgeDays,
                'checksPerDay' => (int) $s->dailyPostChecks,
            ]],
            ['id' => 'p2', 'kind' => 'post_comment', 'data' => [
                'perDayMin' => (int) $s->dailyCommentMin,
                'perDayMax' => (int) $s->dailyCommentMax,
                'instruction' => (string) $s->engageInstructions,
                'services' => (string) $s->engageServices,
                'mention' => isset(LinkedinSetting::ENGAGE_MENTIONS[(string) $s->engageMention]) ? (string) $s->engageMention : 'fits',
                'like' => (bool) $s->engageLike,
                'approval' => $s->engageApproval === 'auto' ? 'auto' : 'approve',
            ]],
            ['id' => 'p3', 'kind' => 'post_replies', 'data' => ['on' => $s->engageReplies !== false]],
            ['id' => 'p4', 'kind' => 'end', 'data' => ['outcome' => '']],
        ]];
    }

    /**
     * What the builder sent: the settings it means, and what is wrong (per step, as
     * LinkedinFlowGraph gives them).
     *
     * @return array{0: array<int, array{nodeId: ?string, message: string}>, 1: array<string, mixed>}
     */
    public static function read($raw): array
    {
        $raw = is_string($raw) ? json_decode($raw, true) : $raw;
        $steps = is_array($raw) ? (array) ($raw['steps'] ?? []) : [];
        $nodes = [];
        foreach ($steps as $step) {
            if (is_array($step) && in_array($step['kind'] ?? '', self::KINDS, true) && ! isset($nodes[$step['kind']])) {
                $nodes[$step['kind']] = ['id' => (string) ($step['id'] ?? ''), 'data' => is_array($step['data'] ?? null) ? $step['data'] : []];
            }
        }
        $errors = [];
        foreach (['posts_start', 'post_comment', 'post_replies'] as $kind) {
            if (! isset($nodes[$kind])) {
                $errors[] = ['nodeId' => null, 'message' => 'A step of this flow is missing. Reload the page.', 'structural' => true];
            }
        }
        $ranges = LinkedinSetting::LIMIT_RANGES;
        $int = function (array $d, string $key, string $range, int $default) use ($ranges): int {
            $v = $d[$key] ?? $default;
            [$min, $max] = $ranges[$range];

            return is_numeric($v) ? max($min, min($max, (int) $v)) : $default;
        };
        $bool = fn (array $d, string $key, bool $default) => array_key_exists($key, $d) ? (filter_var($d[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default) : $default;
        $text = fn (array $d, string $key) => is_scalar($d[$key] ?? null) ? mb_substr(trim(str_replace("\r\n", "\n", (string) $d[$key])), 0, 2000) : '';

        $start = $nodes['posts_start']['data'] ?? [];
        $comment = $nodes['post_comment']['data'] ?? [];
        $replies = $nodes['post_replies']['data'] ?? [];
        $min = $int($comment, 'perDayMin', 'dailyCommentMin', 8);
        $max = $int($comment, 'perDayMax', 'dailyCommentMax', 10);
        if ($min > $max) {
            $errors[] = ['nodeId' => $nodes['post_comment']['id'] ?? null, 'message' => 'The fewest comments a day is more than the most.', 'structural' => false];
        }
        $mention = (string) ($comment['mention'] ?? 'fits');

        return [$errors, [
            'engageContacts' => $bool($start, 'contacts', true),
            'engageMaxPostAgeDays' => $int($start, 'maxAgeDays', 'engageMaxPostAgeDays', 7),
            'dailyPostChecks' => $int($start, 'checksPerDay', 'dailyPostChecks', 25),
            'dailyCommentMin' => $min,
            'dailyCommentMax' => $max,
            'engageInstructions' => $text($comment, 'instruction') ?: null,
            'engageServices' => $text($comment, 'services') ?: null,
            'engageMention' => isset(LinkedinSetting::ENGAGE_MENTIONS[$mention]) ? $mention : 'fits',
            'engageLike' => $bool($comment, 'like', true),
            'engageApproval' => ($comment['approval'] ?? 'approve') === 'auto' ? 'auto' : 'review',
            'engageReplies' => $bool($replies, 'on', true),
        ]];
    }

    /** Writes what the builder sent into Engage's settings (and keeps a copy of the steps on the flow). */
    public static function apply(LinkedinFlow $flow, LinkedinSetting $s, array $settings): void
    {
        $s->fill($settings)->save();
        $flow->graph = json_encode(self::graph($s->fresh() ?? $s), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $flow->save();
    }

    /** The search flows whose people get comments, and at which stage, for the Start step's note. */
    public static function searches(int $userId): array
    {
        $flows = LinkedinFlow::active()->forUser($userId)->people()->pluck('name', 'id');

        return LinkedinCampaign::active()->forUser($userId)->whereNotNull('flowId')->orderBy('id')->get(['flowId', 'engageMode', 'engageWhileOff', 'status'])
            ->filter(fn ($c) => isset($flows[$c->flowId]))
            ->map(fn ($c) => ['flow' => (string) $flows[$c->flowId], 'mode' => (string) $c->engageMode,
                'label' => LinkedinCampaign::ENGAGE_MODES[$c->engageMode] ?? $c->engageMode, 'on' => $c->status === 'active',
                'whileOff' => (bool) $c->engageWhileOff])
            ->values()->all();
    }

    /** Makes the admin's comment flow (once): Engage's settings as they are, on when Engage is on. */
    public static function make(LinkedinSetting $s, ?bool $on = null): LinkedinFlow
    {
        $existing = LinkedinFlows::postsFlow((int) $s->usersId);
        if ($existing) {
            return $existing;
        }

        return LinkedinFlow::create([
            'usersId' => $s->usersId,
            'name' => self::NAME,
            'kind' => 'posts',
            'status' => ($on ?? (bool) $s->engageEnabled) ? 'on' : 'off',
            'graph' => json_encode(self::graph($s), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'replyRule' => 'continue',
            'source' => 'comments',
            'switchedOnAt' => ($on ?? (bool) $s->engageEnabled) ? LinkedinSetting::now() : null,
            'delete_status' => 'active',
        ]);
    }
}
