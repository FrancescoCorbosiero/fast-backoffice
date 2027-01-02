<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Money\Money;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Cash\Data\MovementData;
use App\Modules\Cash\Queries\Accounts;
use App\Modules\Domains\Actions\CorrectDomainRenewal;
use App\Modules\Domains\Actions\LogDomainRenewal;
use App\Modules\Domains\Actions\UndoDomainRenewal;
use App\Modules\Domains\Data\DomainData;
use App\Modules\Domains\Enums\DomainStatus;
use App\Modules\Domains\Queries\Domains;
use App\Modules\Domains\Queries\RenewalsRecordedByHand;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class LogDomainRenewalTool extends Tool
{
    protected string $name = 'log_domain_renewal';

    protected string $title = 'Corregge o registra il rinnovo di un dominio';

    protected string $description = 'Ciò che è andato diversamente dal previsto nel rinnovo di un dominio. Di norma, con rinnovo automatico, costo e conto, si registra da solo alla scadenza: non chiedere conferma al titolare. action: correct cambia importo, giorno o conto di un rinnovo già registrato; undo annulla l\'ultimo rinnovo se il dominio non è stato rinnovato, riporta indietro la scadenza e spegne il rinnovo automatico; pay registra la spesa e sposta la scadenza, per un rinnovo pagato in anticipo o non automatico.';

    public function __construct(
        private readonly LogDomainRenewal $log,
        private readonly CorrectDomainRenewal $correct,
        private readonly UndoDomainRenewal $undo,
        private readonly RenewalsRecordedByHand $recorded,
        private readonly Domains $domains,
        private readonly Accounts $accounts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'domain_id' => $schema->integer()->description('Id del dominio, da contact_overview.')->required(),
            'expired_on' => $schema->string()->description('La scadenza a cui si riferisce il rinnovo, YYYY-MM-DD. Con pay è expires_on del dominio; con correct e undo quella che aveva prima del rinnovo.')->required(),
            'action' => $schema->string()->enum(['pay', 'correct', 'undo'])->required(),
            'paid_on' => $schema->string()->description('Giorno in cui è uscito il denaro, YYYY-MM-DD. Con pay, il giorno della scadenza se assente.'),
            'amount' => $schema->string()->description('Solo se questa volta l\'importo è diverso, in euro. Se è cambiato per sempre, correggi anche renewal_cost con update_domain.'),
            'account_id' => $schema->integer()->description('Solo se è uscito da un conto diverso dal solito, o se il dominio non ne ha uno.'),
            'confirm_repeated' => $schema->boolean()->description('Solo se il titolare conferma che non è la spesa simile già registrata.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'domain_id' => ['required', 'integer'],
            'expired_on' => ['required', Rules::DATE],
            'action' => ['required', 'in:pay,correct,undo'],
            'paid_on' => ['nullable', Rules::DATE],
            'amount' => ['nullable', 'string', Rules::AMOUNT],
            'account_id' => ['nullable', 'integer'],
            'confirm_repeated' => ['nullable', 'boolean'],
        ], Rules::MESSAGES);

        $domain = $this->domains->find(Shape::int($input, 'domain_id'))
            ?? throw ValidationException::withMessages(['domain_id' => 'Questo dominio non esiste.']);
        $expiredOn = CarbonImmutable::parse(Shape::string($input, 'expired_on'))->startOfDay();
        $action = Shape::string($input, 'action');

        if ($action === 'undo') {
            return $this->answer($action, $this->undo->undo($domain->id, $expiredOn));
        }

        $paidOn = isset($input['paid_on']) ? CarbonImmutable::parse(Shape::string($input, 'paid_on'))->startOfDay() : null;
        $amount = isset($input['amount']) ? Money::fromDecimal(Shape::string($input, 'amount'), $domain->renewalCost->currency ?? 'EUR') : null;
        $accountId = Shape::int($input, 'account_id') ?: null;
        if (($paidOn ?? ($action === 'pay' ? $expiredOn : null))?->greaterThan(Date::today()) === true) {
            throw ValidationException::withMessages(['paid_on' => 'Un pagamento non può avere una data futura: se è già uscito prima della scadenza, indica paid_on.']);
        }

        if ($action === 'correct') {
            if ($paidOn === null && $amount === null && $accountId === null) {
                throw ValidationException::withMessages(['amount' => 'Indica che cosa correggere: amount, paid_on o account_id.']);
            }

            return $this->answer($action, $domain, $this->correct->correct($domain->id, $expiredOn, $amount, $paidOn, $accountId));
        }

        if ($domain->status !== DomainStatus::Active) {
            throw ValidationException::withMessages(['domain_id' => 'Questo dominio non è più attivo.']);
        }
        if (! Shape::bool($input, 'confirm_repeated')) {
            $this->refuseRepeated($domain, $amount ?? $domain->renewalCost, $accountId ?? $domain->accountId);
        }

        return $this->answer($action, $domain, $this->log->log($domain->id, $paidOn, $accountId, $amount, $expiredOn));
    }

    private function refuseRepeated(DomainData $domain, ?Money $amount, ?int $accountId): void
    {
        $other = $amount === null || $accountId === null ? null : $this->recorded->find($domain, $amount, $accountId, Date::today());

        if ($other !== null) {
            throw ValidationException::withMessages(['amount' => "C'è già una spesa simile: «{$other->description}» del {$other->occurredOn->toDateString()} (id {$other->id}). Se è questo rinnovo, sposta solo la scadenza con update_domain; se è un'altra, conferma con confirm_repeated."]);
        }
    }

    private function answer(string $action, DomainData $domain, ?MovementData $movement = null): ResponseFactory
    {
        $account = $movement === null ? null : $this->accounts->find($movement->accountId);

        return Response::structured([
            'action' => $action,
            'expense' => $movement === null ? null : Present::movement($movement, $account?->name, null),
            'account_balance' => $account === null ? null : Present::money($account->balance),
            'domain' => Present::domain($this->domains->find($domain->id) ?? $domain),
        ]);
    }
}
