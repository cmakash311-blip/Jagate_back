<?php

namespace App\Modules\Platform\Services;

use App\Core\Services\FileStorageService;
use App\Modules\Platform\Models\Society;
use App\Modules\Platform\Models\SocietyModule;
use App\Modules\Platform\Models\Subscription;

class SubscriptionLimitService
{
    public function __construct(
        private readonly FileStorageService $fileStorage,
    ) {}

    public function getActiveSubscription(Society $society): ?Subscription
    {
        return $society->subscriptions()
            ->with('plan')
            ->latest('id')
            ->first();
    }

    public function isSocietyOperational(Society $society): bool
    {
        if (! $society->is_active || in_array($society->status, ['inactive', 'suspended'], true)) {
            return false;
        }

        $subscription = $this->getActiveSubscription($society);
        if ($subscription === null) {
            return false;
        }

        return $subscription->isCurrentlyUsable();
    }

    public function isModuleEnabled(Society $society, string $moduleKey): bool
    {
        if (! $this->isSocietyOperational($society)) {
            return false;
        }

        $override = SocietyModule::query()
            ->where('society_id', $society->id)
            ->where('module_key', $moduleKey)
            ->first();

        if ($override !== null) {
            return $override->is_enabled;
        }

        $subscription = $this->getActiveSubscription($society);
        $planModules = $subscription?->plan?->modules ?? [];

        return in_array($moduleKey, $planModules, true);
    }

    public function canAddFlats(Society $society, int $currentFlatCount, int $adding = 1): bool
    {
        $subscription = $this->getActiveSubscription($society);
        if ($subscription === null || ! $subscription->isCurrentlyUsable()) {
            return false;
        }

        $maxFlats = $subscription->plan?->max_flats;
        if ($maxFlats === null) {
            return true;
        }

        return ($currentFlatCount + $adding) <= $maxFlats;
    }

    public function canAddUsers(Society $society, int $currentUserCount, int $adding = 1): bool
    {
        $subscription = $this->getActiveSubscription($society);
        if ($subscription === null || ! $subscription->isCurrentlyUsable()) {
            return false;
        }

        $maxUsers = $subscription->plan?->max_users;
        if ($maxUsers === null) {
            return true;
        }

        return ($currentUserCount + $adding) <= $maxUsers;
    }

    public function canStoreBytes(Society $society, int $additionalBytes): bool
    {
        $subscription = $this->getActiveSubscription($society);
        if ($subscription === null || ! $subscription->isCurrentlyUsable()) {
            return false;
        }

        $maxMb = $subscription->plan?->max_storage_mb;
        if ($maxMb === null) {
            return true;
        }

        $maxBytes = $maxMb * 1024 * 1024;
        $usedBytes = $this->fileStorage->getSocietyStorageBytes($society->id);

        return ($usedBytes + $additionalBytes) <= $maxBytes;
    }
}
