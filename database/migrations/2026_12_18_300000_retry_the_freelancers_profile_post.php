<?php

use App\Models\StudioPostTarget;
use App\Services\Studio\StudioPublisher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The user's "Freelancers! I built a flow that comments on LinkedIn" video failed on their own Facebook
 * profile on 2026-12-18, 7:16 PM ("Facebook was still posting after 40 seconds"), and they asked for it to
 * be put back in the queue. Pressed Retry for them, once, on that post alone: the Sharer extension
 * (1.9.1) looks for it on the profile first and posts it only when it is not there. Nothing happens when it
 * was retried, marked as posted or deleted meanwhile. The outcome is written to the log. Nothing to undo.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            if (! Schema::hasTable('studio_post_targets') || ! Schema::hasTable('studio_posts')) {
                return;
            }
            $t = StudioPostTarget::active()
                ->where('platform', 'fbprofile')
                ->where('status', 'failed')
                ->where('lastError', 'like', 'Post was pressed and Facebook was still posting%')
                ->where('scheduledAt', '>=', '2026-12-18 00:00:00')
                ->whereHas('post', fn ($q) => $q->where('delete_status', 'active')->whereNotIn('status', ['draft', 'canceled']))
                ->with('post')->orderByDesc('id')->get()
                ->first(fn (StudioPostTarget $t) => str_starts_with((string) preg_replace('/\s+/u', ' ', $t->writtenCaption()), 'Freelancers! I built a flow that comments on LinkedIn'));
            $done = $t ? StudioPublisher::retry($t) : false;
            Log::info('Freelancers profile post: ' . ($done ? 'put back in the queue (target ' . $t->id . ').' : 'nothing to retry.'));
        } catch (\Throwable $e) {
            // A deploy must never fail over one post.
            Log::warning('Freelancers profile post could not be put back in the queue: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
    }
};
