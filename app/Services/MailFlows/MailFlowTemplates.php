<?php

namespace App\Services\MailFlows;

use App\Modules\Crm\Services\CrmFlows;
use App\Services\Sales\SalesFlows;

/**
 * Email flows: the ready-made flows a new flow can start from (New flow > pick one). Each is
 * an ordinary flow afterwards: every email, wait and check can be changed in the builder.
 * Sales & Orders' companies get theirs made once, switched off (SalesFlows::prefill).
 */
class MailFlowTemplates
{
    public static function for(string $audience): array
    {
        if (SalesFlows::is($audience)) {
            return self::sales($audience);
        }
        if (CrmFlows::is($audience)) {
            return self::crm($audience);
        }

        return $audience === 'salpakan' ? self::salpakan() : self::touristguide();
    }

    private static int $n = 0;

    private static function id(): string
    {
        return 's' . (++self::$n);
    }

    private static function start(string $trigger, array $extra = []): array
    {
        return ['id' => self::id(), 'kind' => 'start', 'data' => array_merge(['trigger' => $trigger, 'days' => 14, 'minGames' => 1, 'segment' => '',
            'ongoing' => false, 'backfillDays' => 0, 'perDay' => 200], $extra)];
    }

    private static function email(string $subject, string $body, array $extra = []): array
    {
        return ['id' => self::id(), 'kind' => 'email', 'data' => array_merge(['mode' => 'write', 'subject' => $subject, 'body' => $body,
            'instruction' => '', 'button' => '', 'buttonUrl' => '', 'anyHour' => false], $extra)];
    }

    private static function wait(int $amount, string $unit = 'days'): array
    {
        return ['id' => self::id(), 'kind' => 'wait', 'data' => ['amount' => $amount, 'unit' => $unit]];
    }

    private static function check(string $condition, int $within, array $yes, array $no, string $unit = 'days'): array
    {
        return ['id' => self::id(), 'kind' => 'check', 'data' => ['condition' => $condition, 'within' => $within, 'unit' => $unit], 'branches' => [
            ['key' => 'yes', 'label' => 'Yes', 'steps' => $yes],
            ['key' => 'no', 'label' => 'No', 'steps' => $no],
        ]];
    }

    private static function end(string $outcome = ''): array
    {
        return ['id' => self::id(), 'kind' => 'end', 'data' => ['outcome' => $outcome]];
    }

    private static function mark(string $label): array
    {
        return ['id' => self::id(), 'kind' => 'mark', 'data' => ['label' => $label]];
    }

    private static function flow(array $steps): array
    {
        return ['version' => 1, 'steps' => $steps];
    }

    /** The CRM's (2027-01-02): an offer to live emails, a welcome for new contacts, a follow-up when a tag goes on. */
    private static function crm(string $audience): array
    {
        self::$n = 0;
        $name = CrmFlows::audience($audience)['name'];
        $team = 'The ' . $name . ' team';

        return [
            'offer' => [
                'name' => 'An offer to everyone whose email is live',
                'about' => 'Everyone of ' . $name . ' who replied, clicked or opened gets an offer, then one reminder to those who did not open it. Write the offer first.',
                'graph' => self::flow([
                    self::start('newsletter', ['segment' => 'live', 'perDay' => 60]),
                    self::email('{first_name|Hi}, something for {business_name|you}', "Hi {first_name|there},\n\n(Write the offer here: what it is, who it is for, and what they get.)\n\nIf it is not for you, just reply and tell me, and I will not bring it up again.\n\n" . $team),
                    self::check('opened', 4, [self::end('Opened the offer')], [
                        self::email('Re: {first_name|Hi}, something for {business_name|you}', "Hi {first_name|there},\n\nJust bringing this up once more in case it got buried.\n\n(One or two lines: the offer again, and the easiest way to say yes.)\n\n" . $team),
                        self::end('Reminded once'),
                    ]),
                ]),
            ],
            'welcome' => [
                'name' => 'Welcome a new contact',
                'about' => 'Someone becomes a contact of ' . $name . ' (from Lead Finder, by hand or from a CSV): a short hello, then a second email a week later unless they wrote back.',
                'graph' => self::flow([
                    self::start('new_contact'),
                    self::wait(1, 'days'),
                    self::email('Thanks for being in touch, {first_name|there}', "Hi {first_name|there},\n\n(Say who you are in one line and what " . $name . " does for businesses like {business_name|yours}.)\n\n" . $team),
                    self::check('replied', 7, [self::end('They wrote back')], [
                        self::email('One thing that may help {business_name|you}', "Hi {first_name|there},\n\n(One useful tip or link for them, no selling.)\n\n" . $team),
                        self::end('Welcomed'),
                    ]),
                ]),
            ],
            'tagged' => [
                'name' => 'Follow up when a tag goes on',
                'about' => 'The moment a contact gets the tag you pick (for example "Interested"), an email goes out; a reminder three days later if they did not open it.',
                'graph' => self::flow([
                    self::start('tagged'),
                    self::email('{first_name|Hi}, here is what I promised', "Hi {first_name|there},\n\n(What this tag means they want, and the next step.)\n\n" . $team),
                    self::check('opened', 3, [self::end('Opened')], [
                        self::email('Re: {first_name|Hi}, here is what I promised', "Hi {first_name|there},\n\nIn case you missed it: (the next step again).\n\n" . $team),
                        self::end('Reminded once'),
                    ]),
                ]),
            ],
            'manual' => [
                'name' => 'People I put in from the CRM',
                'about' => 'Nobody goes in by themselves: you put people in from the CRM\'s contacts (one, the ticked ones, or all that match a filter).',
                'graph' => self::flow([
                    self::start('manual'),
                    self::email('{first_name|Hi}', "Hi {first_name|there},\n\n(Your email.)\n\n" . $team),
                    self::end('Sent'),
                ]),
            ],
        ];
    }

