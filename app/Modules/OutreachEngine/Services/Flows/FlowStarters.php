<?php

namespace App\Modules\OutreachEngine\Services\Flows;

/**
 * Ready-made flows the builder offers under "New flow", and a flow made from the saved
 * templates (Email 1 + follow-ups by waitDays, the old Email Flow sequence).
 *
 * Everything here is plain arrays (no database), so the data migrations that turned every
 * account's sequence into its "Email Flow" flow can use it too.
 */
class FlowStarters
{
    const COLD_AI = 'cold_ai';
    const FOLLOWUPS = 'followups';
    const SEQUENCE = 'sequence';
    const BLANK = 'blank';

    /** What the "New flow" window lists. */
    public static function list(): array
    {
        return [
            self::COLD_AI => [
                'name' => 'Cold email + AI replies',
                'icon' => 'bx bx-bot',
                'text' => 'Email 1 and two follow-ups. When they reply, the AI sorts the reply (interested, asks the price, not now, not interested, out of office) and writes an answer for you to approve.',
            ],
            self::FOLLOWUPS => [
                'name' => 'Follow-ups only',
                'icon' => 'bx bx-envelope',
                'text' => 'Email 1 and two follow-ups in the same thread. A reply stops the emails and hands them to you in the Inbox.',
            ],
            self::SEQUENCE => [
                'name' => 'From my templates',
                'icon' => 'bx bx-git-repo-forked',
                'text' => 'Your switched-on templates in their send order: the first is Email 1, each next one waits its days and goes only if they have not replied.',
            ],
            self::BLANK => [
                'name' => 'Blank',
                'icon' => 'bx bx-file-blank',
                'text' => 'Just the Start step. Add the rest yourself.',
            ],
        ];
    }

    const DEFAULT_ABOUT = '';

    /**
     * A starter's flow JSON.
     *
     * @param  array|null  $email1  ['templateId' => int] to use a saved Email 1 instead of the sample text
     */
    public static function graph(string $key, ?array $email1 = null): array
    {
        switch ($key) {
            case self::COLD_AI:
                return self::coldAi($email1);
            case self::FOLLOWUPS:
                return self::followUps($email1);
            default:
                return ['version' => 1, 'steps' => [self::start('s1')]];
        }
    }

    /**
     * The old sequence as a flow: Email 1, then for each follow-up "Wait for a reply" (its
     * waitDays) with "Replied" handing them over to the Inbox and "No
     * reply" sending the next one. After the last email it waits $noReplyAfterDays.
     *
     * @param  array<int, array{id: int, name: string, waitDays: int}>  $templates  enabled, in send order
     * @param  array  $start  Start step settings to change (newLeads, onlyVerified, ...)
     */
    public static function fromSequence(array $templates, int $noReplyAfterDays = 14, array $start = []): array
    {
        $templates = array_values($templates);

        if (empty($templates)) {
            return self::graph(self::BLANK);
        }

        $n = 1;
        $id = function () use (&$n) {
            return 'q' . ($n++);
        };

        // Built from the end backwards: each email's "No reply" lane holds the rest.
        $tail = [
            self::waitReply($id(), max(1, $noReplyAfterDays), false,
                [self::handoff($id(), ['note' => 'They replied'])],
                [self::end($id(), 'No reply')]
            ),
        ];

        for ($i = count($templates) - 1; $i >= 0; $i--) {
            $send = self::send($id(), [
                'mode' => 'template',
                'templateId' => (int) $templates[$i]['id'],
                'thread' => 'reply',
            ]);

            $lane = array_merge([$send], $tail);

            if ($i === 0) {
                $tail = $lane;
                break;
            }

            $tail = [
                self::waitReply($id(), max(1, (int) $templates[$i]['waitDays']), false,
                    [self::handoff($id(), ['note' => 'They replied'])],
                    $lane
                ),
            ];
        }

        return ['version' => 1, 'steps' => array_merge([self::start('q0', $start)], $tail)];
    }

    // ==================== THE STARTERS ====================

