<?php

namespace App\Console\Commands;

use App\Services\Publishing\InstagramQuotaService;
use Illuminate\Console\Command;

class SyncInstagramQuota extends Command
{
    protected $signature = 'instagram:sync-quota {--triggered-by=scheduler}';

    protected $description = 'Synchronize the Instagram content publishing quota from Meta Graph API.';

    public function handle(InstagramQuotaService $quotaService): int
    {
        $triggeredBy = (string) $this->option('triggered-by');
        $this->info('Syncing Instagram publishing quota from Meta Graph API…');

        $result = $quotaService->syncFromMeta($triggeredBy);

        $this->table(
            ['Field', 'Value'],
            [
                ['Status', $result['status']],
                ['Quota Usage', $result['quota_usage'].' / '.$result['quota_total']],
                ['Quota Remaining', $result['quota_remaining']],
                ['Effective Remaining (after in-flight)', $result['effective_remaining']],
                ['Synced At', $result['synced_at'] ? $result['synced_at']->toDateTimeString() : 'N/A'],
                ['Last Error', $result['last_error'] ?? '—'],
            ]
        );

        if (in_array($result['status'], ['auth_error', 'degraded_paused', 'exhausted'], true)) {
            $this->warn('Instagram channel is currently restricted. Status: '.$result['status']);

            return self::FAILURE;
        }

        $this->info('Sync completed. Status: '.$result['status']);

        return self::SUCCESS;
    }
}
