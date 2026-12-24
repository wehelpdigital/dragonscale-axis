<?php

namespace App\Services\FbMarketplace;

use App\Support\Flows\FlowTree;

/**
 * A Marketplace reply flow's steps (the shared builder's JSON, App\Support\Flows\FlowTree):
 *
 *   start       a buyer writes about the flow's listing (2026-12-24: a flow is one listing's own, fbm_flows.listingId)
 *   reply       the AI answers the buyer's newest messages (from the listing, the seller's notes
 *               and what it is told); on its own, or for the admin to approve first; (2026-12-24) with photos:
 *               the listing's and the step's own (images) when the buyer asks for pictures (photos on)
 *   send        a message the admin wrote ({buyer_first_name}, {title}, {price}, ...); (2026-12-24) with photos: the listing's
 *               it ticks (listingPhotos, by place) and photos added to the step (images), or photos only
 *   decide      the AI reads the chat and picks a path (Interested, Haggling, ...; "Anything else")
 *   wait_reply  wait up to a time for the buyer to answer: Replied / No reply
 *   wait        wait a while
 *   mark        put a label on the chat (Inbox)
 *   check       (2026-12-24) "If ...": the listing's inventory (none left, N or fewer left, at least N left), sold,
 *               its stock counted: Yes / No
 *   inbox       (2026-12-24) "Show in my inbox": a chat whose listing keeps its chats out of the Inbox while its
 *               flow works them (inboxAfterFlow) shows there from now on; the flow goes on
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
            'check' => 'If...',
            'inbox' => 'Show in my inbox',
            'handoff' => 'Hand over to me',
            'end' => 'End',
            'goto' => 'Go to step',
        ];
    }

    public static function branching(): array
    {
        return ['decide', 'wait_reply', 'check'];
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

    /** "If ..." conditions: key => [the step's title, whether it takes a number]. */
    public const CONDITIONS = [
        'none_left' => ['None are left (sold out)', false],
        'left_atmost' => ['%d or fewer are left', true],
        'left_atleast' => ['At least %d are left', true],
        'sold' => ['The listing is sold', false],
        'counted' => ['Its stock is counted', false],
    ];

    public static function conditionText(array $d): string
    {
        $c = self::CONDITIONS[$d['cond'] ?? ''] ?? self::CONDITIONS['none_left'];

        return $c[1] ? sprintf($c[0], (int) ($d['n'] ?? 1)) : $c[0];
    }

    public static function branchDefs(string $kind, array $d): array
    {
        if ($kind === 'check') {
            return ['yes' => 'Yes', 'no' => 'No'];
        }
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
                // (2026-12-24) the flow's listing is the flow's own (fbm_flows.listingId): nothing to pick here
                return [];
            case 'check':
                return ['cond' => self::oneOf($data, 'cond', array_keys(self::CONDITIONS), 'none_left'), 'n' => self::num($data, 'n', 0, 100000, 1)];
            case 'inbox':
                return ['note' => self::str($data, 'note', 200)];
            case 'reply':
                return [
                    'instruction' => self::str($data, 'instruction', 2000),
                    'approval' => self::oneOf($data, 'approval', ['auto', 'approve'], 'auto'),
                    // when the AI cannot answer from what it knows: hand the chat over instead of guessing
                    'handoffUnsure' => self::flag($data, 'handoffUnsure', true),
                    // (2026-12-24) when the buyer asks for pictures: the listing's photos and the step's own go with the reply
                    'photos' => self::flag($data, 'photos', false),
                    'images' => self::images($data),
                ];
            case 'send':
                // (2026-12-24) with photos: the listing's it ticks (by place) and photos added to the step
                return ['text' => self::str($data, 'text', self::MAX_MESSAGE), 'listingPhotos' => self::places($data), 'images' => self::images($data)];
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

    /** (2026-12-24) The listing's photos a step ticks: their places (0 is the first), each once, at most MAX_REPLY_PHOTOS. */
    protected static function places(array $data): array
    {
        $out = [];
        foreach (array_slice((array) ($data['listingPhotos'] ?? []), 0, 50) as $i) {
            if (is_numeric($i) && (int) $i >= 0 && (int) $i < 50 && ! in_array((int) $i, $out, true)) {
                $out[] = (int) $i;
            }
        }
        sort($out);

        return array_slice($out, 0, FbMarketplace::MAX_REPLY_PHOTOS);
    }

    /** (2026-12-24) Photos added to a step (stored by the flow page's upload): only paths DS AXIS keeps such photos at. */
    protected static function images(array $data): array
    {
        $out = [];
        foreach ((array) ($data['images'] ?? []) as $p) {
            if (! is_array($p) || ! FbMarketplace::isPhotoPath((string) ($p['path'] ?? ''))) {
                continue;
            }
            $mime = in_array((string) ($p['mime'] ?? ''), ['image/jpeg', 'image/png', 'image/webp'], true) ? (string) $p['mime'] : 'image/jpeg';
            $out[] = ['path' => (string) $p['path'], 'mime' => $mime, 'name' => mb_substr(trim((string) ($p['name'] ?? '')) ?: 'photo.jpg', 0, 120),
                'sizeBytes' => max(0, min(20971520, (int) ($p['sizeBytes'] ?? 0)))];
            if (count($out) >= FbMarketplace::MAX_REPLY_PHOTOS) {
                break;
            }
        }

        return $out;
    }

    protected function check(string $id, array $node, array $context): void
    {
        $d = (array) $node['data'];
        switch ($node['kind']) {
            case 'reply':
                if (trim($d['instruction']) === '') {
                    $this->error($id, 'Tell the AI how to answer.');
                }
                break;
            case 'send':
                if (trim($d['text']) === '' && ($d['listingPhotos'] ?? []) === [] && ($d['images'] ?? []) === []) {
                    $this->error($id, 'Write the message or add photos.');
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
            if (in_array($e['node']['kind'], ['reply', 'send', 'handoff', 'inbox'], true)) {
                return;
            }
        }
        if ($this->graph['steps'] !== []) {
            $this->error(null, 'Add a step that answers the buyer (AI reply or Send a message), shows the chat in your inbox, or hands it to you.');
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

    /** Does the flow have a "Show in my inbox" or "Hand over to me" step (Listings > "In my Inbox only when the flow shows them")? */
    public function shows(): bool
    {
        foreach ($this->index as $e) {
            if (in_array($e['node']['kind'], ['inbox', 'handoff'], true)) {
                return true;
            }
        }

        return false;
    }
}