    protected static function coldAi(?array $email1): array
    {
        $decision = self::decision('s4',
            'Read their reply and pick the choice that fits best. If they ask a question and also show interest, pick "Interested". If it is an automatic message (away, on leave), pick "Out of office".',
            [
                ['key' => 'interested', 'label' => 'Interested', 'description' => 'They want to know more, ask for the example, a call or a meeting, or say yes.'],
                ['key' => 'price', 'label' => 'Asks the price', 'description' => 'They ask how much it costs, about packages, or how to pay.'],
                ['key' => 'later', 'label' => 'Not now', 'description' => 'They are busy, it is not the right time, or maybe later.'],
                ['key' => 'no', 'label' => 'Not interested', 'description' => 'They say no, not interested, or they already have someone.'],
                ['key' => 'away', 'label' => 'Out of office', 'description' => 'An automatic reply: away, on leave, out of the office.'],
                ['key' => 'stop', 'label' => 'Wants no more emails', 'description' => 'They ask to stop, to unsubscribe, or to be removed from the list.'],
            ],
            [
                'interested' => [
                    self::mark('s5', ['notify' => true, 'message' => 'Interested! Check the AI reply waiting for your OK.', 'interest' => 'interested', 'stage' => 'Interested']),
                    self::aiReply('s6', 'Thank them warmly. Answer what they asked in 2 to 4 short sentences. Offer a short call this week and ask which day and time works for them.', 'approve'),
                    self::waitReply('s7', 4, true,
                        [self::goto('s8', 's4')],
                        [
                            self::send('s9', ['body' => "Hi {business_name} team,\n\nJust making sure you saw my last message. Happy to set up a short call whenever it suits you.\n\nThanks,\n{sender_name}"]),
                            self::end('s10', 'Interested, then quiet'),
                        ]
                    ),
                ],
                'price' => [
                    self::aiReply('s11', 'Answer their question about the price using only the facts in "About your offer". If the price for what they need is not there, say it depends on what they need and offer a short call to give an exact quote. Keep it short.', 'approve'),
                    self::waitReply('s12', 4, true,
                        [self::goto('s13', 's4')],
                        [self::end('s14', 'Asked the price, then quiet')]
                    ),
                ],
                'later' => [
                    self::mark('s15', ['notify' => false, 'stage' => 'Later']),
                    self::aiReply('s16', 'Thank them and say no problem. Say you will check back in about a month. One or two sentences only.', 'auto', 20, 90),
                    self::wait('s17', 30, 'days', true, true),
                    self::send('s18', ['body' => "Hi {business_name} team,\n\nChecking back as promised. Is now a better time to look at this?\n\nThanks,\n{sender_name}"]),
                    self::waitReply('s19', 5, true,
                        [self::goto('s20', 's4')],
                        [self::end('s21', 'Not now, then quiet')]
                    ),
                ],
                'no' => [
                    self::mark('s22', ['notify' => false, 'interest' => 'not_interested', 'stage' => 'Not interested']),
                    self::end('s23', 'Not interested'),
                ],
                'away' => [
                    self::wait('s24', 5, 'days', true, true),
                    self::send('s25', ['body' => "Hi {business_name} team,\n\nI sent you a note while you were away. Would it be okay if I sent you a short example?\n\nThanks,\n{sender_name}"]),
                    self::waitReply('s26', 5, true,
                        [self::goto('s27', 's4')],
                        [self::end('s28', 'Away, then quiet')]
                    ),
                ],
                'stop' => [
                    self::end('s29', 'Asked to stop'),
                ],
                FlowGraph::OTHER_BRANCH => [
                    self::handoff('s30', ['note' => 'A reply the AI could not sort']),
                ],
            ]
        );

        return ['version' => 1, 'steps' => [
            self::start('s1'),
            self::email1('s2', $email1),
            self::waitReply('s3', 3, true,
                [$decision],
                [
                    self::send('s32', ['body' => "Hi {business_name} team,\n\nJust following up on my note below. Would a short example be helpful?\n\nThanks,\n{sender_name}"]),
                    self::waitReply('s33', 4, true,
                        [self::goto('s34', 's4')],
                        [
                            self::send('s35', ['body' => "Hi {business_name} team,\n\nLast note from me. If now is not a good time, no worries at all. If you would like the example later, just reply to this email.\n\nThanks,\n{sender_name}"]),
                            self::waitReply('s36', 7, true,
                                [self::goto('s37', 's4')],
                                [self::end('s38', 'No reply')]
                            ),
                        ]
                    ),
                ]
            ),
        ]];
    }

    protected static function followUps(?array $email1): array
    {
        $replied = function (string $id) {
            return [self::handoff($id, ['note' => 'They replied'])];
        };

        return ['version' => 1, 'steps' => [
            self::start('f1'),
            self::email1('f2', $email1),
            self::waitReply('f3', 3, true,
                $replied('f4'),
                [
                    self::send('f6', ['body' => "Hi {business_name} team,\n\nJust following up on my note below. Would it be helpful if I sent a short example?\n\nThanks,\n{sender_name}"]),
                    self::waitReply('f7', 4, true,
                        $replied('f8'),
                        [
                            self::send('f10', ['body' => "Hi {business_name} team,\n\nLast note from me. If now is not a good time, no worries. Just reply whenever it suits you.\n\nThanks,\n{sender_name}"]),
                            self::waitReply('f11', 7, true,
                                $replied('f12'),
                                [self::end('f14', 'No reply')]
                            ),
                        ]
                    ),
                ]
            ),
        ]];
    }