    private static function touristguide(): array
    {
        self::$n = 0;

        return [
            'inquiry' => [
                'name' => 'Confirm a business inquiry',
                'about' => 'The moment a business sends the List your business form: an email that says we have it, then an invitation to make their free business account.',
                'graph' => self::flow([
                    self::start('inquiry'),
                    self::email('We got your inquiry, {first_name|there}', "Hi {first_name|there},\n\nThank you for telling us about **{business_name|your business}** in {town|your area}. We have your inquiry, and someone from TouristGuide.ph will get back to you within 2 working days.\n\nWhat happens next:\n- We look at your details and your area\n- We reply with how your business can show up on the guides travelers read\n- If you have photos or a menu or rate list, you can reply to this email with them\n\nIf you want to start now, you can make your free business account and add your details yourself:\n{signup_link}\n\nSalamat!\nThe TouristGuide.ph team", ['anyHour' => true]),
                    self::wait(2),
                    self::check('business_account', 0, [
                        self::end('Made a business account'),
                    ], [
                        self::email('Your free business page on TouristGuide.ph', "Hi {first_name|there},\n\nA quick follow-up on {business_name|your business}. With a free business account you can add your photos, your products or rooms, your opening hours and how to reach you.\n\nOnce your page is complete, it is recommended on the TouristGuide.ph pages about {town|your area} and in the trip planner travelers use, and you can see how many people saw it and clicked.\n\nIt takes about 10 minutes.", ['button' => 'Make my business account', 'buttonUrl' => '{signup_link}']),
                        self::check('business_account', 5, [
                            self::end('Made a business account'),
                        ], [
                            self::mark('Follow up by phone'),
                            self::end('No account yet'),
                        ]),
                    ]),
                ]),
            ],
            'traveler' => [
                'name' => 'Welcome a traveler',
                'about' => 'When a traveler signs up: a welcome email, then a nudge to plan the first trip.',
                'graph' => self::flow([
                    self::start('traveler_signup'),
                    self::email('Welcome to TouristGuide.ph, {first_name|there}', "Hi {first_name|there},\n\nYour TouristGuide.ph account is ready. Here is what you can do with it:\n- Save places, food stops and fiestas you want to see\n- Plan a trip day by day with the trip planner\n- Share your trip with the people coming with you\n\nHave a good trip!", ['anyHour' => true, 'button' => 'Plan a trip', 'buttonUrl' => '{trip_link}']),
                    self::wait(3),
                    self::check('clicked', 0, [
                        self::end('Started planning'),
                    ], [
                        self::email('Where are you going next?', "Hi {first_name|there},\n\nPick a town or a province and the trip planner puts together the places to see, where to eat and how long each stop takes. You can change everything after.\n\nIt is free.", ['button' => 'Start my trip plan', 'buttonUrl' => '{trip_link}']),
                        self::end(),
                    ]),
                ]),
            ],
            'business' => [
                'name' => 'Welcome a business owner',
                'about' => 'When a business owner signs up: confirm the account, then help them finish their business page until it is live.',
                'graph' => self::flow([
                    self::start('business_signup'),
                    self::email('Your business account is ready, {first_name|there}', "Hi {first_name|there},\n\nWelcome to TouristGuide.ph. Your business account is ready.\n\nTo get recommended to travelers, finish your business page:\n- Your business name, type and where it is (pin it on the map)\n- A few clear photos\n- Your products, rooms or services, with prices if you can\n- Your opening hours and how to reach you\n\nWhen it is complete, it goes live and is shown on the pages and trips that fit it.", ['anyHour' => true, 'button' => 'Finish my business page', 'buttonUrl' => '{dashboard_link}']),
                    self::wait(2),
                    self::check('business_live', 0, [
                        self::end('Business is live'),
                    ], [
                        self::email('A few details left on your business page', "Hi {first_name|there},\n\nYour business page is not live yet. Most owners finish it in about 10 minutes: photos, your products or rooms, and your hours.\n\nOnce it is live, you see how many travelers saw it and clicked, every day.", ['button' => 'Finish my business page', 'buttonUrl' => '{dashboard_link}']),
                        self::check('business_live', 4, [
                            self::end('Business is live'),
                        ], [
                            self::mark('Needs help with the business page'),
                            self::email('Need a hand with your business page?', "Hi {first_name|there},\n\nIf something is in the way, just reply to this email and tell us. We can help you add your details.", []),
                            self::end('Not live yet'),
                        ]),
                    ]),
                ]),
            ],
            'live' => [
                'name' => 'Your business is live',
                'about' => 'When a business goes live: congratulations and how recommendations and the numbers work, then a check-in after a week.',
                'graph' => self::flow([
                    self::start('business_published'),
                    self::email('{business_name|Your business} is live on TouristGuide.ph', "Hi {first_name|there},\n\nGood news: **{business_name|your business}** is now live on TouristGuide.ph.\n\nWe recommend it on the pages travelers read about {town|your area} and in the trip planner, where it fits. In your dashboard you see:\n- How many times it was shown\n- How many people clicked it\n- Calls, website and map clicks\n\nKeep your photos, prices and hours up to date: complete pages get more clicks.", ['anyHour' => true, 'button' => 'See my business page', 'buttonUrl' => '{business_link|{dashboard_link}}']),
                    self::wait(7),
                    self::email('Your first week on TouristGuide.ph', "Hi {first_name|there},\n\nYour first week is done. Have a look at your numbers in the dashboard: how many travelers saw {business_name|your business} and what they clicked.\n\nTip: new photos and a current price list are the quickest way to get more clicks.", ['button' => 'See my numbers', 'buttonUrl' => '{dashboard_link}']),
                    self::end(),
                ]),
            ],
            'newsletter' => [
                'name' => 'Newsletter',
                'about' => 'One email to a group (travelers, business owners, inquiries or everyone).',
                'graph' => self::flow([
                    self::start('newsletter', ['segment' => 'travelers']),
                    self::email('What is new on TouristGuide.ph', "Hi {first_name|there},\n\nWrite your news here.", []),
                    self::end(),
                ]),
            ],
        ];
    }

