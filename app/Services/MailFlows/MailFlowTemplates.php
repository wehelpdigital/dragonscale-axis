<?php

namespace App\Services\MailFlows;

/**
 * Email flows: the ready-made flows a new flow can start from (New flow > pick one). Each is
 * an ordinary flow afterwards: every email, wait and check can be changed in the builder.
 */
class MailFlowTemplates
{
    public static function for(string $audience): array
    {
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