    // ==================== STEP MAKERS ====================

    protected static function email1(string $id, ?array $email1): array
    {
        if (!empty($email1['templateId'])) {
            return self::send($id, ['mode' => 'template', 'templateId' => (int) $email1['templateId'], 'thread' => 'new']);
        }

        return self::send($id, [
            'thread' => 'new',
            'subject' => 'Quick question about {business_name}',
            'body' => "Hi {business_name} team,\n\nI found {business_name} on Google Maps while looking at {category} places in {city}.\n\nI help local businesses get more customers from Google and Facebook with a simple website and online booking. I have a few ideas for {business_name}. Would it be okay if I sent you a short example?\n\nThanks,\n{sender_name}",
        ]);
    }

    public static function start(string $id, array $over = []): array
    {
        return ['id' => $id, 'kind' => 'start', 'data' => array_merge(
            ['newLeads' => true, 'onlyVerified' => true, 'categories' => [], 'batchIds' => [], 'perDay' => 0],
            $over
        )];
    }

    public static function send(string $id, array $data): array
    {
        return ['id' => $id, 'kind' => 'send', 'data' => array_merge([
            'mode' => 'write',
            'templateId' => null,
            'subject' => '',
            'body' => '',
            'instruction' => '',
            'thread' => 'reply',
            'approval' => 'auto',
        ], $data)];
    }

    public static function wait(string $id, int $amount, string $unit = 'days', bool $weekdaysOnly = false, bool $sendingHours = false): array
    {
        return ['id' => $id, 'kind' => 'wait', 'data' => compact('amount', 'unit', 'weekdaysOnly', 'sendingHours')];
    }

    public static function waitReply(string $id, int $days, bool $weekdaysOnly, array $replied, array $noReply): array
    {
        return [
            'id' => $id,
            'kind' => 'wait_reply',
            'data' => ['amount' => $days, 'unit' => 'days', 'weekdaysOnly' => $weekdaysOnly],
            'branches' => [
                ['key' => 'replied', 'label' => 'Replied', 'steps' => $replied],
                ['key' => 'no_reply', 'label' => 'No reply after ' . FlowGraph::durationText($days, 'days'), 'steps' => $noReply],
            ],
        ];
    }

    public static function decision(string $id, string $instruction, array $choices, array $lanes): array
    {
        $branches = [];
        foreach ($choices as $choice) {
            $branches[] = ['key' => $choice['key'], 'label' => $choice['label'], 'steps' => $lanes[$choice['key']] ?? []];
        }
        $branches[] = ['key' => FlowGraph::OTHER_BRANCH, 'label' => FlowGraph::OTHER_LABEL, 'steps' => $lanes[FlowGraph::OTHER_BRANCH] ?? []];

        return [
            'id' => $id,
            'kind' => 'decision',
            'data' => ['instruction' => $instruction, 'branches' => $choices],
            'branches' => $branches,
        ];
    }

    public static function aiReply(string $id, string $instruction, string $approval = 'approve', int $delayMin = 10, int $delayMax = 40): array
    {
        return ['id' => $id, 'kind' => 'ai_reply', 'data' => [
            'instruction' => $instruction,
            'facts' => '',
            'approval' => $approval,
            'delayMin' => $delayMin,
            'delayMax' => $delayMax,
        ]];
    }

    public static function mark(string $id, array $data): array
    {
        return ['id' => $id, 'kind' => 'mark', 'data' => array_merge([
            'notify' => false,
            'message' => '',
            'emailMe' => false,
            'interest' => '',
            'stage' => '',
        ], $data)];
    }

    /** "Hand over to me": the flow stops and the conversation opens in the Inbox (2026-12-16). */
    public static function handoff(string $id, array $data = []): array
    {
        return ['id' => $id, 'kind' => 'handoff', 'data' => array_merge([
            'note' => '',
            'notify' => true,
            'emailMe' => false,
            'interest' => '',
        ], $data)];
    }

    public static function end(string $id, string $outcome = ''): array
    {
        return ['id' => $id, 'kind' => 'end', 'data' => ['outcome' => $outcome]];
    }

    public static function goto(string $id, string $target): array
    {
        return ['id' => $id, 'kind' => 'goto', 'data' => ['target' => $target]];
    }
}
