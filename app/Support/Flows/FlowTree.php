<?php

namespace App\Support\Flows;

/**
 * A flow's JSON as the shared builder (public/ai-flow/ai-flow-builder.js) edits it: read,
 * cleaned and checked, with the engine's questions answered (which step comes next, where a
 * path starts, what number a step has). Version 1, a tree of lanes:
 *
 *   {"version": 1, "steps": [
 *     {"id": "s1", "kind": "start", "data": {...}},
 *     {"id": "s2", "kind": "email", "data": {...}},
 *     {"id": "s3", "kind": "check", "data": {...}, "branches": [
 *        {"key": "yes", "label": "Yes", "steps": [ ... ]},
 *        {"key": "no", "label": "No", "steps": [ ... ]}
 *     ]}
 *   ]}
 *
 * A step with paths, and a terminal step (End, Go to), is always the last of its lane; a lane
 * that runs out of steps ends the run. Each module (Email flows, Marketplace manager) extends
 * this with its own kinds: what each kind keeps (cleanData), its paths (branchDefs) and what
 * is wrong with a step (check). Made on 2026-12-23 for those two; Lead Finder and LinkedIn
 * keep their own older copies of the same idea.
 */
abstract class FlowTree
{
    public const VERSION = 1;

    public const MAX_STEPS = 150;

    public const UNITS = ['minutes', 'hours', 'days'];

    protected array $graph = ['version' => self::VERSION, 'steps' => []];

    /** id => ['node', 'next', 'ancestors' => [[id, branchKey|null]], 'number', 'lane'] */
    protected array $index = [];

    protected array $errors = [];

    protected array $warnings = [];

    protected array $seenIds = [];

    protected int $counter = 0;

    /** kind => label, every kind the module has (the first is 'start'). */
    abstract public static function labels(): array;

    /** Kinds with paths. */
    abstract public static function branching(): array;

    /** Kinds nothing may follow (End, Go to). */
    public static function terminal(): array
    {
        return ['end', 'goto'];
    }

    /** Kinds where a run sits and waits (a Go to loop needs one). */
    abstract public static function waiting(): array;

    /** Does a run stop and wait at this step (so a loop through it is not endless)? */
    protected function waitsHere(array $node): bool
    {
        return in_array($node['kind'] ?? '', static::waiting(), true);
    }

    /** Only the settings a kind uses, with the right types and limits. */
    abstract protected function cleanData(string $kind, array $data): array;

    /** key => label of a branching kind's paths. */
    abstract public static function branchDefs(string $kind, array $data): array;

    /** The module's own checks of one step (call $this->error / $this->warn). */
    abstract protected function check(string $id, array $node, array $context): void;

    /** Checks of the whole flow after every step was looked at. */
    protected function checkFlow(array $context): void
    {
    }

    /** @param string|array|null $raw JSON text or an already-decoded array */
    public static function from($raw): static
    {
        $g = new static();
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

    /** The first step of a path; null when the path is empty (the run ends there). */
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

    /** The step right after Start (null when there is none). */
    public function firstAfterStart(): ?string
    {
        $start = $this->start();

        return $start ? $this->next($start['id']) : null;
    }

    /** id => node, in step-number order. */
    public function nodes(): array
    {
        return array_map(fn ($e) => $e['node'], $this->index);
    }

    /** [[stepId, branchKey|null], ...] from the Start down to just above this step. */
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

        return 'Step ' . $this->number($id) . ' · ' . (static::labels()[$node['kind']] ?? $node['kind']);
    }

    /** Kinds used anywhere in the flow. */
    public function kinds(): array
    {
        return array_values(array_unique(array_map(fn ($e) => $e['node']['kind'], $this->index)));
    }

    /** Is a step of one of these kinds above this one (optionally down a given path)? */
    public function hasAbove(string $id, array $kinds, ?string $branch = null): bool
    {
        foreach ($this->index[$id]['ancestors'] ?? [] as [$aid, $key]) {
            if (in_array($this->index[$aid]['node']['kind'] ?? '', $kinds, true) && ($branch === null || $key === $branch)) {
                return true;
            }
        }

        return false;
    }

    public function reachedByGoto(string $id): bool
    {
        foreach ($this->index as $e) {
            if ($e['node']['kind'] === 'goto' && ($e['node']['data']['target'] ?? '') === $id) {
                return true;
            }
        }

        return false;
    }

    // ==================== checking ====================

