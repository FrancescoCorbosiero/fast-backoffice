<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\LogDomainRenewalTool;
use App\Modules\Assistant\Mcp\Tools\RegisterClientTool;
use App\Modules\Assistant\Mcp\Tools\UpdateDomainTool;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Cash\Models\Account;
use App\Modules\Cash\Models\Movement;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Domains\Enums\DomainStatus;
use App\Modules\Domains\Jobs\LogDueDomainRenewals;
use App\Modules\Domains\Models\Domain;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-02-09 06:15'));
    $this->account = Account::factory()->create(['opened_on' => '2027-01-01']);
    $this->contact = Contact::factory()->create();
    $this->domain = fn (array $state = []): Domain => Domain::factory()->create(['contact_id' => $this->contact->id, 'name' => 'bellavista.example', 'account_id' => $this->account->id, 'expires_on' => '2027-02-09', ...$state]);
    $this->run = fn () => app(LogDueDomainRenewals::class)->run();
});

it('logs the renewal on the day the domain expires, once, and moves the expiry', function (): void {
    $domain = ($this->domain)();
    ($this->domain)(['name' => 'domani.example', 'expires_on' => '2027-02-10']);

    expect(($this->run)()->succeeded())->toBeTrue()->and(($this->run)()->output)->toBe('Nessun rinnovo in scadenza.');

    $movement = Movement::query()->sole();
    expect($movement->amount_cents)->toBe(1_500)->and($movement->occurred_on->toDateString())->toBe('2027-02-09')
        ->and($domain->refresh()->expires_on->toDateString())->toBe('2028-02-09')
        ->and(AuditEntry::query()->where('action', 'domains.domain.renewed')->sole()->details)->toMatchArray(['automatic' => true, 'expires_on' => '2028-02-09']);
});

it('logs nothing without a cost, without auto-renew or for a domain that is gone', function (array $state): void {
    $domain = ($this->domain)($state);

    expect(($this->run)()->succeeded())->toBeTrue()->and(Movement::query()->count())->toBe(0)
        ->and($domain->refresh()->expires_on->toDateString())->toBe('2027-02-09');
})->with([[['renewal_cost_cents' => null]], [['renewal_cost_cents' => 0]], [['auto_renew' => false]], [['status' => DomainStatus::Released]]]);

it('reports what looks wrong, leaves it as it is and goes on', function (array $state, string $problem): void {
    $domain = ($this->domain)($state);
    $expiry = $domain->expires_on->toDateString();
    ($this->domain)(['name' => 'buono.example', 'renewal_cost_cents' => 900]);

    $result = ($this->run)();

    expect($result->succeeded())->toBeFalse()->and($result->output)->toContain($problem, 'buono.example')
        ->and(Movement::query()->sole()->amount_cents)->toBe(900)
        ->and($domain->refresh()->expires_on->toDateString())->toBe($expiry);
})->with([
    'no account' => [['account_id' => null], 'manca il conto'],
    'expiry never kept up to date' => [['expires_on' => '2027-01-08'], 'troppo vecchia'],
]);

it('catches up after a few days without the scheduler', function (): void {
    ($this->domain)(['expires_on' => '2027-01-31']);

    expect(($this->run)()->succeeded())->toBeTrue()->and(Movement::query()->sole()->occurred_on->toDateString())->toBe('2027-01-31');
});

it('does not count twice a renewal recorded by hand when the registrar charged it', function (): void {
    $domain = ($this->domain)();
    $other = Account::factory()->create(['opened_on' => '2027-01-01']);
    Movement::factory()->for($other)->out(1_500, '2027-01-20')->create(['description' => 'Spaceship Bellavista.example']);
    Movement::factory()->for($other)->out(1_500, '2027-01-21')->create(['description' => 'Cena']);

    expect(($this->run)()->output)->toContain('già una spesa simile il 20/01/2027')
        ->and($domain->refresh()->expires_on->toDateString())->toBe('2027-02-09');

    $pay = ['domain_id' => $domain->id, 'expired_on' => '2027-02-09', 'action' => 'pay'];
    claude(LogDomainRenewalTool::class, $pay)->assertHasErrors(['update_domain']);
    expect(claudeReads(LogDomainRenewalTool::class, $pay + ['confirm_repeated' => true])['domain']['expires_on'])->toBe('2028-02-09');
});

