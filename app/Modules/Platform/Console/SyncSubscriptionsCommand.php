<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Services\SubscriptionService;
use Illuminate\Console\Command;

class SyncSubscriptionsCommand extends Command
{
    protected $signature = 'jagate:sync-subscriptions';

    protected $description = 'Transition expired/grace subscriptions and dispatch expiry reminders';

    public function handle(SubscriptionService $service): int
    {
        $result = $service->syncLifecycleAndSendReminders();
        $this->info(sprintf(
            'Synced subscriptions: %d grace, %d expired, %d reminders sent.',
            $result['moved_to_grace'],
            $result['moved_to_expired'],
            $result['reminders_sent']
        ));

        return self::SUCCESS;
    }
}
