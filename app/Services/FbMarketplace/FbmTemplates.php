<?php

namespace App\Services\FbMarketplace;

/**
 * Marketplace manager: the ready-made reply flows a new flow can start from. Each is an
 * ordinary flow afterwards: every step can be changed in the builder.
 */
class FbmTemplates
{
    private static int $n = 0;

    private static function id(): string
    {
        return 'm' . (++self::$n);
    }

    private static function node(string $kind, array $data, ?array $branches = null): array
    {
        $n = ['id' => self::id(), 'kind' => $kind, 'data' => $data];
        if ($branches !== null) {
            $n['branches'] = $branches;
        }

        return $n;
    }

    public static function all(): array
    {
        return [
            'answer' => [
                'name' => 'Answer every buyer (AI)',
                'about' => 'The AI answers each buyer from the listing and your notes, sorts what they want, follows up once when they go quiet, and hands you the ones ready to buy.',
                'graph' => self::answer(),
            ],
            'available' => [
                'name' => '"Available pa?" then hand over',
                'about' => 'A quick written answer that it is still available with its price, then the chat is yours once they answer. One follow-up when they do not.',
                'graph' => self::available(),
            ],
            'handover' => [
                'name' => 'AI first answer, then me',
                'about' => 'The AI gives the first answer so nobody waits, then every chat is handed to you.',
                'graph' => self::handover(),
            ],
            'stock' => [
                'name' => 'Sold out? Say so. Else the AI answers',
                'about' => 'Uses the listing\'s inventory: when none are left it says so kindly and ends; else the AI answers and the chat shows in your inbox once they answer back.',
                'graph' => self::stock(),
            ],
        ];
    }

    private static function answer(): array
    {
        self::$n = 0;
        $start = self::node('start', []);
        $first = self::node('reply', ['instruction' => 'Answer their message. If they ask whether it is still available, say yes and ask when they would like to see or get it.',
            'approval' => 'auto', 'handoffUnsure' => true]);
        $waitId = null;
        $decide = self::node('decide', ['instruction' => 'A buyer who names a time, asks where to meet or says they will take it is ready to buy.', 'branches' => [
            ['key' => 'ready', 'label' => 'Ready to buy', 'description' => 'They want it: they name a time or place to meet, ask how to pay, or say they will take it.'],
            ['key' => 'haggle', 'label' => 'Haggling', 'description' => 'They offer a lower price or ask for the last price / a discount.'],
            ['key' => 'question', 'label' => 'Asks a question', 'description' => 'They ask about the item, its condition, size, delivery or the meet-up.'],
            ['key' => 'no', 'label' => 'Not interested', 'description' => 'They say no, found another, or say thank you and stop.'],
        ]]);
        $wait = self::node('wait_reply', ['amount' => 3, 'unit' => 'hours']);
        $waitId = $wait['id'];
        $decideId = $decide['id'];
        $decide['branches'] = [
            ['key' => 'ready', 'label' => 'Ready to buy', 'steps' => [
                self::node('reply', ['instruction' => 'They are ready to buy. Thank them and say you will confirm the meet-up (time and place) shortly.', 'approval' => 'auto', 'handoffUnsure' => false]),
                self::node('mark', ['label' => 'Ready to buy']),
                self::node('handoff', ['reason' => 'Ready to buy: confirm the meet-up and the payment.']),
            ]],
            ['key' => 'haggle', 'label' => 'Haggling', 'steps' => [
                self::node('reply', ['instruction' => 'They want a lower price. Answer with the lowest price from the seller\'s notes, never lower. If the notes give no lowest price, say the price is fixed, politely.',
                    'approval' => 'auto', 'handoffUnsure' => true]),
                self::node('inbox', ['note' => 'Haggling: you may want to look.']),
                self::node('goto', ['target' => $waitId]),
            ]],
            ['key' => 'question', 'label' => 'Asks a question', 'steps' => [
                self::node('reply', ['instruction' => 'Answer their question from the listing and the seller\'s notes, then ask if they would like to get it.', 'approval' => 'auto', 'handoffUnsure' => true]),
                self::node('goto', ['target' => $waitId]),
            ]],
            ['key' => 'no', 'label' => 'Not interested', 'steps' => [
                self::node('send', ['text' => 'Sige po, salamat! Message lang po kayo kung magbago ang isip ninyo.']),
                self::node('end', ['outcome' => 'Not interested']),
            ]],
            ['key' => 'other', 'label' => 'Anything else', 'steps' => [
                self::node('handoff', ['reason' => 'The AI was not sure what the buyer wants.']),
            ]],
        ];
        $wait['branches'] = [
            ['key' => 'replied', 'label' => 'Replied', 'steps' => [$decide]],
            ['key' => 'no_reply', 'label' => 'No reply', 'steps' => [
                self::node('send', ['text' => 'Hi {buyer_first_name|po}! Available pa po ang {title|item}. Interested pa po ba kayo?']),
                self::node('wait_reply', ['amount' => 1, 'unit' => 'days'], [
                    ['key' => 'replied', 'label' => 'Replied', 'steps' => [self::node('goto', ['target' => $decideId])]],
                    ['key' => 'no_reply', 'label' => 'No reply', 'steps' => [self::node('end', ['outcome' => 'No answer'])]],
                ]),
            ]],
        ];

        return ['version' => 1, 'steps' => [$start, $first, $wait]];
    }

