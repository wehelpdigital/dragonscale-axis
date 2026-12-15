<?php

namespace App\Services\Linkedin\Flows;

/**
 * Reads, cleans and checks a LinkedIn flow's JSON (the shape the shared builder in
 * public/ai-flow/ai-flow-builder.js edits) and answers the engine's questions: which step
 * comes next, where a branch starts, what number a step has. Same JSON as Lead Finder's
 * flows (version 1, a tree of lanes), with LinkedIn's own step kinds:
 *
 *   {"version": 1, "steps": [
 *     {"id": "s1", "kind": "start", "data": {...}},
 *     {"id": "s2", "kind": "connect", "data": {...}},
 *     {"id": "s3", "kind": "wait_accept", "data": {...}, "branches": [
 *        {"key": "accepted", "label": "Accepted", "steps": [ ... ]},
 *        {"key": "not_accepted", "label": "Not accepted after 14 days", "steps": [ ... ]}
 *     ]}
 *   ]}
 *
 * A step with branches, and End / Go to, is always the last of its lane; a lane that runs out
 * of steps ends the person's run.
 */
class LinkedinFlowGraph
{
    public const VERSION = 1;

    public const KIND_LABELS = [
        'start' => 'Start',
        'view_profile' => 'View their profile',
        'follow' => 'Follow them',
        'like_post' => 'Like their recent post',
        'comment_post' => 'Comment on their recent post',
        'connect' => 'Send a connect request',
        'wait' => 'Wait',
        'wait_accept' => 'Wait until they accept',
        'is_connected' => 'Are we connected?',
        'message' => 'Send a message',
        'wait_reply' => 'Wait for a reply',
        'decision' => 'AI decision',
        'ai_reply' => 'AI reply',
        'check_comments' => 'Did they comment on my posts?',
        'reply_comment' => 'Reply to their comment on my post',
        'comment_answered' => 'Did they answer my comment?',
        'notify' => 'Notify me / mark',
        'end' => 'End',
        'goto' => 'Go to step',
    ];

    public const KINDS = ['start', 'view_profile', 'follow', 'like_post', 'comment_post', 'connect', 'wait', 'wait_accept', 'is_connected',
        'message', 'wait_reply', 'decision', 'ai_reply', 'check_comments', 'reply_comment', 'comment_answered', 'notify', 'end', 'goto'];

    public const BRANCHING = ['wait_accept', 'is_connected', 'wait_reply', 'decision', 'check_comments', 'comment_answered'];

    public const TERMINAL = ['end', 'goto'];

    /** Steps that do something on LinkedIn (through the extension). */
    public const ACTIONS = ['view_profile', 'follow', 'like_post', 'comment_post', 'connect', 'message', 'ai_reply', 'reply_comment'];

    /** Steps the extension 1.8.0 is needed for. */
    public const NEW_EXTENSION = ['view_profile', 'follow', 'like_post'];

    /** Steps where a person sits and waits (a loop needs one). */
    public const WAITING = ['wait', 'wait_accept', 'wait_reply', 'check_comments', 'comment_answered', 'view_profile', 'follow', 'like_post',
        'comment_post', 'connect', 'message', 'ai_reply', 'reply_comment'];

    /** Steps that message the person (only 1st-degree connections can be messaged). */
    public const MESSAGES = ['message', 'ai_reply'];

    public const OTHER_BRANCH = 'other';

    public const OTHER_LABEL = 'Anything else';

    public const MAX_STEPS = 150;

    public const MAX_CHOICES = 10;

    public const UNITS = ['minutes', 'hours', 'days'];

    protected array $graph = ['version' => self::VERSION, 'steps' => []];

    /** id => ['node', 'next', 'ancestors' => [[id, branchKey|null]], 'number', 'lane'] */
    protected array $index = [];

    protected array $errors = [];

    protected array $warnings = [];

    protected array $seenIds = [];

    protected int $counter = 0;

