<?php

namespace App\Services\FbMarketplace;

use App\Support\Flows\FlowTree;

/**
 * A Marketplace reply flow's steps (the shared builder's JSON, App\Support\Flows\FlowTree):
 *
 *   start       which chats it answers: about any listing, or only some
 *   reply       the AI answers the buyer's newest messages (from the listing, the seller's notes
 *               and what it is told); on its own, or for the admin to approve first
 *   send        a message the admin wrote ({buyer_first_name}, {title}, {price}, ...)
 *   decide      the AI reads the chat and picks a path (Interested, Haggling, ...; "Anything else")
 *   wait_reply  wait up to a time for the buyer to answer: Replied / No reply
 *   wait        wait a while
 *   mark        put a label on the chat (Inbox)
 *   handoff     give the chat to the admin (Inbox > Needs you) and stop
 *   end, goto
 */
class FbmGraph extends FlowTree
{
    public const MAX_MESSAGE = 1000;

    public static function labels(): array
    {
        return [
            'start' => 'Start',
            'reply' => 'AI reply',
            'send' => 'Send a message',
            'decide' => 'AI decision',
            'wait_reply' => 'Wait for a reply',
            'wait' => 'Wait',
            'mark' => 'Label the chat',
            'handoff' => 'Hand over to me',
            'end' => 'End',
            'goto' => 'Go to step',
        ];
    }

    public static function branching(): array
    {
        return ['decide', 'wait_reply'];
    }

    public static function terminal(): array
    {
        return ['end', 'goto', 'handoff'];
    }

    public static function waiting(): array
    {
        return ['wait', 'wait_reply'];
    }

    /** Steps that send the buyer something. */
    public static function sending(): array
    {
        return ['reply', 'send'];
    }

    public static function branchDefs(string $kind, array $d): array
    {
        if ($kind === 'wait_reply') {
            return ['replied' => 'Replied', 'no_reply' => 'No reply after ' . self::duration((int) ($d['amount'] ?? 1), (string) ($d['unit'] ?? 'hours'))];
        }
        if ($kind === 'decide') {
            $out = [];
            foreach ((array) ($d['branches'] ?? []) as $b) {
                $out[$b['key']] = $b['label'] !== '' ? $b['label'] : 'Choice';
            }
            $out['other'] = 'Anything else';

            return $out;
        }

        return [];
    }

    protected function cleanData(string $kind, array $data): array
    {
        $unit = self::oneOf($data, 'unit', self::UNITS, 'hours');
        $maxFor = fn (string $u) => $u === 'minutes' ? 525600 : ($u === 'hours' ? 8760 : 365);

        switch ($kind) {
            case 'start':
                $ids = [];
                foreach ((array) ($data['listingIds'] ?? []) as $v) {
                    if (is_numeric($v) && (int) $v > 0) {
                        $ids[] = (int) $v;
                    }
                }

                return [
                    'scope' => self::oneOf($data, 'scope', ['all', 'listings'], 'all'),
                    'listingIds' => array_values(array_unique(array_slice($ids, 0, 200))),
                    // chats about things that are not our listings (the buyer side, or no listing found)
                    'others' => self::flag($data, 'others', true),
                ];
            case 'reply':
                return [
                    'instruction' => self::str($data, 'instruction', 2000),
                    'approval' => self::oneOf($data, 'approval', ['auto', 'approve'], 'auto'),
                    // when the AI cannot answer from what it knows: hand the chat over instead of guessing
                    'handoffUnsure' => self::flag($data, 'handoffUnsure', true),
                ];
            case 'send':
                return ['text' => self::str($data, 'text', self::MAX_MESSAGE)];
            case 'decide':
                return ['instruction' => self::str($data, 'instruction', 1500), 'branches' => self::choices($data)];
            case 'wait_reply':
                return ['amount' => self::num($data, 'amount', 1, $maxFor($unit), 2), 'unit' => $unit];
            case 'wait':
                return ['amount' => self::num($data, 'amount', 1, $maxFor($unit), 1), 'unit' => $unit];
            case 'mark':
                return ['label' => self::str($data, 'label', 60)];
            case 'handoff':
                return ['reason' => self::str($data, 'reason', 200)];
            case 'end':
                return ['outcome' => self::str($data, 'outcome', 120)];
        }

        return [];
    }

    protected function check(string $id, array $node, array $context): void
    {
        $d = (array) $node['data'];
        switch ($node['kind']) {
            case 'start':
                if ($d['scope'] === 'listings' && $d['listingIds'] === []) {
                    $this->error($id, 'Pick the listings this flow answers, or let it answer every listing.');
                }
                break;
            case 'reply':
                if (trim($d['instruction']) === '') {
                    $this->error($id, 'Tell the AI how to answer.');
                }
                break;
            case 'send':
                if (trim($d['text']) === '') {
                    $this->error($id, 'Write the message.');
                }
                break;
            case 'decide':
                if ($d['branches'] === []) {
                    $this->error($id, 'Add at least one choice for the AI.');
                }
                foreach ($d['branches'] as $b) {
                    if ($b['label'] === '') {
                        $this->error($id, 'Every choice needs a name.');
                        break;
                    }
                }
                break;
            case 'mark':
                if ($d['label'] === '') {
                    $this->error($id, 'Type the label.');
                }
                break;
        }
    }

    protected function checkFlow(array $context): void
    {
        foreach ($this->index as $e) {
            if (in_array($e['node']['kind'], ['reply', 'send', 'handoff'], true)) {
                return;
            }
        }
        if ($this->graph['steps'] !== []) {
            $this->error(null, 'Add a step that answers the buyer (AI reply or Send a message), or hands the chat to you.');
        }
    }

    public function usesAi(): bool
    {
        foreach ($this->index as $e) {
            if (in_array($e['node']['kind'], ['reply', 'decide'], true)) {
                return true;
            }
        }

        return false;
    }

    /** Does the flow's Start step take a chat about this listing (null: a chat with no listing of ours)? */
    public function takes(?int $listingId): bool
    {
        $d = (array) ($this->start()['data'] ?? []);
        if (! $listingId) {
            return ! empty($d['others']);
        }

        return ($d['scope'] ?? 'all') === 'all' || in_array($listingId, (array) ($d['listingIds'] ?? []), true);
    }
}
