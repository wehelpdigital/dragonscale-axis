<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachBatch;
use App\Modules\OutreachEngine\Models\OutreachBatchCompany;
use App\Modules\OutreachEngine\Models\OutreachCompany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Tags searches (batches) with companies: by each company's auto-tag rule when a search
 * is made (every new search, or searches whose business type has one of its words), by
 * hand on the Batch Search page, or for past searches from Settings > Companies.
 * A search can belong to several companies (resorts: John Tugare and TouristGuide.ph).
 */
class CompanyTagger
{
    public static function autoTag(OutreachBatch $batch): int
    {
        try {
            if (!OutreachCompany::tableExists()) {
                return 0;
            }

            $tagged = 0;

            foreach (OutreachCompany::query()->active()->forUser((int) $batch->usersId)->get() as $company) {
                if ($company->matchesSearch((string) $batch->businessType, (string) $batch->name)) {
                    $tagged += self::tag((int) $batch->usersId, (string) $batch->batchId, (int) $company->id, OutreachBatchCompany::SOURCE_AUTO) ? 1 : 0;
                }
            }

            return $tagged;
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Auto-tagging search ' . $batch->batchId . ' skipped: ' . $e->getMessage());

            return 0;
        }
    }

    /** Tag every past search the company's rule matches. */
    public static function applyToPast(OutreachCompany $company): int
    {
        $tagged = 0;

        OutreachBatch::query()->active()->forUser((int) $company->usersId)->orderBy('id')
            ->chunk(200, function ($batches) use ($company, &$tagged) {
                foreach ($batches as $batch) {
                    if ($company->matchesSearch((string) $batch->businessType, (string) $batch->name)
                        && self::tag((int) $company->usersId, (string) $batch->batchId, (int) $company->id, OutreachBatchCompany::SOURCE_AUTO)) {
                        $tagged++;
                    }
                }
            });

        return $tagged;
    }

    /** @return bool true when the tag is new */
    public static function tag(int $userId, string $batchId, int $companyId, string $source): bool
    {
        $exists = OutreachBatchCompany::query()->where('batchId', $batchId)->where('companyId', $companyId)->exists();

        if ($exists) {
            return false;
        }

        try {
            OutreachBatchCompany::create(['usersId' => $userId, 'batchId' => $batchId, 'companyId' => $companyId, 'source' => $source]);

            return true;
        } catch (\Throwable $e) {
            return false;   // tagged at the same moment by someone else
        }
    }

    /**
     * Set a search's companies to exactly these (by hand).
     *
     * @param  int[]  $companyIds
     */
    public static function set(int $userId, string $batchId, array $companyIds): void
    {
        $companyIds = array_values(array_unique(array_map('intval', $companyIds)));

        OutreachBatchCompany::query()->forUser($userId)->where('batchId', $batchId)
            ->when(!empty($companyIds), function ($q) use ($companyIds) {
                $q->whereNotIn('companyId', $companyIds);
            })->delete();

        foreach ($companyIds as $companyId) {
            self::tag($userId, $batchId, $companyId, OutreachBatchCompany::SOURCE_MANUAL);
        }
    }

    /**
     * Company ids per search.
     *
     * @param  string[]  $batchIds
     * @return array<string, int[]>
     */
    public static function forBatches(int $userId, array $batchIds): array
    {
        if (empty($batchIds) || !OutreachCompany::tableExists()) {
            return [];
        }

        $map = [];

        foreach (OutreachBatchCompany::query()->forUser($userId)->whereIn('batchId', $batchIds)->get(['batchId', 'companyId']) as $row) {
            $map[(string) $row->batchId][] = (int) $row->companyId;
        }

        return $map;
    }

    /** The companies a lead's search is tagged with. */
    public static function forLead(int $userId, ?string $batchId): Collection
    {
        if (!$batchId || !OutreachCompany::tableExists()) {
            return collect();
        }

        $ids = OutreachBatchCompany::query()->forUser($userId)->where('batchId', $batchId)->pluck('companyId')->all();

        return empty($ids) ? collect() : OutreachCompany::query()->active()->forUser($userId)->whereIn('id', $ids)->ordered()->get();
    }
}
