<?php

namespace App\Modules\OutreachEngine\Services\Flows;

/**
 * Reads, cleans and checks an AI flow's JSON (the shape the shared builder in
 * public/ai-flow/ai-flow-builder.js edits), and answers the engine's questions:
 * which step comes next, where does a branch start, what number is this step.
 *
 * The JSON (version 1) is a tree of "lanes" (ordered step lists):
 *
 *   {"version": 1, "steps": [
 *     {"id": "s1", "kind": "start", "data": {...}},
 *     {"id": "s2", "kind": "send",  "data": {...}},
 *     {"id": "s3", "kind": "wait_reply", "data": {...}, "branches": [
 *        {"key": "replied",  "label": "Replied",  "steps": [ ... ]},
 *        {"key": "no_reply", "label": "No reply", "steps": [ ... ]}
 *     ]}
 *   ]}
 *
 * A step with branches, and an End / Go to step, is always the last step of its lane.
 * A lane that runs out of steps ends the lead's run. "Go to" jumps to any other step.
 *
 * Lead Finder kinds: start, send, wait, wait_reply, decision, ai_reply, mark, handoff, end, goto.
 * "Hand over to me" (handoff) ends the flow for the lead and puts the conversation in the
 * owner's Inbox, to carry on by hand from the company's mailbox.
 */
class FlowGraph
{
    const VERSION = 1;

    const KINDS = ['start', 'send', 'wait', 'wait_reply', 'decision', 'ai_reply', 'mark', 'handoff', 'end', 'goto'];

    const BRANCHING = ['wait_reply', 'decision'];

    const TERMINAL = ['handoff', 'end', 'goto'];

    /** Steps where a run sits and waits (a loop needs one of these). */
    const WAITING = ['wait', 'wait_reply', 'send', 'ai_reply'];

    const KIND_LABELS = [
        'start' => 'Start',
        'send' => 'Send email',
        'wait' => 'Wait',
        'wait_reply' => 'Wait for a reply',
        'decision' => 'AI decision',
        'ai_reply' => 'AI reply',
        'mark' => 'Notify me / mark',
        'handoff' => 'Hand over to me',
        'end' => 'End',
        'goto' => 'Go to step',
    ];

    const OTHER_BRANCH = 'other';

    const OTHER_LABEL = 'Anything else';

    const MAX_STEPS = 200;

    const MAX_DECISION_BRANCHES = 12;

    /** Longest any wait may be, in minutes (a year). */
    const MAX_WAIT_MINUTES = 525600;

    protected array $graph = ['version' => self::VERSION, 'steps' => []];

    /** id => ['node' => array, 'next' => ?string, 'ancestors' => [[id, branchKey|null], ...], 'number' => int, 'lane' => int] */
    protected array $index = [];

    /** @var array<int, array{nodeId: ?string, message: string}> */
    protected array $errors = [];

    /** @var array<int, array{nodeId: ?string, message: string}> */
    protected array $warnings = [];

    protected int $counter = 0;

    /**
     * @param  string|array|null  $raw  JSON text or an already-decoded array
     */
    public static function from($raw): self
    {
        $graph = new self();

        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (!is_array($raw)) {
            $raw = [];
        }

        $graph->graph = [
            'version' => self::VERSION,
            'steps' => $graph->normalizeLane($raw['steps'] ?? [], 0),
        ];
        $graph->buildIndex();

        return $graph;
    }

    // ==================== READING ====================

    /** The cleaned flow JSON. */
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
        if ($id === null || !isset($this->index[$id])) {
            return null;
        }

