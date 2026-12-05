<?php

namespace Tests\Unit;

use App\Core\Exceptions\TenantContextMissingException;
use App\Core\Tenancy\TenantContext;
use App\Core\Traits\BelongsToSociety;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TenantScopedDummy extends Model
{
    use BelongsToSociety;

    protected $table = 'tenant_scoped_dummies';

    protected $fillable = ['society_id', 'title'];
}

class TenantContextAndScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tenant_scoped_dummies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('society_id');
            $table->string('title');
            $table->timestamps();
        });
    }

    public function test_fails_closed_when_querying_without_tenant_context(): void
    {
        app(TenantContext::class)->clear();

        $this->expectException(TenantContextMissingException::class);
        TenantScopedDummy::query()->get();
    }

    public function test_isolates_records_strictly_by_active_society(): void
    {
        $ctx = app(TenantContext::class);

        $ctx->set(10);
        TenantScopedDummy::create(['title' => 'Society 10 Item']);

        $ctx->set(20);
        TenantScopedDummy::create(['title' => 'Society 20 Item']);

        $ctx->set(10);
        $soc10Items = TenantScopedDummy::query()->pluck('title')->all();
        $this->assertSame(['Society 10 Item'], $soc10Items);

        $ctx->set(20);
        $soc20Items = TenantScopedDummy::query()->pluck('title')->all();
        $this->assertSame(['Society 20 Item'], $soc20Items);
    }
}
