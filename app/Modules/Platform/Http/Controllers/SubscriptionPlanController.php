<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Services\AuditLogger;
use App\Core\Support\ApiResponse;
use App\Core\Support\Money;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionPlanController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(): JsonResponse
    {
        $plans = SubscriptionPlan::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (SubscriptionPlan $plan) => $this->transform($plan));

        return ApiResponse::success(['plans' => $plans]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['required', 'string', 'max:40', 'alpha_dash', Rule::unique('subscription_plans', 'slug')],
            'description' => ['nullable', 'string', 'max:500'],
            'monthly_price_rupees' => ['required', 'numeric', 'min:0'],
            'yearly_price_rupees' => ['required', 'numeric', 'min:0'],
            'trial_days' => ['required', 'integer', 'min:0', 'max:365'],
            'max_flats' => ['nullable', 'integer', 'min:1'],
            'max_users' => ['nullable', 'integer', 'min:1'],
            'max_storage_mb' => ['required', 'integer', 'min:50'],
            'modules' => ['required', 'array', 'min:1'],
            'modules.*' => ['string', 'max:60'],
            'feature_limits' => ['nullable', 'array'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer', 'min:0'],
        ]);

        $plan = SubscriptionPlan::create([
            'name' => $validated['name'],
            'slug' => strtolower($validated['slug']),
            'description' => $validated['description'] ?? null,
            'monthly_price_paise' => Money::toPaise((string) $validated['monthly_price_rupees']),
            'yearly_price_paise' => Money::toPaise((string) $validated['yearly_price_rupees']),
            'trial_days' => $validated['trial_days'],
            'max_flats' => $validated['max_flats'] ?? null,
            'max_users' => $validated['max_users'] ?? null,
            'max_storage_mb' => $validated['max_storage_mb'],
            'modules' => array_values(array_unique($validated['modules'])),
            'feature_limits' => $validated['feature_limits'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'sort_order' => $validated['sort_order'] ?? 10,
        ]);

        $this->auditLogger->log(
            action: 'plan.created',
            module: 'plans',
            userId: $request->user()?->id,
            recordType: SubscriptionPlan::class,
            recordId: $plan->id,
            newValues: $plan->toArray(),
            request: $request
        );

        return ApiResponse::created($this->transform($plan), 'Subscription plan created.');
    }

    public function show(SubscriptionPlan $plan): JsonResponse
    {
        return ApiResponse::success(['plan' => $this->transform($plan)]);
    }

    public function update(Request $request, SubscriptionPlan $plan): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:500'],
            'monthly_price_rupees' => ['sometimes', 'numeric', 'min:0'],
            'yearly_price_rupees' => ['sometimes', 'numeric', 'min:0'],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'max_flats' => ['nullable', 'integer', 'min:1'],
            'max_users' => ['nullable', 'integer', 'min:1'],
            'max_storage_mb' => ['sometimes', 'integer', 'min:50'],
            'modules' => ['sometimes', 'array', 'min:1'],
            'modules.*' => ['string', 'max:60'],
            'feature_limits' => ['nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        $oldValues = $plan->toArray();
        $payload = $validated;

        if (array_key_exists('monthly_price_rupees', $payload)) {
            $payload['monthly_price_paise'] = Money::toPaise((string) $payload['monthly_price_rupees']);
            unset($payload['monthly_price_rupees']);
        }
        if (array_key_exists('yearly_price_rupees', $payload)) {
            $payload['yearly_price_paise'] = Money::toPaise((string) $payload['yearly_price_rupees']);
            unset($payload['yearly_price_rupees']);
        }

        $plan->update($payload);

        $this->auditLogger->log(
            action: 'plan.updated',
            module: 'plans',
            userId: $request->user()?->id,
            recordType: SubscriptionPlan::class,
            recordId: $plan->id,
            oldValues: $oldValues,
            newValues: $plan->fresh()->toArray(),
            request: $request
        );

        return ApiResponse::success(['plan' => $this->transform($plan->fresh())], 'Subscription plan updated.');
    }

    private function transform(SubscriptionPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'slug' => $plan->slug,
            'description' => $plan->description,
            'monthly_price_paise' => $plan->monthly_price_paise,
            'yearly_price_paise' => $plan->yearly_price_paise,
            'monthly_price_formatted' => Money::formatInr($plan->monthly_price_paise),
            'yearly_price_formatted' => Money::formatInr($plan->yearly_price_paise),
            'trial_days' => $plan->trial_days,
            'max_flats' => $plan->max_flats,
            'max_users' => $plan->max_users,
            'max_storage_mb' => $plan->max_storage_mb,
            'modules' => $plan->modules ?? [],
            'feature_limits' => $plan->feature_limits ?? [],
            'is_active' => $plan->is_active,
            'sort_order' => $plan->sort_order,
        ];
    }
}