    private static function available(): array
    {
        self::$n = 0;

        return ['version' => 1, 'steps' => [
            self::node('start', []),
            self::node('send', ['text' => 'Hi {buyer_first_name|po}! Yes, available pa po ang {title|item} - {price}. Kailan po kayo pwede?']),
            self::node('wait_reply', ['amount' => 6, 'unit' => 'hours'], [
                ['key' => 'replied', 'label' => 'Replied', 'steps' => [self::node('handoff', ['reason' => 'They answered.'])]],
                ['key' => 'no_reply', 'label' => 'No reply', 'steps' => [
                    self::node('send', ['text' => 'Hi {buyer_first_name|po}, interested pa po ba kayo sa {title|item}?']),
                    self::node('wait_reply', ['amount' => 1, 'unit' => 'days'], [
                        ['key' => 'replied', 'label' => 'Replied', 'steps' => [self::node('handoff', ['reason' => 'They answered the follow-up.'])]],
                        ['key' => 'no_reply', 'label' => 'No reply', 'steps' => [self::node('end', ['outcome' => 'No answer'])]],
                    ]),
                ]],
            ]),
        ]];
    }

    private static function stock(): array
    {
        self::$n = 0;

        return ['version' => 1, 'steps' => [
            self::node('start', []),
            self::node('check', ['cond' => 'none_left', 'n' => 1], [
                ['key' => 'yes', 'label' => 'Yes', 'steps' => [
                    self::node('send', ['text' => 'Hi {buyer_first_name|po}! Pasensya na po, sold out na po ang {title|item}. Salamat po sa interest!']),
                    self::node('end', ['outcome' => 'Sold out']),
                ]],
                ['key' => 'no', 'label' => 'No', 'steps' => [
                    self::node('reply', ['instruction' => 'Answer their message from the listing and my notes. If they ask how many are left, say so.', 'approval' => 'auto', 'handoffUnsure' => true]),
                    self::node('wait_reply', ['amount' => 6, 'unit' => 'hours'], [
                        ['key' => 'replied', 'label' => 'Replied', 'steps' => [self::node('handoff', ['reason' => 'They answered back.'])]],
                        ['key' => 'no_reply', 'label' => 'No reply', 'steps' => [self::node('end', ['outcome' => 'No answer'])]],
                    ]),
                ]],
            ]),
        ]];
    }

    private static function handover(): array
    {
        self::$n = 0;

        return ['version' => 1, 'steps' => [
            self::node('start', []),
            self::node('reply', ['instruction' => 'Give a short, helpful first answer. Say you will reply properly soon if they ask something you cannot answer.', 'approval' => 'auto', 'handoffUnsure' => false]),
            self::node('handoff', ['reason' => 'The first answer went; the chat is yours.']),
        ]];
    }
}