    /** @param string|array|null $raw JSON text or an already-decoded array */
    public static function from($raw): self
    {
        $g = new self();
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (! is_array($raw)) {
            $raw = [];
        }
        $g->graph = ['version' => self::VERSION, 'steps' => $g->cleanLane($raw['steps'] ?? [], 0)];
        $g->buildIndex();

        return $g;
    }

    // ==================== reading ====================

    public function toArray(): array
    {
        return $this->graph;
    }

    public function toJson(): string
    {
        return json_encode($this->graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function node(?string $id): ?array
    {
        return $id !== null && isset($this->index[$id]) ? $this->index[$id]['node'] : null;
    }

    public function has(?string $id): bool
    {
        return $id !== null && isset($this->index[$id]);
    }

    public function next(string $id): ?string
    {
        return $this->index[$id]['next'] ?? null;
    }

    /** The first step of a branch; null when the branch is empty (the run ends there). */
    public function branchFirst(string $id, string $key): ?string
    {
        foreach ((array) ($this->node($id)['branches'] ?? []) as $b) {
            if ($b['key'] === $key) {
                return isset($b['steps'][0]['id']) ? (string) $b['steps'][0]['id'] : null;
            }
        }

        return null;
    }

    public function branchLabels(string $id): array
    {
        $out = [];
        foreach ((array) ($this->node($id)['branches'] ?? []) as $b) {
            $out[$b['key']] = $b['label'];
        }

        return $out;
    }

    public function start(): ?array
    {
        $first = $this->graph['steps'][0] ?? null;

        return $first && $first['kind'] === 'start' ? $first : null;
    }

    /** id => node, in step-number order. */
    public function nodes(): array
    {
        return array_map(fn ($e) => $e['node'], $this->index);
    }

    /**
     * The steps a person passes before this one, from the Start down: [[stepId, branchKey|null], ...]
     * (a branch key when the step is inside that branching step's path).
     */
    public function path(string $id): array
    {
        return $this->index[$id]['ancestors'] ?? [];
    }

    public function number(string $id): int
    {
        return (int) ($this->index[$id]['number'] ?? 0);
    }

    public function label(?string $id): string
    {
        $node = $this->node($id);
        if (! $node) {
            return 'A removed step';
        }

        return 'Step ' . $this->number($id) . ' · ' . (self::KIND_LABELS[$node['kind']] ?? $node['kind']);
    }

    /** Kinds used anywhere in the flow. */
    public function kinds(): array
    {
        return array_values(array_unique(array_map(fn ($e) => $e['node']['kind'], $this->index)));
    }

    public function usesAi(): bool
    {
        foreach ($this->index as $e) {
            $n = $e['node'];
            if (in_array($n['kind'], ['decision', 'ai_reply', 'comment_post', 'reply_comment'], true)
                || ($n['kind'] === 'message' && in_array($n['data']['mode'] ?? '', ['ai', 'welcome'], true))
                || ($n['kind'] === 'connect' && ($n['data']['note'] ?? '') === 'ai')) {
                return true;
            }
        }

        return false;
    }

    /** Is there a step of one of these kinds above this one on its path (optionally down a given branch)? */
    public function hasAbove(string $id, array $kinds, ?string $branch = null): bool
    {
        foreach ($this->index[$id]['ancestors'] ?? [] as [$aid, $key]) {
            if (in_array($this->index[$aid]['node']['kind'] ?? '', $kinds, true) && ($branch === null || $key === $branch)) {
                return true;
            }
        }

        return false;
    }

    // ==================== checking ====================

    /**
     * $context: templates => [id => name] the message steps may use; version => the
     * connected extension's version (steps that need 1.8.0 get a warning before it).
     */
    public function validate(array $context = []): self
    {
        $this->errors = array_values(array_filter($this->errors, fn ($e) => ! empty($e['structural'])));
        $this->warnings = [];
        $steps = $this->graph['steps'];
        if ($steps === [] || $steps[0]['kind'] !== 'start') {
            $this->error(null, 'The flow must begin with a Start step.');
        }
        if (count($this->index) > self::MAX_STEPS) {
            $this->error(null, 'A flow can have at most ' . self::MAX_STEPS . ' steps.');
        }
        $start = $this->start();
        $sd = (array) ($start['data'] ?? []);
        $onlyContacts = $start && empty($sd['campaigns']) && empty($sd['search']) && (! empty($sd['contacts'])) && empty($sd['commenters']);
        $templates = (array) ($context['templates'] ?? []);
        $oldExtension = isset($context['version']) && version_compare((string) ($context['version'] ?: '0'), LinkedinFlows::EXTENSION_VERSION, '<');
        $actions = 0;
        $warnedExtension = false;

        foreach ($this->index as $id => $entry) {
            $n = $entry['node'];
            $d = (array) $n['data'];
            if (in_array($n['kind'], self::ACTIONS, true)) {
                $actions++;
            }
            if ($oldExtension && ! $warnedExtension && in_array($n['kind'], self::NEW_EXTENSION, true)) {
                $warnedExtension = true;
                $this->warn($id, 'This step needs the LinkedIn extension ' . LinkedinFlows::EXTENSION_VERSION . ' (you have ' . ($context['version'] ?: 'none') . '). People wait here until you update it in LinkedIn > Settings.');
            }
            switch ($n['kind']) {
                case 'start':
                    if ($entry['lane'] !== 0 || $entry['number'] !== 1) {
                        $this->error($id, 'There can be only one Start, at the very top.');
                    }
                    if (empty($d['search']) && empty($d['campaigns']) && empty($d['contacts']) && empty($d['commenters'])) {
                        $this->error($id, 'Pick who goes in: people from a LinkedIn search, your connections, or people who comment on your posts.');
                    }
                    if (! empty($d['search']) && ($problem = self::searchProblem($d))) {
                        $this->error($id, $problem);
                    }
                    break;
                case 'comment_post':
                    if (trim((string) $d['instruction']) === '') {
                        $this->error($id, 'Tell the AI how to comment.');
                    }
                    break;
                case 'connect':
                    if ($d['note'] === 'template' && (int) $d['templateId'] < 1) {
                        $this->error($id, 'Pick a saved connect note, or send it without a note.');
                    } elseif ($d['note'] === 'template' && $templates !== [] && ! isset($templates[(int) $d['templateId']])) {
                        $this->error($id, 'The saved note it uses was deleted. Pick another one.');
                    }
                    if ($onlyContacts) {
                        $this->warn($id, 'Your connections are connected already: this step will just move them on.');
                    }
                    break;
                case 'message':
                    if ($d['mode'] === 'write' && trim((string) $d['text']) === '') {
                        $this->error($id, 'Write the message.');
                    } elseif ($d['mode'] === 'template' && (int) $d['templateId'] < 1) {
                        $this->error($id, 'Pick a saved message.');
                    } elseif ($d['mode'] === 'template' && $templates !== [] && ! isset($templates[(int) $d['templateId']])) {
                        $this->error($id, 'The saved message it uses was deleted. Pick another one.');
                    } elseif ($d['mode'] === 'ai' && trim((string) $d['instruction']) === '') {
                        $this->error($id, 'Tell the AI what to write.');
                    }
                    if (! $onlyContacts && ! $this->connectedHere($id)) {
                        $this->warn($id, 'Only your 1st-degree connections can get a message. Put this under "Accepted" or "Are we connected? > Yes"; anyone else is moved on without a message.');
                    }
                    break;
                case 'ai_reply':
                    if (trim((string) $d['instruction']) === '') {
                        $this->error($id, 'Tell the AI how to reply.');
                    }
                    if ((int) $d['delayMin'] > (int) $d['delayMax']) {
                        $this->error($id, 'The shortest wait before sending is longer than the longest.');
                    }
                    if (! $this->underReply($id)) {
                        $this->warn($id, 'An AI reply answers their message. It works best under "Replied" or after an AI decision.');
                    }
                    break;
                case 'decision':
                    $named = array_filter((array) $d['branches'], fn ($b) => $b['key'] !== self::OTHER_BRANCH);
                    if (count($named) < 1) {
                        $this->error($id, 'Add at least one choice for the AI (for example "Interested").');
                    }
                    $seen = [];
                    foreach ($named as $b) {
                        $l = mb_strtolower(trim((string) $b['label']));
                        if ($l === '') {
                            $this->error($id, 'Every choice needs a name.');
                        } elseif (isset($seen[$l])) {
                            $this->error($id, 'Two choices are both called "' . $b['label'] . '".');
                        }
                        $seen[$l] = true;
                    }
                    if (! $this->underReply($id)) {
                        $this->warn($id, 'An AI decision reads their reply. Put it under "Replied" of a "Wait for a reply" step.');
                    }
                    break;
                case 'wait':
                    if ((int) $d['min'] < 1) {
                        $this->error($id, 'Set how long to wait.');
                    } elseif ((int) $d['max'] < (int) $d['min']) {
                        $this->error($id, 'The longest wait is shorter than the shortest.');
                    }
                    break;
                case 'wait_reply':
                    if ((int) $d['amount'] < 1) {
                        $this->error($id, 'Set how long to wait.');
                    }
                    if (! $this->hasAbove($id, self::MESSAGES) && ! $this->reachedByGoto($id)) {
                        $this->warn($id, 'Nobody was messaged above this step, so there is nothing to reply to yet.');
                    }
                    break;
                case 'wait_accept':
                    if (! $this->hasAbove($id, ['connect'])) {
                        $this->warn($id, 'There is no "Send a connect request" above this step: people not invited go down "Not accepted" at once (your connections down "Accepted").');
                    }
                    break;
                case 'reply_comment':
                    if (trim((string) $d['instruction']) === '') {
                        $this->error($id, 'Tell the AI how to reply.');
                    }
                    if (empty($sd['commenters']) && ! $this->hasAbove($id, ['check_comments'], 'commented')) {
                        $this->warn($id, 'This answers their comment on one of your posts. Put it under "Did they comment on my posts? > Commented", or let people who comment on your posts in at Start.');
                    }
                    break;
                case 'comment_answered':
                    if (! $this->hasAbove($id, ['comment_post'])) {
                        $this->warn($id, 'There is no "Comment on their recent post" above this step, so there is no comment of yours to answer.');
                    }
                    break;
                case 'notify':
                    if (empty($d['notify']) && trim((string) $d['stage']) === '') {
                        $this->warn($id, 'This step does nothing yet. Tick "Tell me" or set a stage.');
                    }
                    break;
                case 'goto':
                    $t = (string) $d['target'];
                    if ($t === '' || ! isset($this->index[$t])) {
                        $this->error($id, 'Pick the step to go to.');
                    } elseif ($t === $id) {
                        $this->error($id, 'A step cannot go to itself.');
                    } elseif (($this->index[$t]['node']['kind'] ?? '') === 'start') {
                        $this->error($id, 'Go to cannot jump back to Start.');
                    } elseif ($this->loopWithoutWait($t, $id)) {
                        $this->error($id, 'This jump makes a loop with no waiting in it. Add a Wait or a "Wait for a reply" step in the loop.');
                    }
                    break;
            }
        }
        if ($actions === 0 && $steps !== []) {
            $this->error(null, 'Add at least one step that does something on LinkedIn (connect, message, comment, like...).');
        }

        return $this;
    }

    public function errors(): array
    {
        return array_map(fn ($e) => ['nodeId' => $e['nodeId'], 'message' => $e['message']], $this->errors);
    }

    public function warnings(): array
    {
        return $this->warnings;
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    public function firstError(): ?string
    {
        $e = $this->errors[0] ?? null;

        return $e ? (($e['nodeId'] ? $this->label($e['nodeId']) . ': ' : '') . $e['message']) : null;
    }

    // ==================== internals ====================

    protected function error(?string $nodeId, string $message, bool $structural = false): void
    {
        $this->errors[] = ['nodeId' => $nodeId, 'message' => $message, 'structural' => $structural];
    }

    protected function warn(?string $nodeId, string $message): void
    {
        $this->warnings[] = ['nodeId' => $nodeId, 'message' => $message];
    }

    /** Under "Replied", an AI decision, or reached by a Go to. */
    protected function underReply(string $id): bool
    {
        foreach ($this->index[$id]['ancestors'] ?? [] as [$aid, $key]) {
            $kind = $this->index[$aid]['node']['kind'] ?? null;
            if (($kind === 'wait_reply' && $key === 'replied') || $kind === 'decision') {
                return true;
            }
        }

        return $this->reachedByGoto($id);
    }

    /** Under "Accepted", "Are we connected? > Yes", or a reply (they wrote to me, so we can talk). */
    protected function connectedHere(string $id): bool
    {
        foreach ($this->index[$id]['ancestors'] ?? [] as [$aid, $key]) {
            $kind = $this->index[$aid]['node']['kind'] ?? null;
            if (($kind === 'wait_accept' && $key === 'accepted') || ($kind === 'is_connected' && $key === 'yes')
                || ($kind === 'wait_reply' && $key === 'replied') || $kind === 'decision') {
                return true;
            }
        }

        return $this->reachedByGoto($id);
    }

    protected function reachedByGoto(string $id): bool
    {
        foreach ($this->index as $e) {
            if ($e['node']['kind'] === 'goto' && ($e['node']['data']['target'] ?? '') === $id) {
                return true;
            }
        }

        return false;
    }

    /** A jump back to one of its own ancestors with no waiting step on the way makes a loop. */
    protected function loopWithoutWait(string $target, string $gotoId): bool
    {
        $ids = array_column($this->index[$gotoId]['ancestors'] ?? [], 0);
        $pos = array_search($target, $ids, true);
        if ($pos === false) {
            return false;
        }
        foreach (array_slice($ids, $pos) as $on) {
            if (in_array($this->index[$on]['node']['kind'] ?? '', self::WAITING, true)) {
                return false;
            }
        }

        return true;
    }

    protected function buildIndex(): void
    {
        $this->index = [];
        $this->counter = 0;
        $this->indexLane($this->graph['steps'], [], 0);
    }

    protected function indexLane(array $steps, array $ancestors, int $lane): void
    {
        $count = count($steps);
        foreach ($steps as $i => $node) {
            $id = $node['id'];
            $this->counter++;
            $this->index[$id] = ['node' => $node, 'next' => $i + 1 < $count ? $steps[$i + 1]['id'] : null,
                'ancestors' => $ancestors, 'number' => $this->counter, 'lane' => $lane];
            if ($i < $count - 1 && (in_array($node['kind'], self::BRANCHING, true) || in_array($node['kind'], self::TERMINAL, true))) {
                $this->error($id, 'Nothing can come after this step. Put the next steps inside its paths.', true);
            }
            foreach ((array) ($node['branches'] ?? []) as $b) {
                $this->indexLane($b['steps'], array_merge($ancestors, [[$id, $b['key']]]), $lane + 1);
            }
            $ancestors[] = [$id, null];
        }
    }

    protected function cleanLane($steps, int $depth): array
    {
        if (! is_array($steps) || $depth > 40) {
            return [];
        }
        $clean = [];
        foreach (array_values($steps) as $step) {
            if (! is_array($step)) {
                continue;
            }
            $kind = (string) ($step['kind'] ?? '');
            if (! in_array($kind, self::KINDS, true)) {
                $this->error(null, 'A step of an unknown kind ("' . mb_substr($kind, 0, 30) . '") was left out.', true);
                continue;
            }
            $id = (string) ($step['id'] ?? '');
            if (! preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) || isset($this->seenIds[$id])) {
                do {
                    $id = 'n' . substr(bin2hex(random_bytes(4)), 0, 7);
                } while (isset($this->seenIds[$id]));
            }
            $this->seenIds[$id] = true;
            $data = $this->cleanData($kind, is_array($step['data'] ?? null) ? $step['data'] : []);
            $node = ['id' => $id, 'kind' => $kind, 'data' => $data];
            if (in_array($kind, self::BRANCHING, true)) {
                $given = [];
                foreach ((array) ($step['branches'] ?? []) as $b) {
                    if (is_array($b) && isset($b['key'])) {
                        $given[(string) $b['key']] = $b;
                    }
                }
                $node['branches'] = [];
                foreach (self::branchDefs($kind, $data) as $key => $label) {
                    $node['branches'][] = ['key' => $key, 'label' => $label, 'steps' => $this->cleanLane($given[$key]['steps'] ?? [], $depth + 1)];
                }
            }
            $clean[] = $node;
        }

        return $clean;
    }

    /** key => label of a branching kind's paths. */
    /** What is wrong with a Start step's LinkedIn search, in plain words (null when it can be searched). */
    public static function searchProblem(array $d): ?string
    {
        if (($d['searchMode'] ?? 'builder') === 'builder') {
            return trim((string) ($d['searchKeywords'] ?? '')) === '' && trim((string) ($d['searchTitle'] ?? '')) === ''
                ? 'Type some keywords or a job title to search for, or paste the address of a LinkedIn people search.' : null;
        }
        $url = trim((string) ($d['searchUrl'] ?? ''));
        if ($url === '') {
            return 'Paste the address of a LinkedIn people search.';
        }
        if (! \App\Models\LinkedinCampaign::isSearchUrl($url)) {
            return str_contains($url, '/sales/')
                ? 'Sales Navigator searches are not supported. Make the same search on regular LinkedIn (People results) and paste that address.'
                : 'That is not a LinkedIn people search. On LinkedIn, search for people, set the filters, then copy the address from the browser bar.';
        }

        return null;
    }

    /** The search address a Start step's search reads (built from the keywords, or the pasted one). */
    public static function searchUrl(array $d): string
    {
        return ($d['searchMode'] ?? 'builder') === 'url'
            ? trim((string) ($d['searchUrl'] ?? ''))
            : \App\Models\LinkedinCampaign::buildSearchUrl($d['searchKeywords'] ?? null, $d['searchTitle'] ?? null, (array) ($d['searchNetwork'] ?? ['S', 'O']));
    }

    public static function branchDefs(string $kind, array $d): array
    {
        return match ($kind) {
            'wait_accept' => ['accepted' => 'Accepted', 'not_accepted' => 'Not accepted after ' . self::days((int) ($d['days'] ?? 14))],
            'is_connected' => ['yes' => 'Yes, connected', 'no' => 'Not connected'],
            'wait_reply' => ['replied' => 'Replied', 'no_reply' => 'No reply after ' . self::duration((int) ($d['amount'] ?? 0), (string) ($d['unit'] ?? 'days'))],
            'check_comments' => ['commented' => 'Commented', 'not_yet' => 'No comment after ' . self::days((int) ($d['days'] ?? 7))],
            'comment_answered' => ['replied' => 'Answered my comment', 'no_reply' => 'No answer after ' . self::days((int) ($d['days'] ?? 5))],
            'decision' => (function () use ($d) {
                $defs = [];
                foreach ((array) ($d['branches'] ?? []) as $b) {
                    if (($b['key'] ?? '') !== self::OTHER_BRANCH) {
                        $defs[$b['key']] = ($b['label'] ?? '') !== '' ? $b['label'] : 'Choice';
                    }
                }

                return $defs + [self::OTHER_BRANCH => self::OTHER_LABEL];
            })(),
            default => [],
        };
    }

    public static function duration(int $amount, string $unit): string
    {
        $unit = in_array($unit, self::UNITS, true) ? $unit : 'days';

        return $amount . ' ' . ($amount === 1 ? rtrim($unit, 's') : $unit);
    }

    public static function days(int $n): string
    {
        return $n . ' day' . ($n === 1 ? '' : 's');
    }

    /** Only the fields each kind uses, with the right types and limits. */
    protected function cleanData(string $kind, array $data): array
    {
        $str = function (string $key, int $max, string $default = '') use ($data): string {
            $v = $data[$key] ?? $default;

            return is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : $default;
        };
        $int = function (string $key, int $min, int $max, int $default) use ($data): int {
            $v = $data[$key] ?? $default;

            return is_numeric($v) ? max($min, min($max, (int) $v)) : $default;
        };
        $bool = function (string $key, bool $default = false) use ($data): bool {
            return array_key_exists($key, $data) ? (filter_var($data[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default) : $default;
        };
        $pick = function (string $key, array $allowed, string $default) use ($data): string {
            $v = (string) ($data[$key] ?? $default);

            return in_array($v, $allowed, true) ? $v : $default;
        };
        $unit = $pick('unit', self::UNITS, 'days');
        $maxFor = fn (string $u) => $u === 'minutes' ? 525600 : ($u === 'hours' ? 8760 : 365);

        switch ($kind) {
            case 'start':
                $ids = [];
                foreach ((array) ($data['campaignIds'] ?? []) as $v) {
                    if (is_numeric($v) && (int) $v > 0) {
                        $ids[] = (int) $v;
                    }
                }

                $sid = $data['searchId'] ?? null;
                $network = array_values(array_intersect(['F', 'S', 'O'], array_map('strval', (array) ($data['searchNetwork'] ?? ['S', 'O']))));

                return [
                    // People from a LinkedIn search (its search record: linkedin_campaigns, searchId; LinkedinFlows::syncSearch)
                    'search' => $bool('search'),
                    'searchId' => is_numeric($sid) && (int) $sid > 0 ? (int) $sid : null,
                    'searchMode' => $pick('searchMode', ['builder', 'url'], 'builder'),
                    'searchKeywords' => $str('searchKeywords', 255),
                    'searchTitle' => $str('searchTitle', 255),
                    'searchNetwork' => $network ?: ['S', 'O'],
                    'searchUrl' => $str('searchUrl', 4000),
                    'maxProspects' => $int('maxProspects', 1, 5000, 500),
                    'engageMode' => $pick('engageMode', array_keys(\App\Models\LinkedinCampaign::ENGAGE_MODES), 'off'),
                    'engageWhileOff' => $bool('engageWhileOff'),
                    'searchNotes' => $str('searchNotes', 2000),
                    // People found by a campaign search before 2026-12-15 that no flow owns (kept for flows made then)
                    'campaigns' => $bool('campaigns'),
                    'campaignIds' => array_slice(array_values(array_unique($ids)), 0, 50),
                    'stage' => $pick('stage', ['new', 'connected', 'both'], 'new'),
                    'contacts' => $bool('contacts'),
                    'commenters' => $bool('commenters'),
                    'commenterDays' => $int('commenterDays', 1, 60, 14),
                    'words' => $str('words', 500),
                    'exclude' => $str('exclude', 2000),
                    'perDay' => $int('perDay', 1, 100, 10),
                ];
            case 'view_profile':
            case 'follow':
            case 'is_connected':
                return [];
            case 'like_post':
                return ['lookbackDays' => $int('lookbackDays', 1, 60, 14), 'waitDays' => $int('waitDays', 0, 30, 0)];
            case 'comment_post':
                return [
                    'instruction' => $str('instruction', 4000),
                    'approval' => $pick('approval', ['approve', 'auto'], 'approve'),
                    'like' => $bool('like', true),
                    'lookbackDays' => $int('lookbackDays', 1, 60, 14),
                    'waitDays' => $int('waitDays', 0, 30, 0),
                ];
            case 'connect':
                $t = $data['templateId'] ?? null;

                // withoutNote: while LinkedIn takes no notes (notesBlockedUntil), send without one, or wait until it does
                return ['note' => $pick('note', ['none', 'template', 'ai'], 'none'), 'templateId' => is_numeric($t) && (int) $t > 0 ? (int) $t : null,
                    'withoutNote' => $pick('withoutNote', ['send', 'wait'], 'send')];
            case 'wait':
                $min = min($int('min', 0, 525600, 1), $maxFor($unit));

                return ['min' => $min, 'max' => max($min, min($int('max', 0, 525600, $min), $maxFor($unit))), 'unit' => $unit,
                    'weekdaysOnly' => $bool('weekdaysOnly'), 'activeHours' => $bool('activeHours', true)];
            case 'wait_accept':
                return ['days' => $int('days', 1, 90, 14), 'withdraw' => $bool('withdraw')];
            case 'message':
                $t = $data['templateId'] ?? null;

                return [
                    // welcome: the AI's thank-you to someone who just accepted (LinkedinAi::welcomeMessage, within 7 days of accepting)
                    'mode' => $pick('mode', ['write', 'template', 'ai', 'welcome'], 'ai'),
                    'text' => $str('text', 8000),
                    'templateId' => is_numeric($t) && (int) $t > 0 ? (int) $t : null,
                    'instruction' => $str('instruction', 4000),
                    'approval' => $pick('approval', ['approve', 'auto'], 'approve'),
                    // written when they get here, sent this many hours later
                    'delayHours' => $int('delayHours', 0, 336, 0),
                    // a follow-up: only if an earlier message of this flow went out to them
                    'onlyAfterSent' => $bool('onlyAfterSent'),
                ];
            case 'wait_reply':
                return ['amount' => min($int('amount', 0, 525600, 3), $maxFor($unit)), 'unit' => $unit, 'weekdaysOnly' => $bool('weekdaysOnly')];
            case 'decision':
                $branches = [];
                $keys = [];
                foreach ((array) ($data['branches'] ?? []) as $b) {
                    if (! is_array($b)) {
                        continue;
                    }
                    $key = strtolower((string) ($b['key'] ?? ''));
                    if ($key === self::OTHER_BRANCH) {
                        continue;
                    }
                    if (! preg_match('/^[a-z0-9_]{1,40}$/', $key) || isset($keys[$key])) {
                        $key = 'b' . substr(bin2hex(random_bytes(3)), 0, 5);
                    }
                    $keys[$key] = true;
                    $branches[] = ['key' => $key, 'label' => mb_substr(trim((string) ($b['label'] ?? '')), 0, 60),
                        'description' => mb_substr(trim((string) ($b['description'] ?? '')), 0, 300)];
                    if (count($branches) >= self::MAX_CHOICES) {
                        break;
                    }
                }

                return ['instruction' => $str('instruction', 4000), 'branches' => $branches];
            case 'ai_reply':
                $min = $int('delayMin', 0, 1440, 20);

                return ['instruction' => $str('instruction', 4000), 'facts' => $str('facts', 4000), 'approval' => $pick('approval', ['approve', 'auto'], 'approve'),
                    'delayMin' => $min, 'delayMax' => $int('delayMax', 0, 1440, max($min, 90))];
            case 'check_comments':
                return ['days' => $int('days', 1, 60, 7), 'lookbackDays' => $int('lookbackDays', 0, 60, 14)];
            case 'reply_comment':
                return ['instruction' => $str('instruction', 4000), 'approval' => $pick('approval', ['approve', 'auto'], 'approve'), 'like' => $bool('like', true)];
            case 'comment_answered':
                return ['days' => $int('days', 1, 30, 5)];
            case 'notify':
                return ['notify' => $bool('notify', true), 'message' => $str('message', 500), 'stage' => $str('stage', 60)];
            case 'end':
                return ['outcome' => $str('outcome', 120)];
            case 'goto':
                $t = (string) ($data['target'] ?? '');

                return ['target' => preg_match('/^[A-Za-z0-9_-]{1,40}$/', $t) ? $t : ''];
        }

        return [];
    }
}
