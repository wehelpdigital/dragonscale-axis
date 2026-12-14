<?php

namespace App\Services\Linkedin\Flows;

/**
 * Ready-made LinkedIn flows to start from (LinkedIn > Flows > New flow). Each is a normal
 * flow afterwards: every step can be changed. Their AI instructions are written the way the
 * admin talks to people (plain, friendly, never salesy); the AI writes in the admin's own
 * voice (LinkedIn > Settings > AI: "how I write").
 */
final class LinkedinFlowStarters
{
    public const BLANK = 'blank';

    /** The comment flow (what LinkedIn > Engage was): one per admin, see LinkedinPostsFlow. */
    public const COMMENTS = 'comments';

    public static function list(): array
    {
        return [
            'search' => [
                'name' => 'Find people with a LinkedIn search',
                'about' => 'What a campaign did: finds people with a LinkedIn people search, sends each a connect request (no note, a saved note or a personal AI note), a welcome message once they accept, and one follow-up if they do not reply. Stops when they reply.',
                'icon' => 'bx-search-alt',
            ],
            self::COMMENTS => [
                'name' => LinkedinPostsFlow::NAME,
                'about' => 'What Engage did: looks at the recent posts of your people (a search flow\'s people, your connections, your home feed) and the AI comments on 8-10 a day at random times, then answers replies to your comments. You have one of these.',
                'icon' => 'bx-message-square-dots',
            ],
            'warmup' => [
                'name' => 'Warm up, then connect',
                'about' => 'Views their profile, follows them and likes a recent post over a few days, then sends a connect request (no note). When they accept: a short AI message, and you hear when they reply.',
                'icon' => 'bx-sun',
            ],
            'conversation' => [
                'name' => 'Connect + AI conversation',
                'about' => 'Connect request; when they accept, a friendly AI first message. Their reply is read by the AI, which picks a path (interested, a question, not now) and writes the answer for your OK. One gentle nudge if they go quiet.',
                'icon' => 'bx-conversation',
            ],
            'commenters' => [
                'name' => 'Commenters on my posts',
                'about' => 'People who comment on your posts: an AI reply to their comment, then a thank-you message if you are connected, or a connect request with a short AI note if not.',
                'icon' => 'bx-comment-dots',
            ],
            self::BLANK => [
                'name' => 'Blank flow',
                'about' => 'Only the Start step: add your own steps.',
                'icon' => 'bx-file-blank',
            ],
        ];
    }

