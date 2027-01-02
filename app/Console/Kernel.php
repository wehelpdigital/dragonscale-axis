<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('inspire')->hourly();

        // OutreachEngine ("Lead Finder"). QUEUE_CONNECTION is sync, so cron is
        // the module's real execution path rather than a queue worker. Every
        // entry is withoutOverlapping() because a second copy of a run would
        // re-send the email the first one is still holding.
        /* AniSystem's mail.
         *
         * Every ten minutes rather than once a day, because the command does
         * two things: it checks whether any season's notification HOUR has
         * come round (a hundred seasons, a hundred different hours — one cron
         * cannot be set to all of them), and it drains whatever is due in the
         * book. A season is still only ever queued once a day; the guard is
         * notifyLastSentDate, written the moment the rows are made so a run
         * that dies mid-send cannot post everybody a second copy. */
        $schedule->command('anisystem:mail-run --limit=50')->everyTenMinutes()->withoutOverlapping();
        // RSS Feeds: each source keeps its own interval; this only asks who is due.
        $schedule->command('rss:refresh')->everyFiveMinutes()->withoutOverlapping(10);
        // Games: Salpakan Generals players, activity and orders from the game
        // server, its sales into /ecom-orders, its players into Acumbamail. Each
        // step keeps its own cursor, so a run cut short at 12 minutes loses nothing.
        $schedule->command('games:sync salpakan --seconds=720 --by=scheduler')->everyFifteenMinutes()->withoutOverlapping(30);
        // Games > Website: the web checkout's receipts, approvals and expired links.
        $schedule->command('games:payments')->everyMinute()->withoutOverlapping(10);
        // Sends the flows' emails. Its lock lasts 15 minutes, not the default day (2026-12-17): a
        // run cut off by a deploy must not stop the sending until tomorrow. Its own lock name,
        // so a day-long lock left from before does not hold it either.
        $schedule->command('outreach:process-queue')->everyMinute()
            ->createMutexNameUsing('outreach-process-queue-15m')->withoutOverlapping(15);
        // Lead Finder > AI Flows: moves each lead through its flow (waits, replies, AI
        // decisions, AI replies) and readies emails; process-queue above sends them.
        $schedule->command('outreach:flows --seconds=50')->everyMinute()->withoutOverlapping(10)->runInBackground();
        // Reads every mailbox's new email every minute (2026-12-17, the user: "can you make it
        // dynamic that it checks the inbox no need to click check for replies?"; was every 5),
        // in the background so a slow mail server never holds up the jobs after it. Its lock
        // lasts 15 minutes, not the default day: a run cut off by a deploy must not stop the
        // email coming in until tomorrow. Its own lock name, so a day-long lock left from
        // before that change does not hold it either.
        $schedule->command('outreach:fetch-replies')->everyMinute()
            ->createMutexNameUsing('outreach-fetch-replies-15m')->withoutOverlapping(15)->runInBackground();
        $schedule->command('outreach:scrape-grids --limit=3')->everyTwoMinutes()->withoutOverlapping();
        // The free website check for new leads. Leads with no website (most of them) are
        // handed to the AI research in an instant, so it can take 30 a minute; in the
        // background so a slow website never holds up the rest of the schedule.
        $schedule->command('outreach:enrich-leads --limit=30')->everyMinute()->withoutOverlapping(15)->runInBackground();
        // Lead Finder: AI research of leads whose website showed no email. Two
        // workers side by side (each claims its leads atomically), in the background
        // so they run together; each stops starting new leads after 50 seconds.
        $schedule->command('outreach:ai-search --worker=1 --seconds=50')->everyMinute()->withoutOverlapping(10)->runInBackground();
        $schedule->command('outreach:ai-search --worker=2 --seconds=50')->everyMinute()->withoutOverlapping(10)->runInBackground();
        $schedule->command('outreach:categorize-leads --limit=100')->everyFiveMinutes()->withoutOverlapping();
        // Lead Finder "Check the email" (shown on Lead Finder > Flows): every address found goes to Reoon (5 at a time),
        // every minute, within 50 s, in the background so a slow mail server never holds up the rest.
        $schedule->command('outreach:verify-emails --limit=100 --seconds=50')->everyMinute()->withoutOverlapping(10)->runInBackground();
        // Lead Finder > Flows > Sender health (2026-12-24): the inbox tests by themselves, the DMARC
        // reports read, and each mailbox's score read again once an hour, which slows down or pauses
        // its flows when it falls. In the background: a slow mail server never holds up the rest.
        $schedule->command('outreach:sender-health')->everyTenMinutes()->withoutOverlapping(30)->runInBackground();
        // LinkedIn: scheduled posts that are due go out (official API), and the
        // AI comment replies the reply rules asked for get written. The rest of
        // the module's work is done by the Chrome extension.
        $schedule->command('linkedin:run')->everyMinute()->withoutOverlapping(10);
        // Studio: scheduled posts go out to Facebook, Instagram, YouTube,
        // TikTok, LinkedIn and X, and uploads still processing are followed
        // up. AI videos run on their own (they can take minutes) so they
        // never hold up a post. Both in the background: a long upload must
        // not delay the rest of the minute's commands.
        $schedule->command('studio:run')->everyMinute()->withoutOverlapping(30)->runInBackground();
        $schedule->command('studio:run --ai')->everyMinute()->withoutOverlapping(30)->runInBackground();
        // Studio files deleted 30 days ago lose their bytes in storage (Media library > Recently deleted).
        $schedule->command('studio:media-purge')->dailyAt('03:40')->withoutOverlapping(60)->runInBackground();
        // Facebook > Friend finder: the people the extension read are scored by the AI, and
        // steps it never reported on are given back (the Facebook steps themselves go through
        // the Sharer extension's own queue, StudioGroupShares::next).
        $schedule->command('studio:fb-friends')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
        // Facebook > Marketplace manager: buyer messages read by the Sharer extension go through
        // the inbox flows (AI replies, decisions, follow-ups), and steps never reported are given back.
        $schedule->command('fb:marketplace')->everyMinute()->withoutOverlapping(10)->runInBackground();
        // 2026-12-29: Facebook > Comments manager: the AI writes the replies to approve, reads the page's words, plans the day's pace
        $schedule->command('fb:comments')->everyMinute()->withoutOverlapping(10)->runInBackground();
        // Veterinary Dentistry: the support mailbox read, tickets, the AI's drafts (App\Modules\VetDentistry\Services\VdWork)
        $schedule->command('vd:run')->everyMinute()->withoutOverlapping(10)->runInBackground();
        // CRM (2027-01-02): Lead Finder's live emails (replied, opened, not bounced) come into the CRM,
        // tagged by company and as a Lead (App\Modules\Crm\Services\CrmCollector)
        $schedule->command('crm:collect')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
        // Email flows (TouristGuide.ph, Salpakan Generals): new people go into the switched-on flows
        // and the emails that are due go out (App\Services\MailFlows\MailFlowEngine).
        $schedule->command('mailflows:run')->everyMinute()->withoutOverlapping(10)->runInBackground();
        // Meetly: unpaid checkouts expire after 72 h, PayPal orders are followed up,
        // and events Meetly did not take are sent again (1 min, 5 min, 30 min, 2 h, 12 h).
        $schedule->command('meetly:run')->everyMinute()->withoutOverlapping(10);
        // Sales & Orders: every business's sales that changed are read into the one ledger
        // (App\Services\Sales\SalesLedger); LemonJuice's and the web games' payments also as they change.
        $schedule->command('sales:sync')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();
        // SEO Manager: queued checks (Check now, daily) run here, two at most a minute, and
        // Ubersuggest jobs the helper extension never finished are closed. seo:daily queues
        // the morning check of every site whose owner has "Check every day" on.
        $schedule->command('seo:work')->everyMinute()->withoutOverlapping(30)->runInBackground();
        $schedule->command('seo:daily')->dailyAt('05:30')->withoutOverlapping(120)->runInBackground();
        $schedule->command('seo:grow')->everyMinute()->withoutOverlapping(60)->runInBackground(); // content growth: the weekly keyword research and articles, a step a minute
        $schedule->command('seo:bh-prune')->dailyAt('03:40')->withoutOverlapping(60)->runInBackground(); // visitor behaviour: clicks 120 days, the rest 400
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
