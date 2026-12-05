<?php

namespace App\Core\Tenancy;

final class TenantContext
{
    private ?int $societyId = null;

    public function set(?int $societyId): void
    {
        $this->societyId = $societyId;
    }

    public function id(): ?int
    {
        return $this->societyId;
    }

    public function has(): bool
    {
        return $this->societyId !== null && $this->societyId > 0;
    }

    public function clear(): void
    {
        $this->societyId = null;
    }
}