    /** The flow JSON of a starter. */
    public static function graph(string $key): array
    {
        $start = fn (array $d) => ['id' => 's1', 'kind' => 'start', 'data' => $d];
        // People from a LinkedIn search (typed in the Start step before the flow can be switched on).
        $campaignStart = ['search' => true, 'searchMode' => 'builder', 'searchKeywords' => '', 'searchTitle' => '', 'searchNetwork' => ['S', 'O'], 'maxProspects' => 500,
            'campaigns' => false, 'contacts' => false, 'commenters' => false, 'perDay' => 10];
        $friendly = 'Write like me: plain, friendly and short, like a message to a real person. Never salesy, no pitch, no links.';

        switch ($key) {
            case 'search':
                $end = fn (string $id, string $outcome) => ['id' => $id, 'kind' => 'end', 'data' => ['outcome' => $outcome]];

                return ['version' => 1, 'steps' => [
                    $start($campaignStart),
                    ['id' => 'c1', 'kind' => 'connect', 'data' => ['note' => 'none', 'withoutNote' => 'send']],
                    ['id' => 'a1', 'kind' => 'wait_accept', 'data' => ['days' => 21, 'withdraw' => false], 'branches' => [
                        ['key' => 'accepted', 'steps' => [
                            ['id' => 'm1', 'kind' => 'message', 'data' => ['mode' => 'welcome', 'approval' => 'approve', 'delayHours' => 4]],
                            ['id' => 'r1', 'kind' => 'wait_reply', 'data' => ['amount' => 5, 'unit' => 'days'], 'branches' => [
                                ['key' => 'replied', 'steps' => [$end('e1', 'Replied')]],
                                ['key' => 'no_reply', 'steps' => [
                                    ['id' => 'm2', 'kind' => 'message', 'data' => ['mode' => 'ai', 'approval' => 'approve', 'onlyAfterSent' => true,
                                        'instruction' => 'A short, friendly follow-up to my first message: one or two sentences, no pressure, nothing salesy. ' . $friendly]],
                                    ['id' => 'r2', 'kind' => 'wait_reply', 'data' => ['amount' => 30, 'unit' => 'days'], 'branches' => [
                                        ['key' => 'replied', 'steps' => [$end('e2', 'Replied')]],
                                        ['key' => 'no_reply', 'steps' => [$end('e3', 'No reply')]],
                                    ]],
                                ]],
                            ]],
                        ]],
                        ['key' => 'not_accepted', 'steps' => [$end('e4', 'Did not accept')]],
                    ]],
                ]];
            case 'warmup':
                return ['version' => 1, 'steps' => [
                    $start($campaignStart),
                    ['id' => 'w1', 'kind' => 'view_profile', 'data' => []],
                    ['id' => 'w2', 'kind' => 'wait', 'data' => ['min' => 1, 'max' => 2, 'unit' => 'days', 'weekdaysOnly' => true, 'activeHours' => true]],
                    ['id' => 'w3', 'kind' => 'follow', 'data' => []],
                    ['id' => 'w4', 'kind' => 'like_post', 'data' => ['lookbackDays' => 21, 'waitDays' => 0]],
                    ['id' => 'w5', 'kind' => 'wait', 'data' => ['min' => 1, 'max' => 3, 'unit' => 'days', 'weekdaysOnly' => true, 'activeHours' => true]],
                    ['id' => 'w6', 'kind' => 'connect', 'data' => ['note' => 'none']],
                    ['id' => 'w7', 'kind' => 'wait_accept', 'data' => ['days' => 14, 'withdraw' => true], 'branches' => [
                        ['key' => 'accepted', 'steps' => [
                            ['id' => 'w8', 'kind' => 'wait', 'data' => ['min' => 2, 'max' => 6, 'unit' => 'hours', 'activeHours' => true]],
                            ['id' => 'w9', 'kind' => 'message', 'data' => ['mode' => 'ai', 'approval' => 'approve', 'instruction' => "Thank them for connecting, by first name. Say one specific, genuine thing about their work or a recent post of theirs. End with one easy question about what they do. Two or three sentences.\n" . $friendly]],
                            ['id' => 'w10', 'kind' => 'wait_reply', 'data' => ['amount' => 5, 'unit' => 'days', 'weekdaysOnly' => true], 'branches' => [
                                ['key' => 'replied', 'steps' => [
                                    ['id' => 'w11', 'kind' => 'notify', 'data' => ['notify' => true, 'message' => 'They replied to your welcome message: answer them on LinkedIn.', 'stage' => 'Replied']],
                                ]],
                                ['key' => 'no_reply', 'steps' => [
                                    ['id' => 'w12', 'kind' => 'end', 'data' => ['outcome' => 'Connected, no reply yet']],
                                ]],
                            ]],
                        ]],
                        ['key' => 'not_accepted', 'steps' => [
                            ['id' => 'w13', 'kind' => 'end', 'data' => ['outcome' => 'Did not accept']],
                        ]],
                    ]],
                ]];

            case 'conversation':
                return ['version' => 1, 'steps' => [
                    $start($campaignStart),
                    ['id' => 'c1', 'kind' => 'connect', 'data' => ['note' => 'none']],
                    ['id' => 'c2', 'kind' => 'wait_accept', 'data' => ['days' => 14, 'withdraw' => true], 'branches' => [
                        ['key' => 'accepted', 'steps' => [
                            ['id' => 'c3', 'kind' => 'wait', 'data' => ['min' => 2, 'max' => 8, 'unit' => 'hours', 'activeHours' => true]],
                            ['id' => 'c4', 'kind' => 'message', 'data' => ['mode' => 'ai', 'approval' => 'approve', 'instruction' => "A first message after they accepted: thank them for connecting by first name, mention one specific thing about them, and ask one easy question about their work. Say what I do in a few words only if it fits naturally, never as an offer.\n" . $friendly]],
                            ['id' => 'c5', 'kind' => 'wait_reply', 'data' => ['amount' => 4, 'unit' => 'days', 'weekdaysOnly' => true], 'branches' => [
                                ['key' => 'replied', 'steps' => [
                                    ['id' => 'c6', 'kind' => 'decision', 'data' => [
                                        'instruction' => 'Read their reply. "Interested" when they want to know more, ask about working together or say they have the problem I help with. "Question" when they ask me something. "Not now" when they are busy, not interested or say no. Anything else otherwise.',
                                        'branches' => [
                                            ['key' => 'interested', 'label' => 'Interested', 'description' => 'wants to know more or to work together'],
                                            ['key' => 'question', 'label' => 'Question', 'description' => 'asks me something'],
                                            ['key' => 'not_now', 'label' => 'Not now', 'description' => 'busy, not interested or says no'],
                                        ],
                                    ], 'branches' => [
                                        ['key' => 'interested', 'steps' => [
                                            ['id' => 'c7', 'kind' => 'ai_reply', 'data' => ['approval' => 'approve', 'delayMin' => 20, 'delayMax' => 90, 'facts' => '', 'instruction' => "Thank them, answer what they said, and suggest a short call or chat at a time that suits them. Do not push.\n" . $friendly]],
                                            ['id' => 'c8', 'kind' => 'notify', 'data' => ['notify' => true, 'message' => 'Someone is interested: follow up on LinkedIn.', 'stage' => 'Interested']],
                                        ]],
                                        ['key' => 'question', 'steps' => [
                                            ['id' => 'c9', 'kind' => 'ai_reply', 'data' => ['approval' => 'approve', 'delayMin' => 20, 'delayMax' => 90, 'facts' => '', 'instruction' => "Answer their question simply and honestly with the facts given. If the facts do not answer it, say I will check and get back to them.\n" . $friendly]],
                                            ['id' => 'c10', 'kind' => 'goto', 'data' => ['target' => 'c5']],
                                        ]],
                                        ['key' => 'not_now', 'steps' => [
                                            ['id' => 'c11', 'kind' => 'ai_reply', 'data' => ['approval' => 'approve', 'delayMin' => 30, 'delayMax' => 120, 'facts' => '', 'instruction' => "A short, warm answer: no problem at all, wish them well, and leave the door open. One or two sentences.\n" . $friendly]],
                                            ['id' => 'c12', 'kind' => 'end', 'data' => ['outcome' => 'Not now']],
                                        ]],
                                        ['key' => 'other', 'steps' => [
                                            ['id' => 'c13', 'kind' => 'notify', 'data' => ['notify' => true, 'message' => 'A reply the AI could not place: read it and answer on LinkedIn.', 'stage' => 'Replied']],
                                        ]],
                                    ]],
                                ]],
                                ['key' => 'no_reply', 'steps' => [
                                    ['id' => 'c14', 'kind' => 'message', 'data' => ['mode' => 'ai', 'approval' => 'approve', 'instruction' => "A light nudge after no reply: one or two sentences, friendly, no pressure, maybe a simple question. Do not repeat the first message.\n" . $friendly]],
                                    ['id' => 'c15', 'kind' => 'wait_reply', 'data' => ['amount' => 5, 'unit' => 'days', 'weekdaysOnly' => true], 'branches' => [
                                        ['key' => 'replied', 'steps' => [
                                            ['id' => 'c16', 'kind' => 'goto', 'data' => ['target' => 'c6']],
                                        ]],
                                        ['key' => 'no_reply', 'steps' => [
                                            ['id' => 'c17', 'kind' => 'end', 'data' => ['outcome' => 'No reply']],
                                        ]],
                                    ]],
                                ]],
                            ]],
                        ]],
                        ['key' => 'not_accepted', 'steps' => [
                            ['id' => 'c18', 'kind' => 'end', 'data' => ['outcome' => 'Did not accept']],
                        ]],
                    ]],
                ]];

            case 'commenters':
                return ['version' => 1, 'steps' => [
                    $start(['campaigns' => false, 'campaignIds' => [], 'stage' => 'new', 'contacts' => false, 'commenters' => true, 'commenterDays' => 14, 'perDay' => 15]),
                    ['id' => 'm1', 'kind' => 'reply_comment', 'data' => ['approval' => 'approve', 'like' => true, 'instruction' => "Thank them for their comment by first name and answer what they said, warmly, in one or two sentences.\n" . $friendly]],
                    ['id' => 'm2', 'kind' => 'wait', 'data' => ['min' => 1, 'max' => 2, 'unit' => 'days', 'weekdaysOnly' => false, 'activeHours' => true]],
                    ['id' => 'm3', 'kind' => 'is_connected', 'data' => [], 'branches' => [
                        ['key' => 'yes', 'steps' => [
                            ['id' => 'm4', 'kind' => 'message', 'data' => ['mode' => 'ai', 'approval' => 'approve', 'instruction' => "Thank them for commenting on my post and ask one easy question about what they shared or about their work. Two or three sentences.\n" . $friendly]],
                            ['id' => 'm5', 'kind' => 'wait_reply', 'data' => ['amount' => 5, 'unit' => 'days', 'weekdaysOnly' => true], 'branches' => [
                                ['key' => 'replied', 'steps' => [
                                    ['id' => 'm6', 'kind' => 'notify', 'data' => ['notify' => true, 'message' => 'A commenter replied to your message: answer them on LinkedIn.', 'stage' => 'Replied']],
                                ]],
                                ['key' => 'no_reply', 'steps' => [
                                    ['id' => 'm7', 'kind' => 'end', 'data' => ['outcome' => 'No reply']],
                                ]],
                            ]],
                        ]],
                        ['key' => 'no', 'steps' => [
                            ['id' => 'm8', 'kind' => 'view_profile', 'data' => []],
                            ['id' => 'm9', 'kind' => 'connect', 'data' => ['note' => 'ai']],
                            ['id' => 'm10', 'kind' => 'wait_accept', 'data' => ['days' => 14, 'withdraw' => false], 'branches' => [
                                ['key' => 'accepted', 'steps' => [
                                    ['id' => 'm11', 'kind' => 'message', 'data' => ['mode' => 'ai', 'approval' => 'approve', 'instruction' => "Thank them for connecting and for their comment on my post. Ask one easy question about their work. Two or three sentences.\n" . $friendly]],
                                ]],
                                ['key' => 'not_accepted', 'steps' => [
                                    ['id' => 'm12', 'kind' => 'end', 'data' => ['outcome' => 'Did not accept']],
                                ]],
                            ]],
                        ]],
                    ]],
                ]];
        }

        return ['version' => 1, 'steps' => [$start($campaignStart)]];
    }
}
