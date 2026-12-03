<?php

namespace App\Console\Commands;

use App\Models\FinancialAccount;
use App\Models\User;
use App\Services\ContributionMetrics;
use App\Services\FinancialAccountContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class FinancialContributionSummaryCommand extends Command
{
    protected $signature = 'finance:contributions {account} {actor} {month}';

    protected $description = 'Consulta indicadores mensais de contribuições para uma conta e um participante';

    public function handle(ContributionMetrics $metrics): int
    {
        $accountId = $this->argument('account');
        $actorId = $this->argument('actor');
        $month = $this->argument('month');
        if (! Str::isUuid($accountId) || ! Str::isUuid($actorId) || ! preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $month)) {
            $this->error('Informe UUIDs da conta e do participante e uma competência no formato AAAA-MM.');

            return self::INVALID;
        }

        $account = FinancialAccount::query()->find($accountId);
        $actor = User::query()->find($actorId);
        if (! $account || ! $actor) {
            $this->error('Conta ou participação indisponível.');

            return self::FAILURE;
        }

        try {
            $summary = $metrics->forMonth(new FinancialAccountContext($actor, $account), Carbon::parse($month.'-01'));
        } catch (AuthorizationException) {
            $this->error('Conta ou participação indisponível.');

            return self::FAILURE;
        }

        $this->line(json_encode(collect($summary)->except('calculations')->all(), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
