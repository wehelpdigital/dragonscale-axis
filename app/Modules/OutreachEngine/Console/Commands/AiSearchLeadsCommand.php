<?php

namespace App\Modules\OutreachEngine\Console\Commands;

use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Services\AiContactSearchService;
use App\Modules\OutreachEngine\Services\LeadEnrichmentService;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Services\SpendGuard;
use App\Modules\OutreachEngine\Support\OutreachException;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Researches leads with AI: works the queue of leads to look up online.
 *
 * With AI research on (Settings > Spending), every lead whose free pass (its own
 * website) found no email joins the queue by itself; "Enrich pending" queues leads
 * straight away, free pass included. Each queued lead gets the free steps first
 * (unless they already ran), then the AI web search. One lead takes 15-60 seconds, so the scheduler
 * runs two of these side by side every minute (--worker=1 and --worker=2), each
 * for about 50 seconds; a lead is claimed with an atomic update, so two workers
 * never take the same one.
 *
 * A worker stops for an account the moment the research budget is used up (or, when
 * it has none of its own, the month's AI limit), Claude says it is busy or the Claude
 * account has no credits left. The leads stay queued and the next minute tries again;
 * the page shows why it is waiting.
 */
class AiSearchLeadsCommand extends Command
{
    protected $signature = 'outreach:ai-search
                            {--user= : Only this usersId (default: every user with saved settings)}
                            {--limit=10 : Most leads this run may search, per user}
                            {--seconds=50 : Stop starting new leads after this many seconds}
                            {--worker=1 : Which of the parallel workers this is (only names the lock)}';

    protected $description = 'Run the queued AI web searches for lead contact details';

    /** A lead left on 'processing' this long belonged to a worker that died. */
    const STUCK_MINUTES = 10;

    public function handle(SettingsResolver $resolver)
    {
        try {
            $deadline = microtime(true) + max(5, (int) $this->option('seconds'));
            $limit = max(1, min(100, (int) $this->option('limit')));

            $this->releaseStuck();

            $userIds = $this->option('user')
                ? [(int) $this->option('user')]
                : $resolver->configuredUserIds();

            foreach ($userIds as $userId) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                $this->searchForUser($resolver, $userId, $limit, $deadline);
            }

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] outreach:ai-search failed: ' . $e->getMessage());
            $this->error('AI search run failed: ' . $e->getMessage());

            return Command::FAILURE;
        }
    }

    protected function searchForUser(SettingsResolver $resolver, int $userId, int $limit, float $deadline): void
    {
        try {
            $settings = $resolver->requireForUser($userId);
        } catch (OutreachException $e) {
            $this->warn('User #' . $userId . ': ' . $e->getMessage());

            return;
        }

        $search = new AiContactSearchService($settings);
        if (!$search->isAvailable()) {
            // Switched off (or no Claude key) after leads were queued: take them off the
            // queue as never asked, so turning AI research back on picks them up again.
            $released = OutreachLead::query()
                ->active()
                ->forUser($userId)
                ->where('aiSearchStatus', OutreachLead::AI_SEARCH_QUEUED)
                ->update(['aiSearchStatus' => null, 'aiSearchNote' => null]);
            if ($released > 0) {
                $this->warn('User #' . $userId . ': ' . $search->unavailableReason());
            }

            return;
        }

        $this->queueUnresearched($userId);

        $guard = new SpendGuard($settings);
        $service = new LeadEnrichmentService($settings);
        $done = 0;

        while ($done < $limit && microtime(true) < $deadline) {
            if ($guard->researchBlocked()) {
                $this->warn('User #' . $userId . ': ' . $guard->reason(SpendGuard::RESEARCH));

                return;
            }

            $lead = $this->claimNext($userId);
            if ($lead === null) {
                return;
            }

            $result = $service->enrich($lead, true);
            $done++;

            $this->line('  Lead #' . $lead->id . ' ' . $lead->businessName . ': '
                . ($result['email'] ?? null ? $result['email'] : ($result['error'] ?? 'nothing found')));

            if (!empty($result['paused'])) {
                // The limit, or Claude busy: the lead is back in the queue; try next minute.
                return;
            }
        }
    }

    /**
     * Queue every lead the free pass finished without an email and the AI has not
     * looked at yet. Pending leads are left to the free pass (outreach:enrich-leads)
     * first: it costs nothing and finds the email whenever the website shows one.
     * Leads taken off with "Stop" ('stopped') are not queued again.
     */
    protected function queueUnresearched(int $userId): void
    {
        $queued = OutreachLead::query()
            ->active()
            ->forUser($userId)
            ->whereNull('aiSearchStatus')
            ->whereIn('enrichmentStatus', [OutreachLead::ENRICHMENT_FAILED, OutreachLead::ENRICHMENT_SKIPPED])
            ->where(function ($inner) {
                $inner->whereNull('email')->orWhere('email', '');
            })
            ->update(['aiSearchStatus' => OutreachLead::AI_SEARCH_QUEUED, 'aiSearchNote' => null]);

        if ($queued > 0) {
            $this->line('User #' . $userId . ': queued ' . $queued . ' lead(s) for AI research.');
        }
    }

    /**
     * Take the oldest queued lead, or null when the queue is empty.
     */
    protected function claimNext(int $userId): ?OutreachLead
    {
        for ($try = 0; $try < 5; $try++) {
            $lead = OutreachLead::query()
                ->active()
                ->forUser($userId)
                ->where('aiSearchStatus', OutreachLead::AI_SEARCH_QUEUED)
                // The regular enrichment cron may be reading this lead's website right now.
                ->where('enrichmentStatus', '!=', OutreachLead::ENRICHMENT_PROCESSING)
                ->orderBy('id')
                ->first();

            if ($lead === null) {
                return null;
            }

            $claimed = OutreachLead::query()
                ->where('id', $lead->id)
                ->where('aiSearchStatus', OutreachLead::AI_SEARCH_QUEUED)
                ->update([
                    'aiSearchStatus' => OutreachLead::AI_SEARCH_PROCESSING,
                    'updated_at' => Carbon::now('Asia/Manila'),
                ]);

            if ($claimed === 1) {
                return $lead->fresh();
            }
        }

        return null;
    }

    /**
     * Put leads a dead worker left on 'processing' back in the queue.
     */
    protected function releaseStuck(): void
    {
        OutreachLead::query()
            ->where('aiSearchStatus', OutreachLead::AI_SEARCH_PROCESSING)
            ->where('updated_at', '<', Carbon::now('Asia/Manila')->subMinutes(self::STUCK_MINUTES))
            ->update(['aiSearchStatus' => OutreachLead::AI_SEARCH_QUEUED]);
    }
}
