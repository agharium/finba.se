<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\DB;

final class FinancialWriteAudit
{
    private ?string $actor = null;

    public function actor(): ?string
    {
        return $this->actor;
    }

    public function asSystem(Closure $operation): mixed
    {
        return DB::transaction(fn () => $this->as(null, $operation));
    }

    /** Called within a transaction after the operation has been authorized. */
    public function as(?string $actor, Closure $operation): mixed
    {
        $previous = $this->actor;
        $this->actor = $actor;

        try {
            if (DB::getDriverName() === 'pgsql') {
                DB::selectOne("select set_config('finba.audit_actor', ?, true)", [$actor ?? '']);
            }

            $result = $operation();

            if (DB::getDriverName() === 'pgsql') {
                DB::selectOne("select set_config('finba.audit_actor', ?, true)", [$previous ?? '']);
            }

            return $result;
        } finally {
            // A failed PostgreSQL transaction restores SET LOCAL when it rolls back.
            $this->actor = $previous;
        }
    }
}