it('corrects a logged renewal, and takes back one that did not happen for good', function (): void {
    $domain = ($this->domain)();
    ($this->run)();
    $february = ['domain_id' => $domain->id, 'expired_on' => '2027-02-09'];

    $corrected = claudeReads(LogDomainRenewalTool::class, $february + ['action' => 'correct', 'amount' => '18,30', 'paid_on' => '2027-02-08']);
    expect($corrected['expense'])->toMatchArray(['amount' => '18.30 EUR', 'occurred_on' => '2027-02-08'])
        ->and($corrected['domain'])->toMatchArray(['expires_on' => '2028-02-09', 'renewal_cost' => '15.00 EUR', 'renewal_logs_itself' => true]);

    $undone = claudeReads(LogDomainRenewalTool::class, $february + ['action' => 'undo']);
    expect($undone['domain'])->toMatchArray(['expires_on' => '2027-02-09', 'auto_renew' => false, 'renewal_logs_itself' => false]);
    ($this->run)();
    expect(Movement::query()->count())->toBe(0);
    claude(LogDomainRenewalTool::class, $february + ['action' => 'undo'])->assertHasErrors(['non ha rinnovi']);
});

it('pays ahead of time only the expiry it is told, and undoes only the latest', function (): void {
    $domain = ($this->domain)(['expires_on' => '2027-03-01', 'account_id' => null, 'renewal_cost_cents' => null]);
    $march = ['domain_id' => $domain->id, 'expired_on' => '2027-03-01', 'action' => 'pay', 'account_id' => $this->account->id, 'amount' => '11'];

    claude(LogDomainRenewalTool::class, $march)->assertHasErrors(['data futura']);
    claude(LogDomainRenewalTool::class, $march + ['paid_on' => '2027-02-05'])->assertOk();
    claude(LogDomainRenewalTool::class, $march + ['paid_on' => '2027-02-05'])->assertHasErrors(['2028-03-01']);
    claude(LogDomainRenewalTool::class, ['expired_on' => '2028-03-01', 'paid_on' => '2027-02-06'] + $march)->assertOk();
    claude(LogDomainRenewalTool::class, ['action' => 'undo'] + $march)->assertHasErrors(['2028-03-01']);

    expect(Movement::query()->count())->toBe(2)->and($domain->refresh()->expires_on->toDateString())->toBe('2029-03-01');
});

it('wants auto-renew confirmed before a first cost starts logging money', function (): void {
    $domain = ($this->domain)(['renewal_cost_cents' => null]);
    $cost = ['domain_id' => $domain->id, 'renewal_cost' => '12,50'];

    claude(UpdateDomainTool::class, $cost)->assertHasErrors(['auto_renew']);
    expect(claudeReads(UpdateDomainTool::class, $cost + ['auto_renew' => true])['domain']['renewal_logs_itself'])->toBeTrue();
    claude(UpdateDomainTool::class, ['renewal_cost' => '13'] + $cost)->assertOk();

    $new = ['name' => 'nuovo.example', 'expires_on' => '2027-09-01', 'renewal_cost' => '10', 'account_id' => $this->account->id];
    claude(RegisterClientTool::class, ['contact_id' => $this->contact->id, 'domain' => $new])->assertHasErrors(['auto_renew']);
    claude(RegisterClientTool::class, ['contact_id' => $this->contact->id, 'domain' => ['account_id' => 999, 'auto_renew' => true] + $new])->assertHasErrors(['conto non esiste']);
    expect(claudeReads(RegisterClientTool::class, ['contact_id' => $this->contact->id, 'domain' => $new + ['auto_renew' => true]])['domain']['renewal_logs_itself'])->toBeTrue();
});
