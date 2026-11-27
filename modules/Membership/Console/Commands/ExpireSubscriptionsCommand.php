<?php

declare(strict_types=1);

namespace Modules\Membership\Console\Commands;

use Illuminate\Console\Command;
use Modules\Membership\Services\MembershipSubscriptionService;

/**
 * Artisan command that sweeps elapsed active membership subscriptions and marks them expired.
 */
class ExpireSubscriptionsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'membership:expire-subscriptions {--company_id= : Optional tenant company ID filter}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Mark active membership subscriptions whose duration or visit quota has elapsed as expired.';

    /**
     * Execute the console command.
     */
    public function handle(MembershipSubscriptionService $subscriptionService): int
    {
        $rawCompanyId = $this->option('company_id');
        $companyId = $rawCompanyId !== null && $rawCompanyId !== '' ? (int) $rawCompanyId : null;

        $expiredCount = $subscriptionService->expireElapsedSubscriptions($companyId);

        $this->info("Expired {$expiredCount} membership subscription(s).");

        return self::SUCCESS;
    }
}

