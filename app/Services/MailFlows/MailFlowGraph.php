<?php

namespace App\Services\MailFlows;

use App\Support\Flows\FlowTree;

/**
 * An email flow's steps (the shared builder's JSON, App\Support\Flows\FlowTree):
 *
 *   start  who goes in: the trigger (an inquiry, a sign-up, a player who stopped playing,
 *          a newsletter group, ...) and its settings
 *   email  an email, written here or by the AI for each person
 *   wait   wait a while
 *   check  "Did ... happen?" (opened, clicked, played again, has a business live, ...), at once
 *          or waiting up to a time for it: paths Yes / No
 *   mark   put a label on the person (shown in People)
 *   end, goto
 */
class MailFlowGraph extends FlowTree
{
    public static function labels(): array
    {
        return [
            'start' => 'Start',
            'email' => 'Send an email',
            'wait' => 'Wait',
            'check' => 'Check',
            'mark' => 'Label them',
            'end' => 'End',
            'goto' => 'Go to step',
        ];
    }

    public static function branching(): array
    {
        return ['check'];
    }

    public static function waiting(): array
    {
        return ['wait', 'check'];
    }

    /** A Wait waits; a Check only when it waits for its answer (an email goes at once). */
    protected function waitsHere(array $node): bool
    {
        return $node['kind'] === 'wait' || ($node['kind'] === 'check' && (int) ($node['data']['within'] ?? 0) > 0);
    }

    public static function branchDefs(string $kind, array $d): array
    {
        if ($kind !== 'check') {
            return [];
        }
        $within = (int) ($d['within'] ?? 0);

        return ['yes' => 'Yes', 'no' => $within > 0 ? 'No, after ' . self::duration($within, (string) ($d['unit'] ?? 'days')) : 'No'];
    }

    protected function cleanData(string $kind, array $data): array
    {
        $unit = self::oneOf($data, 'unit', self::UNITS, 'days');
        $maxFor = fn (string $u) => $u === 'minutes' ? 525600 : ($u === 'hours' ? 8760 : 365);

        switch ($kind) {
            case 'start':
                return [
                    'trigger' => self::str($data, 'trigger', 40),
                    // inactive: days without playing; newsletter: the group's "last N days"
                    'days' => self::num($data, 'days', 1, 365, 14),
                    'minGames' => self::num($data, 'minGames', 0, 100000, 1),
                    'segment' => self::str($data, 'segment', 40),
                    // newsletter: people who join the group later also go in
                    'ongoing' => self::flag($data, 'ongoing'),
                    // event triggers and new players: people from the last N days go in when it is switched on (0 = only new ones)
                    'backfillDays' => self::num($data, 'backfillDays', 0, 365, 0),
                    'perDay' => self::num($data, 'perDay', 1, 5000, 200),
                    // Sales & Orders: an unpaid checkout goes in this many hours after it started
                    'hours' => self::num($data, 'hours', 1, 720, 2),
                    // Sales & Orders: only sales of this kind of item ('' = every item)
                    'itemType' => self::str($data, 'itemType', 30),
                    // Sales & Orders, unpaid checkouts: also the ones the buyer cancelled
                    'alsoCancelled' => self::flag($data, 'alsoCancelled'),
                    // Sales & Orders, unpaid checkouts: the reminders go on after they pay (off: they stop)
                    'keepGoingWhenPaid' => self::flag($data, 'keepGoingWhenPaid'),
                    // CRM: the tag of "Someone gets a tag" and of a newsletter to everyone with a tag
                    'tagId' => self::num($data, 'tagId', 0, PHP_INT_MAX, 0),
                    // CRM, new contacts: only those from Lead Finder / added by hand / a CSV ('' = any)
                    'source' => self::str($data, 'source', 20),
                ];
            case 'email':
                return [
                    'mode' => self::oneOf($data, 'mode', ['write', 'ai'], 'write'),
                    'subject' => self::str($data, 'subject', 250),
                    'body' => self::str($data, 'body', 20000),
                    'instruction' => self::str($data, 'instruction', 4000),
                    'button' => self::str($data, 'button', 60),
                    'buttonUrl' => self::str($data, 'buttonUrl', 1000),
                    // confirmations go at any hour; the rest only inside the sending hours (Settings)
                    'anyHour' => self::flag($data, 'anyHour'),
                ];
            case 'wait':
                return ['amount' => min(self::num($data, 'amount', 1, 525600, 1), $maxFor($unit)), 'unit' => $unit];
            case 'check':
                return ['condition' => self::str($data, 'condition', 40), 'within' => min(self::num($data, 'within', 0, 525600, 0), $maxFor($unit)), 'unit' => $unit];
            case 'mark':
                return ['label' => self::str($data, 'label', 60)];
            case 'end':
                return ['outcome' => self::str($data, 'outcome', 120)];
        }

        return [];
    }