    /**
     * Sales & Orders: per company, unfinished-checkout reminders (not TouristGuide.ph: a top-up
     * is never left unpaid), receipt received, payment not accepted and thank you. Written in
     * each company's words; no claims the business has not made (no times promised, no reviews).
     */
    private static function sales(string $audience): array
    {
        self::$n = 0;
        $w = match ($audience) {
            'sales_lemonjuice' => [
                'team' => 'The LemonJuice.io team',
                'pay' => 'You can pay with GCash, a bank transfer or PayPal. With GCash or a bank transfer, upload the screenshot of your receipt on the same page and we check it.',
                'ready' => 'Your {item} is in your LemonJuice.io account now.',
                'checked' => 'A person checks it, and your {item} is in your LemonJuice.io account as soon as it is approved.',
                'open' => 'Open LemonJuice.io',
            ],
            'sales_anee' => [
                'team' => 'The anee.io team',
                'pay' => 'You can pay with GCash, a bank transfer or PayPal on the checkout page. With GCash or a bank transfer, upload the screenshot of your receipt there.',
                'ready' => 'Your {item} is ready in anee.io.',
                'checked' => 'A person checks it, and your {item} is ready in anee.io as soon as it is approved.',
                'open' => 'Open anee.io',
            ],
            'sales_touristguide' => [
                'team' => 'The TouristGuide.ph team',
                'pay' => 'Send the top-up again with the screenshot of your GCash receipt.',
                'ready' => 'Your {item} are in your TouristGuide.ph balance now.',
                'checked' => 'A person checks the GCash receipt, and the {item} are added to your balance as soon as it is approved.',
                'open' => 'Open my dashboard',
            ],
            'sales_salpakan' => [
                'team' => 'The Salpakan Generals team',
                'pay' => 'You can pay with GCash or PayPal. With GCash, upload the screenshot of your receipt on the same page.',
                'ready' => '{item} is in your Salpakan Generals account: open the game to use it.',
                'checked' => 'A person checks it, and {item} is in your account as soon as it is approved.',
                'open' => 'Play now',
            ],
            default => [
                'team' => '{company}',
                'pay' => 'Pay the way you chose at checkout and send the screenshot of your receipt. If you need the payment details again, reply to this email.',
                'ready' => 'We are getting your order ready.',
                'checked' => 'A person checks it, and we get your order ready as soon as it is approved.',
                'open' => '',
            ],
        };
        $sign = "\n\n" . $w['team'];
        // (a store order has no checkout page to send them to unless Settings has one: the button is left out when {pay_link} is empty)
        $button = fn (string $words) => ['button' => $words, 'buttonUrl' => '{pay_link}'];
        $here = $audience === 'sales_store'
            ? 'If something got in the way, reply to this email and we will help you finish it.'
            : "If something got in the way, you can finish it here:\n{pay_link}";
        $again = $audience === 'sales_store' ? '' : "\n{pay_link}";
        $siteButton = $w['open'] !== '' ? ['button' => $w['open'], 'buttonUrl' => $audience === 'sales_touristguide' ? '{pay_link}' : '{site_link}'] : [];

        $out = [];
        if ($audience !== 'sales_touristguide') {
            $out['abandoned'] = [
                'name' => 'Unfinished checkout reminders',
                'about' => 'When a checkout is still not paid 2 hours after it started: a reminder, a second one the next day, and a last one 2 days later. It stops by itself when they pay, send a receipt or pay another order.',
                'graph' => self::flow([
                    self::start('abandoned', ['hours' => 2, 'backfillDays' => 1, 'itemType' => '', 'alsoCancelled' => false, 'keepGoingWhenPaid' => false]),
                    self::email('Your order is waiting, {first_name|there}', "Hi {first_name|there},\n\nYou started an order for **{item}** ({amount}), and it is not paid yet.\n\n" . $here . "\n\n" . $w['pay'] . "\n\nIf you have a question, just reply to this email." . $sign, $button('Finish my order')),
                    self::wait(1),
                    self::check('paid', 0, [
                        self::end('Paid'),
                    ], [
                        self::email('Still want {item}?', "Hi {first_name|there},\n\nYour order {order_no} for **{item}** ({amount}) is still open.\n\n" . $w['pay'] . "\n\nIf the payment did not go through, or you are not sure how to pay, reply to this email and we will help." . $sign, $button('Finish my order')),
                        self::wait(2),
                        self::check('paid', 0, [
                            self::end('Paid'),
                        ], [
                            self::email('Last reminder about your order {order_no}', "Hi {first_name|there},\n\nThis is the last email about your order for **{item}** ({amount}). " . ($audience === 'sales_store' ? 'If you still want it, reply to this email and we will help you finish it.' : "If you still want it, you can finish it here:\n{pay_link}") . "\n\nIf you changed your mind, you do not need to do anything." . $sign, $button('Finish my order')),
                            self::mark('Did not finish checkout'),
                            self::end('Not paid'),
                        ]),
                    ]),
                ]),
            ];
        }
        $out['review'] = [
            'name' => 'Receipt received',
            'about' => 'When a payment receipt waits for a person to check: an email that says it came in and what happens next.',
            'graph' => self::flow([
                self::start('review', ['backfillDays' => 0, 'itemType' => '']),
                self::email('We got your payment receipt, {first_name|there}', "Hi {first_name|there},\n\nThank you. We received the receipt for your order {order_no} (**{item}**, {amount}).\n\n" . $w['checked'] . "\n\nYou do not need to do anything else. If something is wrong with the payment, reply to this email." . $sign, ['anyHour' => true]),
                self::end('Told them'),
            ]),
        ];
        $out['rejected'] = [
            'name' => 'Payment not accepted',
            'about' => 'When a payment is not accepted: why, and how to pay again.',
            'graph' => self::flow([
                self::start('rejected', ['backfillDays' => 0, 'itemType' => '']),
                self::email('We could not accept your payment for {order_no}', "Hi {first_name|there},\n\nWe checked the payment for your order **{item}** ({amount}) and could not accept it:\n\n{reason|The receipt did not match the order.}\n\n" . $w['pay'] . $again . "\n\nIf you think this is a mistake, reply to this email with your receipt and we will look again." . $sign, ['anyHour' => true] + $button('Pay again')),
                self::end('Told them'),
            ]),
        ];
        $out['paid'] = [
            'name' => 'Thank you for your order',
            'about' => 'When a sale is paid: a thank-you email.',
            'graph' => self::flow([
                self::start('paid', ['backfillDays' => 0, 'itemType' => '']),
                self::email('Thank you, {first_name|there}! Your payment is in', "Hi {first_name|there},\n\nWe received {amount} for **{item}** (order {order_no}). " . $w['ready'] . "\n\nIf anything is not right, reply to this email." . $sign, ['anyHour' => true] + $siteButton),
                self::end('Thanked'),
            ]),
        ];

        return $out;
    }

