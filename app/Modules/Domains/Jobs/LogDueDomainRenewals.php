<?php

declare(strict_types=1);

namespace App\Modules\Domains\Jobs;

use App\Modules\Domains\Actions\LogDomainRenewal;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Domains\Queries\Domains;
use App\Modules\Domains\Queries\RenewalsRecordedByHand;
use App\Modules\Scheduling\Contracts\ScheduledJob;
use App\Modules\Scheduling\Data\JobResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Every day: a domain the registrar renews by itself gets its renewal paid
 * and its expiry moved on the day it expires. Without a cost nothing is
 * logged. What looks wrong is reported and left as it is, because moving the
 * expiry of a domain that lapsed would hide it.
 */
final readonly class LogDueDomainRenewals implements ScheduledJob
{
    /**
     * Past this, the expiry was never kept up to date: nobody knows how many
     * renewals were paid, so none is made up.
     */
    private const int STALE_AFTER_DAYS = 31;

    public function __construct(
        private Domains $domains,
        private RenewalsRecordedByHand $recorded,
        private LogDomainRenewal $log,
    ) {}

    public function key(): string
    {
        return 'domains.log-renewals';
    }

    public function label(): string
    {
        return 'Rinnovi dei domini';
    }

    public function description(): string
    {
        return 'Registra in cassa i rinnovi automatici dei domini arrivati alla scadenza e ne sposta la data.';
    }

    public function defaultCron(): string
    {
        return '15 6 * * *';
    }

    public function run(): JobResult
    {
        $today = Date::today();
        $lines = [];
        $failures = 0;

        foreach ($this->domains->renewingThemselves($today) as $domain) {
            try {
                $problem = $this->problem($domain, $today);
                if ($problem !== null) {
                    $failures++;
                    $lines[] = "{$domain->name}: da controllare, {$problem}";

                    continue;
                }

                $movement = $this->log->log($domain->id, expectedExpiry: $domain->expiresOn, automatic: true);
                $lines[] = "{$movement->description}: {$movement->amount->toDecimalString()}";
            } catch (Throwable $exception) {
                $failures++;
                $lines[] = "{$domain->name}: errore, {$exception->getMessage()}";
            }
        }

        $output = $lines === [] ? 'Nessun rinnovo in scadenza.' : implode("\n", $lines);

        return $failures === 0 ? JobResult::success($output) : JobResult::failure($output);
    }

    private function problem(DomainData $domain, CarbonImmutable $today): ?string
    {
        if ($domain->accountId === null) {
            return 'manca il conto da cui si paga';
        }
        if ($domain->expiresOn->lessThan($today->subDays(self::STALE_AFTER_DAYS))) {
            return 'la scadenza del '.$domain->expiresOn->format('d/m/Y').' è troppo vecchia';
        }
        if ($domain->renewalCost === null) {
            return null;
        }

        $movement = $this->recorded->find($domain, $domain->renewalCost, $domain->accountId, $today);

        return $movement === null ? null : 'c\'è già una spesa simile il '.$movement->occurredOn->format('d/m/Y');
    }
}