    protected function check(string $id, array $node, array $context): void
    {
        $d = (array) $node['data'];
        $audience = (string) ($context['audience'] ?? 'touristguide');
        $a = MailFlows::audience($audience);
        switch ($node['kind']) {
            case 'start':
                if (! isset($a['triggers'][$d['trigger']])) {
                    $this->error($id, 'Pick who goes in (the trigger).');
                } elseif ($d['trigger'] === 'newsletter' && ! isset($a['segments'][$d['segment']])) {
                    $this->error($id, 'Pick the group the newsletter goes to.');
                } elseif (! empty($a['crm']) && ($d['trigger'] === 'tagged' || ($d['trigger'] === 'newsletter' && $d['segment'] === 'tag')) && (int) $d['tagId'] <= 0) {
                    $this->error($id, 'Pick the tag.');
                } elseif (! empty($a['sales']) && $d['itemType'] !== '' && ! isset($a['itemTypes'][$d['itemType']])) {
                    $this->warn($id, 'No sale of ' . $a['name'] . ' is of the kind picked in "Only for" yet, so nobody goes in until there is one.');
                }
                break;
            case 'email':
                if ($d['mode'] === 'write') {
                    if (trim($d['subject']) === '') {
                        $this->error($id, 'Write the subject.');
                    }
                    if (trim($d['body']) === '') {
                        $this->error($id, 'Write the email.');
                    }
                } elseif (trim($d['instruction']) === '') {
                    $this->error($id, 'Tell the AI what the email is about.');
                }
                if (($d['button'] === '') !== ($d['buttonUrl'] === '')) {
                    $this->warn($id, 'A button needs both its words and its link: it is left out until both are set.');
                } elseif ($d['buttonUrl'] !== '' && ! preg_match('#^(https?://|\{[a-z_]+[|}])#i', $d['buttonUrl'])) {
                    $this->error($id, 'The button link must start with https:// (or be a link word like {signup_link}).');
                }
                break;
            case 'check':
                if (! isset($a['conditions'][$d['condition']])) {
                    $this->error($id, 'Pick what to check.');
                } elseif (in_array($d['condition'], ['opened', 'clicked'], true) && ! $this->hasAbove($id, ['email']) && ! $this->reachedByGoto($id)) {
                    $this->warn($id, 'No email goes out above this step, so there is nothing to open or click yet.');
                }
                break;
            case 'wait':
                if ((int) $d['amount'] < 1) {
                    $this->error($id, 'Set how long to wait.');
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
        $emails = 0;
        foreach ($this->index as $e) {
            if ($e['node']['kind'] === 'email') {
                $emails++;
            }
        }
        if ($emails === 0 && $this->graph['steps'] !== []) {
            $this->error(null, 'Add at least one "Send an email" step.');
        }
    }

    /** The trigger in the Start step. */
    public function trigger(): string
    {
        return (string) ($this->start()['data']['trigger'] ?? '');
    }

    public function usesAi(): bool
    {
        foreach ($this->index as $e) {
            if ($e['node']['kind'] === 'email' && ($e['node']['data']['mode'] ?? '') === 'ai') {
                return true;
            }
        }

        return false;
    }
}
