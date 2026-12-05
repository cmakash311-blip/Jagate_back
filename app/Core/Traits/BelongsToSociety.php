<?php

namespace App\Core\Traits;

use App\Core\Exceptions\TenantContextMissingException;
use App\Core\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Enforces fail-closed society-wise tenant isolation on society-owned models.
 * Platform operations must explicitly call withoutGlobalScope('society') via dedicated Platform services.
 */
trait BelongsToSociety
{
    public static function bootBelongsToSociety(): void
    {
        static::addGlobalScope('society', function (Builder $builder): void {
            /** @var TenantContext $context */
            $context = app(TenantContext::class);

            if (! $context->has()) {
                throw new TenantContextMissingException(
                    'Attempted to query tenant-scoped model ['.static::class.'] without an active TenantContext.'
                );
            }

            $builder->where($builder->getModel()->getTable().'.society_id', $context->id());
        });

        static::creating(function (Model $model): void {
            /** @var TenantContext $context */
            $context = app(TenantContext::class);
            if ($model->getAttribute('society_id') === null) {
                if (! $context->has()) {
                    throw new TenantContextMissingException(
                        'Attempted to create tenant-scoped model ['.static::class.'] without society_id or active TenantContext.'
                    );
                }
                $model->setAttribute('society_id', $context->id());
            }
        });
    }
}