    private static function salpakan(): array
    {
        self::$n = 0;

        return [
            'welcome' => [
                'name' => 'Welcome new players',
                'about' => 'When a player signs up: a welcome email, then tips if they have not played yet.',
                'graph' => self::flow([
                    self::start('new_player'),
                    self::email('Welcome to Salpakan Generals, {first_name}!', "Hi {first_name},\n\nWelcome to Salpakan Generals! Your army is ready.\n\nThree tips for your first matches:\n- Keep your Flag behind strong pieces, never at the very front\n- Your Spy beats every officer: use it to take out the enemy's Five-Star General\n- Privates are many: send them first to find out what the other side has\n\nGood luck, General.", ['anyHour' => true, 'button' => 'Play now', 'buttonUrl' => '{play_link}']),
                    self::wait(2),
                    self::check('played_again', 0, [
                        self::end('Playing'),
                    ], [
                        self::email('Your first match is waiting, {first_name}', "Hi {first_name},\n\nYou have not played your first match yet. Play the AI first to learn the board, then take on players online.\n\nEvery match is free.", ['button' => 'Play my first match', 'buttonUrl' => '{play_link}']),
                        self::end(),
                    ]),
                ]),
            ],
            'comeback' => [
                'name' => 'Come back (stopped playing)',
                'about' => 'When a player has not played for 14 days: a "we miss you", a second try a few days later, then they are labelled.',
                'graph' => self::flow([
                    self::start('inactive', ['days' => 14, 'minGames' => 1]),
                    self::email('We miss you on the board, {first_name}', "Hi {first_name},\n\nIt has been {days_away|a few} days since your last match. Your army is still waiting for orders.\n\nCome back for a quick match: a game takes about 10 minutes.", ['button' => 'Play a match', 'buttonUrl' => '{play_link}']),
                    self::check('played_again', 4, [
                        self::end('Came back'),
                    ], [
                        self::email('One match, {first_name}?', "Hi {first_name},\n\nNew players join every day, and the leaderboards changed since you last played. Show them how a {rank|real} General plays.", ['button' => 'Play now', 'buttonUrl' => '{play_link}']),
                        self::check('played_again', 7, [
                            self::end('Came back'),
                        ], [
                            self::mark('Away'),
                            self::end('Still away'),
                        ]),
                    ]),
                ]),
            ],
            'thanks' => [
                'name' => 'Thank buyers',
                'about' => 'After a purchase: a thank-you email.',
                'graph' => self::flow([
                    self::start('purchase'),
                    self::email('Thank you, {first_name}!', "Hi {first_name},\n\nThank you for getting **{item|your purchase}**. It helps us keep Salpakan Generals free for everyone.\n\nIf anything is wrong with it, reply to this email and we will fix it.", ['anyHour' => true]),
                    self::end(),
                ]),
            ],
            'newsletter' => [
                'name' => 'Newsletter to players',
                'about' => 'One email to a group of players (everyone, played lately, stopped playing, buyers).',
                'graph' => self::flow([
                    self::start('newsletter', ['segment' => 'all', 'days' => 30]),
                    self::email('News from Salpakan Generals', "Hi {first_name},\n\nWrite your news here.", ['button' => 'Play now', 'buttonUrl' => '{play_link}']),
                    self::end(),
                ]),
            ],
        ];
    }
}