        return $this->index[$id]['node'];
    }

    public function has(?string $id): bool
    {
        return $id !== null && isset($this->index[$id]);
    }

    /** The step after this one in its lane, or null (the run ends there). */
    public function next(string $id): ?string
    {
        return $this->index[$id]['next'] ?? null;
    }

    /** The first step of a branch, or null when the branch is empty (the run ends). */
    public function branchFirst(string $id, string $key): ?string
    {
        $node = $this->node($id);

        foreach ((array) ($node['branches'] ?? []) as $branch) {
            if ($branch['key'] === $key) {
                return isset($branch['steps'][0]['id']) ? (string) $branch['steps'][0]['id'] : null;
            }
        }

        return null;
    }

    /** key => label for a branching step. */
    public function branchLabels(string $id): array
    {
        $labels = [];
        $node = $this->node($id);

        foreach ((array) ($node['branches'] ?? []) as $branch) {
            $labels[$branch['key']] = $branch['label'];
        }

        return $labels;
    }

    public function start(): ?array
    {
        $first = $this->graph['steps'][0] ?? null;

        return $first && $first['kind'] === 'start' ? $first : null;
    }

    /** The step a new lead goes to after Start. */
    public function firstAfterStart(): ?string
    {
        $start = $this->start();

        return $start ? $this->next($start['id']) : null;
    }

    /** id => node, in step-number order. */
    public function nodes(): array
    {
        $nodes = [];

        foreach ($this->index as $id => $entry) {
            $nodes[$id] = $entry['node'];
        }

        return $nodes;
    }

    /** The paths a step sits on, from the top: ["Replied", "Interested"]; empty on the main line. */
    public function pathOf(string $id): array
    {
        $out = [];

        foreach ((array) ($this->index[$id]['ancestors'] ?? []) as [$parent, $key]) {
            if ($key !== null) {
                $out[] = $this->branchLabels($parent)[$key] ?? $key;
            }
        }

        return $out;
    }

    public function number(string $id): int
    {
        return (int) ($this->index[$id]['number'] ?? 0);
    }

    /** "Step 3 · Send email" (plus its own title where it has one). */
    public function label(?string $id): string
    {
        $node = $this->node($id);

        if (!$node) {
            return 'A removed step';
        }

        $label = 'Step ' . $this->number($id) . ' · ' . (self::KIND_LABELS[$node['kind']] ?? $node['kind']);
        $title = $this->title($node);

        return $title !== '' ? $label . ': ' . $title : $label;
    }

    /** A short title a person recognises the step by. */
    public function title(array $node): string
    {
        $data = (array) ($node['data'] ?? []);

        switch ($node['kind']) {
            case 'send':
                if (($data['mode'] ?? '') === 'ai') {
                    return 'written by the AI';
                }

                return mb_substr(trim((string) ($data['subject'] ?? '')), 0, 60);
            case 'end':
                return mb_substr(trim((string) ($data['outcome'] ?? '')), 0, 60);
            case 'handoff':
                return mb_substr(trim((string) ($data['note'] ?? '')), 0, 60);
            case 'mark':
                return mb_substr(trim((string) ($data['stage'] ?? '')), 0, 60);
            default:
                return '';
        }
    }

    public function usesAi(): bool
    {
        foreach ($this->index as $entry) {
            $node = $entry['node'];

            if (in_array($node['kind'], ['decision', 'ai_reply'], true)) {
                return true;
            }

            if ($node['kind'] === 'send' && ($node['data']['mode'] ?? '') === 'ai') {
                return true;
            }
        }

        return false;
    }

    /**
     * The emails a lead gets when nobody replies, in order: from Start down the main
     * lane, taking "No reply" at each "Wait for a reply" and stopping at an AI decision,
     * an AI reply, an End or a Go to. Each entry: the Send step's id and the step after it.
     *
     * @return array<int, array{id: string, after: ?string}>
     */
    public function mainSends(): array
    {
        $sends = [];
        $id = $this->firstAfterStart();
        $seen = [];

        while ($id !== null && !isset($seen[$id])) {
            $seen[$id] = true;
            $node = $this->node($id);

            if (!$node) {
                break;
            }

            switch ($node['kind']) {
                case 'send':
                    $sends[] = ['id' => $id, 'after' => $this->next($id)];
                    $id = $this->next($id);
                    break;
                case 'wait_reply':
                    $id = $this->branchFirst($id, 'no_reply');
                    break;
                case 'wait':
                case 'mark':
                    $id = $this->next($id);
                    break;
                default:
                    $id = null;
            }
        }

        return $sends;
    }

    /** Is there a Send email / AI reply step above this one on its path? */
    public function hasSendAbove(string $id): bool
    {
        foreach ($this->index[$id]['ancestors'] ?? [] as [$ancestorId]) {
            $kind = $this->index[$ancestorId]['node']['kind'] ?? null;

            if (in_array($kind, ['send', 'ai_reply'], true)) {
                return true;
            }
        }

        return false;
    }

    // ==================== CHECKING ====================

    /**
     * Check the flow. $context:
     *   templates => [id => ['subject' => string, 'off' => bool]]  saved templates the Send steps may use
     *                (off = switched off in Templates: the step is skipped)
     */
    public function validate(array $context = []): self
    {
        $this->errors = $this->errors ? array_values(array_filter($this->errors, function ($e) {
            return !empty($e['structural']);
        })) : [];
        $this->warnings = [];

        $steps = $this->graph['steps'];

        if (empty($steps) || $steps[0]['kind'] !== 'start') {
            $this->error(null, 'The flow must begin with a Start step.');
        }

        if (count($this->index) > self::MAX_STEPS) {
            $this->error(null, 'A flow can have at most ' . self::MAX_STEPS . ' steps.');
        }

        $sends = 0;
        $templates = (array) ($context['templates'] ?? []);

        foreach ($this->index as $id => $entry) {
            $node = $entry['node'];
            $data = (array) $node['data'];

            switch ($node['kind']) {
                case 'start':
                    if ($entry['lane'] !== 0 || $entry['number'] !== 1) {
                        $this->error($id, 'There can be only one Start, at the very top.');
                    }
                    break;

                case 'send':
                    $sends++;
                    $first = !$this->hasSendAbove($id) || ($data['thread'] ?? 'reply') === 'new';

                    if ($data['mode'] === 'write') {
                        if (trim(strip_tags((string) $data['body'])) === '') {
                            $this->error($id, 'Write the email.');
                        }
                        if ($first && trim((string) $data['subject']) === '') {
                            $this->error($id, 'This can be the first email they get, so it needs a subject line.');
                        }
                    } elseif ($data['mode'] === 'template') {
                        $templateId = (int) ($data['templateId'] ?? 0);

                        if ($templateId <= 0) {
                            $this->error($id, 'Pick a saved template.');
                        } elseif (!empty($context['templates']) && !isset($templates[$templateId])) {
                            $this->error($id, 'The saved template it uses was deleted. Pick another one.');
                        } elseif ($first && isset($templates[$templateId]) && trim((string) ($templates[$templateId]['subject'] ?? '')) === '') {
                            $this->error($id, 'This can be the first email they get, and that template has no subject line.');
                        }

                        if ($templateId > 0 && !empty($templates[$templateId]['off'])) {
                            $this->warn($id, $this->hasSendAbove($id)
                                ? 'This template is switched off in Templates, so leads skip this email.'
                                : 'This template is switched off in Templates, so no new leads go in until you switch it on.');
                        }
                    } elseif (trim((string) $data['instruction']) === '') {
                        $this->error($id, 'Tell the AI what to write.');
                    }
                    break;

                case 'ai_reply':
                    $sends++;
                    if (trim((string) $data['instruction']) === '') {
                        $this->error($id, 'Tell the AI how to reply.');
                    }
                    if ((int) $data['delayMin'] > (int) $data['delayMax']) {
                        $this->error($id, 'The shortest wait before sending is longer than the longest.');
                    }
                    if (!$this->underReply($id)) {
                        $this->warn($id, 'An AI reply answers their reply. It works best under "Replied" or after an AI decision.');
                    }
                    break;

                case 'wait':
                case 'wait_reply':
                    if ((int) $data['amount'] < 1) {
                        $this->error($id, 'Set how long to wait.');
                    }
                    break;

                case 'decision':
                    $named = array_filter((array) $data['branches'], function ($b) {
                        return $b['key'] !== self::OTHER_BRANCH;
                    });

                    if (count($named) < 1) {
                        $this->error($id, 'Add at least one choice for the AI (for example "Interested").');
                    }

                    $seen = [];
                    foreach ($named as $branch) {
                        $label = mb_strtolower(trim((string) $branch['label']));

                        if ($label === '') {
                            $this->error($id, 'Every choice needs a name.');
                        } elseif (isset($seen[$label])) {
                            $this->error($id, 'Two choices are both called "' . $branch['label'] . '".');
                        }

                        $seen[$label] = true;
                    }

                    if (!$this->underReply($id)) {
                        $this->warn($id, 'An AI decision reads their reply. Put it under "Replied" of a "Wait for a reply" step.');
                    }
                    break;

                case 'mark':
                    if (empty($data['notify']) && empty($data['emailMe']) && ($data['interest'] ?? '') === '' && trim((string) $data['stage']) === '') {
                        $this->warn($id, 'This step does nothing yet. Tick "Notify me" or set a mark.');
                    }
                    break;

                case 'goto':
                    $target = (string) ($data['target'] ?? '');

                    if ($target === '' || !isset($this->index[$target])) {
                        $this->error($id, 'Pick the step to go to.');
                    } elseif ($target === $id) {
                        $this->error($id, 'A step cannot go to itself.');
                    } elseif (($this->index[$target]['node']['kind'] ?? '') === 'start') {
                        $this->error($id, 'Go to cannot jump back to Start.');
                    } elseif ($this->isLoopWithoutWait($target, $id)) {
                        $this->error($id, 'This jump makes a loop with no waiting in it. Add a "Wait for a reply" step in the loop.');
                    }
                    break;
            }
        }

        if ($sends === 0 && !empty($steps)) {
            $this->error(null, 'Add at least one Send email step.');
        }

        return $this;
    }

    public function errors(): array
    {
        return array_map(function ($e) {
            return ['nodeId' => $e['nodeId'], 'message' => $e['message']];
        }, $this->errors);
    }

    public function warnings(): array
    {
        return $this->warnings;
    }

    public function isValid(): bool
    {
        return empty($this->errors);
    }

    /** The first error as one sentence, with its step. */
    public function firstError(): ?string
    {
        $error = $this->errors[0] ?? null;

        if (!$error) {
            return null;
        }

        return ($error['nodeId'] ? $this->label($error['nodeId']) . ': ' : '') . $error['message'];
    }

    // ==================== INTERNALS ====================

    protected function error(?string $nodeId, string $message, bool $structural = false): void
    {
        $this->errors[] = ['nodeId' => $nodeId, 'message' => $message, 'structural' => $structural];
    }

    protected function warn(?string $nodeId, string $message): void
    {
        $this->warnings[] = ['nodeId' => $nodeId, 'message' => $message];
    }

    /** Is there a "Replied" branch, an AI decision or a Go to target above this step? */
    protected function underReply(string $id): bool
    {
        foreach ($this->index[$id]['ancestors'] ?? [] as [$ancestorId, $key]) {
            $kind = $this->index[$ancestorId]['node']['kind'] ?? null;

            if (($kind === 'wait_reply' && $key === 'replied') || $kind === 'decision') {
                return true;
            }
        }

        // reached by a Go to from somewhere that is under a reply
        foreach ($this->index as $otherId => $entry) {
            if ($entry['node']['kind'] === 'goto' && ($entry['node']['data']['target'] ?? '') === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Going from $gotoId back up to $target: do the steps on that path include a wait?
     * Only a jump to one of its own ancestors makes a loop by itself.
     */
    protected function isLoopWithoutWait(string $target, string $gotoId): bool
    {
        $ancestors = $this->index[$gotoId]['ancestors'] ?? [];
        $ids = array_column($ancestors, 0);
        $position = array_search($target, $ids, true);

        if ($position === false) {
            return false;
        }

        foreach (array_slice($ids, $position) as $onPath) {
            if (in_array($this->index[$onPath]['node']['kind'] ?? '', self::WAITING, true)) {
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

            $this->index[$id] = [
                'node' => $node,
                'next' => $i + 1 < $count ? $steps[$i + 1]['id'] : null,
                'ancestors' => $ancestors,
                'number' => $this->counter,
                'lane' => $lane,
            ];

            $isLast = $i === $count - 1;

            if (!$isLast && (in_array($node['kind'], self::BRANCHING, true) || in_array($node['kind'], self::TERMINAL, true))) {
                $this->error($id, 'Nothing can come after this step. Put the next steps inside its branches.', true);
            }

            if (!empty($node['branches'])) {
                foreach ($node['branches'] as $branch) {
                    $this->indexLane($branch['steps'], array_merge($ancestors, [[$id, $branch['key']]]), $lane + 1);
                }
            }

            $ancestors[] = [$id, null];
        }
    }

    /** Ids seen while cleaning, to drop duplicates. */
    protected array $seenIds = [];

    protected function normalizeLane($steps, int $depth): array
    {
        if (!is_array($steps) || $depth > 40) {
            return [];
        }

        $clean = [];

        foreach (array_values($steps) as $step) {
            if (!is_array($step)) {
                continue;
            }

            $kind = (string) ($step['kind'] ?? '');

            if (!in_array($kind, self::KINDS, true)) {
                $this->error(null, 'A step of an unknown kind ("' . mb_substr($kind, 0, 30) . '") was left out.', true);
                continue;
            }

            $id = (string) ($step['id'] ?? '');

            if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) || isset($this->seenIds[$id])) {
                $id = $this->freshId();
            }

            $this->seenIds[$id] = true;
            $data = $this->normalizeData($kind, is_array($step['data'] ?? null) ? $step['data'] : []);
            $node = ['id' => $id, 'kind' => $kind, 'data' => $data];

            if (in_array($kind, self::BRANCHING, true)) {
                $given = [];
                foreach ((array) ($step['branches'] ?? []) as $branch) {
                    if (is_array($branch) && isset($branch['key'])) {
                        $given[(string) $branch['key']] = $branch;
                    }
                }

                $node['branches'] = [];
                foreach ($this->branchDefs($kind, $data) as $key => $label) {
                    $node['branches'][] = [
                        'key' => $key,
                        'label' => $label,
                        'steps' => $this->normalizeLane($given[$key]['steps'] ?? [], $depth + 1),
                    ];
                }
            }

            $clean[] = $node;
        }

        return $clean;
    }

    protected function freshId(): string
    {
        do {
            $id = 'n' . substr(bin2hex(random_bytes(4)), 0, 7);
        } while (isset($this->seenIds[$id]));

        return $id;
    }

    /** key => label of a branching kind's branches. */
    public static function branchDefs(string $kind, array $data): array
    {
        if ($kind === 'wait_reply') {
            return [
                'replied' => 'Replied',
                'no_reply' => 'No reply after ' . self::durationText((int) ($data['amount'] ?? 0), (string) ($data['unit'] ?? 'days')),
            ];
        }

        if ($kind === 'decision') {
            $defs = [];
            foreach ((array) ($data['branches'] ?? []) as $branch) {
                if ($branch['key'] !== self::OTHER_BRANCH) {
                    $defs[$branch['key']] = $branch['label'] !== '' ? $branch['label'] : 'Choice';
                }
            }
            $defs[self::OTHER_BRANCH] = self::OTHER_LABEL;

            return $defs;
        }

        return [];
    }

    public static function durationText(int $amount, string $unit): string
    {
        $unit = in_array($unit, ['minutes', 'hours', 'days'], true) ? $unit : 'days';
        $word = rtrim($unit, 's');

        return $amount . ' ' . ($amount === 1 ? $word : $unit);
    }

    /**
     * Keep only the fields each kind uses, with the right types and limits.
     */
    protected function normalizeData(string $kind, array $data): array
    {
        $str = function ($key, int $max, string $default = '') use ($data): string {
            $value = $data[$key] ?? $default;

            return is_scalar($value) ? mb_substr(trim((string) $value), 0, $max) : $default;
        };
        $int = function ($key, int $min, int $max, int $default) use ($data): int {
            $value = $data[$key] ?? $default;

            return is_numeric($value) ? max($min, min($max, (int) $value)) : $default;
        };
        $bool = function ($key, bool $default = false) use ($data): bool {
            if (!array_key_exists($key, $data)) {
                return $default;
            }

            return filter_var($data[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
        };
        $pick = function ($key, array $allowed, string $default) use ($data): string {
            $value = (string) ($data[$key] ?? $default);

            return in_array($value, $allowed, true) ? $value : $default;
        };
        $unit = $pick('unit', ['minutes', 'hours', 'days'], 'days');

        switch ($kind) {
            case 'start':
                $list = function ($key, int $max) use ($data): array {
                    $out = [];
                    foreach ((array) ($data[$key] ?? []) as $value) {
                        if (is_scalar($value) && trim((string) $value) !== '') {
                            $out[] = mb_substr(trim((string) $value), 0, $max);
                        }
                    }

                    return array_slice(array_values(array_unique($out)), 0, 50);
                };

                return [
                    'newLeads' => $bool('newLeads', true),
                    'onlyVerified' => $bool('onlyVerified', true),
                    'categories' => $list('categories', 120),
                    'batchIds' => $list('batchIds', 36),
                    // only leads from searches tagged with the flow's company
                    'companyBatches' => $bool('companyBatches'),
                    'perDay' => $int('perDay', 0, 500, 0),
                ];

            case 'send':
                $templateId = $data['templateId'] ?? null;

                return [
                    'mode' => $pick('mode', ['write', 'template', 'ai'], 'write'),
                    'templateId' => is_numeric($templateId) && (int) $templateId > 0 ? (int) $templateId : null,
                    'subject' => $str('subject', 500),
                    'body' => $str('body', 100000),
                    'instruction' => $str('instruction', 4000),
                    'thread' => $pick('thread', ['reply', 'new'], 'reply'),
                    'approval' => $pick('approval', ['auto', 'approve'], 'auto'),
                ];

            case 'wait':
                return [
                    'amount' => min($int('amount', 0, self::MAX_WAIT_MINUTES, 1), $this->maxAmount($unit)),
                    'unit' => $unit,
                    'weekdaysOnly' => $bool('weekdaysOnly'),
                    'sendingHours' => $bool('sendingHours'),
                ];

            case 'wait_reply':
                return [
                    'amount' => min($int('amount', 0, self::MAX_WAIT_MINUTES, 3), $this->maxAmount($unit)),
                    'unit' => $unit,
                    'weekdaysOnly' => $bool('weekdaysOnly'),
                ];

            case 'decision':
                $branches = [];
                $keys = [];
                foreach ((array) ($data['branches'] ?? []) as $branch) {
                    if (!is_array($branch)) {
                        continue;
                    }

                    $key = strtolower((string) ($branch['key'] ?? ''));
                    if ($key === self::OTHER_BRANCH) {
                        continue;   // always added by the engine, last
                    }
                    if (!preg_match('/^[a-z0-9_]{1,40}$/', $key) || isset($keys[$key])) {
                        $key = 'b' . substr(bin2hex(random_bytes(3)), 0, 5);
                    }

                    $keys[$key] = true;
                    $branches[] = [
                        'key' => $key,
                        'label' => mb_substr(trim((string) ($branch['label'] ?? '')), 0, 60),
                        'description' => mb_substr(trim((string) ($branch['description'] ?? '')), 0, 300),
                    ];

                    if (count($branches) >= self::MAX_DECISION_BRANCHES) {
                        break;
                    }
                }

                return [
                    'instruction' => $str('instruction', 4000),
                    'branches' => $branches,
                ];

            case 'ai_reply':
                $min = $int('delayMin', 0, 1440, 10);

                return [
                    'instruction' => $str('instruction', 4000),
                    'facts' => $str('facts', 4000),
                    'approval' => $pick('approval', ['approve', 'auto'], 'approve'),
                    'delayMin' => $min,
                    'delayMax' => $int('delayMax', 0, 1440, max($min, 40)),
                ];

            case 'mark':
                return [
                    'notify' => $bool('notify', true),
                    'message' => $str('message', 500),
                    'emailMe' => $bool('emailMe'),
                    'interest' => $pick('interest', ['', 'interested', 'not_interested', 'unknown'], ''),
                    'stage' => $str('stage', 60),
                ];

            case 'end':
                return ['outcome' => $str('outcome', 120)];

            case 'handoff':
                return [
                    'note' => $str('note', 300),
                    'notify' => $bool('notify', true),
                    'emailMe' => $bool('emailMe'),
                    'interest' => $pick('interest', ['', 'interested', 'not_interested', 'unknown'], ''),
                ];

            case 'goto':
                $target = (string) ($data['target'] ?? '');

                return ['target' => preg_match('/^[A-Za-z0-9_-]{1,40}$/', $target) ? $target : ''];
        }

        return [];
    }

    protected function maxAmount(string $unit): int
    {
        return $unit === 'minutes' ? self::MAX_WAIT_MINUTES : ($unit === 'hours' ? 8760 : 365);
    }
}