    public function validate(array $context = []): static
    {
        $this->errors = array_values(array_filter($this->errors, fn ($e) => ! empty($e['structural'])));
        $this->warnings = [];
        $steps = $this->graph['steps'];
        if ($steps === [] || $steps[0]['kind'] !== 'start') {
            $this->error(null, 'The flow must begin with a Start step.');
        }
        if (count($this->index) > static::MAX_STEPS) {
            $this->error(null, 'A flow can have at most ' . static::MAX_STEPS . ' steps.');
        }
        foreach ($this->index as $id => $entry) {
            $n = $entry['node'];
            if ($n['kind'] === 'start' && ($entry['lane'] !== 0 || $entry['number'] !== 1)) {
                $this->error($id, 'There can be only one Start, at the very top.');
            }
            if ($n['kind'] === 'goto') {
                $t = (string) ($n['data']['target'] ?? '');
                if ($t === '' || ! isset($this->index[$t])) {
                    $this->error($id, 'Pick the step to go to.');
                } elseif ($t === $id) {
                    $this->error($id, 'A step cannot go to itself.');
                } elseif (($this->index[$t]['node']['kind'] ?? '') === 'start') {
                    $this->error($id, 'Go to cannot jump back to Start.');
                } elseif ($this->loopWithoutWait($t, $id)) {
                    $this->error($id, 'This jump makes a loop with no waiting in it. Add a Wait step in the loop.');
                }
                continue;
            }
            $this->check($id, $n, $context);
        }
        $this->checkFlow($context);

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

    public static function duration(int $amount, string $unit): string
    {
        $unit = in_array($unit, self::UNITS, true) ? $unit : 'days';

        return $amount . ' ' . ($amount === 1 ? rtrim($unit, 's') : $unit);
    }

    public static function minutesOf(int $amount, string $unit): int
    {
        return $amount * match ($unit) {
            'minutes' => 1,
            'hours' => 60,
            default => 1440,
        };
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

    /** A jump back to one of its own ancestors with no waiting step on the way makes a loop. */
    protected function loopWithoutWait(string $target, string $gotoId): bool
    {
        $ids = array_column($this->index[$gotoId]['ancestors'] ?? [], 0);
        $pos = array_search($target, $ids, true);
        if ($pos === false) {
            return false;
        }
        foreach (array_slice($ids, $pos) as $on) {
            if (isset($this->index[$on]) && $this->waitsHere($this->index[$on]['node'])) {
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
            if ($i < $count - 1 && (in_array($node['kind'], static::branching(), true) || in_array($node['kind'], static::terminal(), true))) {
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
            if (! array_key_exists($kind, static::labels())) {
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
            $data = $kind === 'goto'
                ? ['target' => preg_match('/^[A-Za-z0-9_-]{1,40}$/', (string) ($step['data']['target'] ?? '')) ? (string) $step['data']['target'] : '']
                : $this->cleanData($kind, is_array($step['data'] ?? null) ? $step['data'] : []);
            $node = ['id' => $id, 'kind' => $kind, 'data' => $data];
            if (in_array($kind, static::branching(), true)) {
                $given = [];
                foreach ((array) ($step['branches'] ?? []) as $b) {
                    if (is_array($b) && isset($b['key'])) {
                        $given[(string) $b['key']] = $b;
                    }
                }
                $node['branches'] = [];
                foreach (static::branchDefs($kind, $data) as $key => $label) {
                    $node['branches'][] = ['key' => (string) $key, 'label' => $label, 'steps' => $this->cleanLane($given[$key]['steps'] ?? [], $depth + 1)];
                }
            }
            $clean[] = $node;
        }

        return $clean;
    }

    // ---- small helpers for cleanData ----

    protected static function str(array $data, string $key, int $max, string $default = ''): string
    {
        $v = $data[$key] ?? $default;

        return is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : $default;
    }

    protected static function num(array $data, string $key, int $min, int $max, int $default): int
    {
        $v = $data[$key] ?? $default;

        return is_numeric($v) ? max($min, min($max, (int) $v)) : $default;
    }

    protected static function flag(array $data, string $key, bool $default = false): bool
    {
        return array_key_exists($key, $data) ? (filter_var($data[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default) : $default;
    }

    protected static function oneOf(array $data, string $key, array $allowed, string $default): string
    {
        $v = (string) ($data[$key] ?? $default);

        return in_array($v, $allowed, true) ? $v : $default;
    }

    /** AI-decision choices: [{key, label, description}], keys unique, "other" kept for the catch-all. */
    protected static function choices(array $data, string $other = 'other', int $max = 10): array
    {
        $out = [];
        $keys = [];
        foreach ((array) ($data['branches'] ?? []) as $b) {
            if (! is_array($b)) {
                continue;
            }
            $key = strtolower((string) ($b['key'] ?? ''));
            if ($key === $other) {
                continue;
            }
            if (! preg_match('/^[a-z0-9_]{1,40}$/', $key) || isset($keys[$key])) {
                $key = 'b' . substr(bin2hex(random_bytes(3)), 0, 5);
            }
            $keys[$key] = true;
            $out[] = ['key' => $key, 'label' => mb_substr(trim((string) ($b['label'] ?? '')), 0, 60),
                'description' => mb_substr(trim((string) ($b['description'] ?? '')), 0, 300)];
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }
}
