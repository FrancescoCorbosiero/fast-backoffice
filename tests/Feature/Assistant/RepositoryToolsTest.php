<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\ActivityLogTool;
use App\Modules\Assistant\Mcp\Tools\ContactOverviewTool;
use App\Modules\Assistant\Mcp\Tools\RegisterClientTool;
use App\Modules\Assistant\Mcp\Tools\SaveRepositoryTool;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Pipeline\Models\WebsitePipeline;
use App\Modules\Repositories\Enums\RepositoryProvider;
use App\Modules\Repositories\Models\Repository;
use App\Modules\Websites\Models\Website;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Invoicing\Studio;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-05-20 10:00'));
    Studio::configure();
    $this->client = Studio::client();
    $this->website = Website::factory()->create(['contact_id' => $this->client->id]);
});

it('links a repository to a website, with its client and a name from the address', function (): void {
    Queue::fake();
    $created = claudeReads(SaveRepositoryTool::class, ['url' => 'git@github.com:studio/bellavista.git', 'website_id' => $this->website->id]);

    expect($created['created'])->toBeTrue()
        ->and($created['repository'])->toMatchArray(['name' => 'bellavista', 'provider' => 'GitHub', 'default_branch' => 'main', 'contact_id' => $this->client->id, 'website_id' => $this->website->id])
        ->and($created['repository']['url'])->toEndWith('/admin/repositories')
        ->and(claudeReads(ContactOverviewTool::class, ['contact_id' => $this->client->id])['repositories'][0]['address'])->toBe('git@github.com:studio/bellavista.git')
        ->and(array_column(claudeReads(ActivityLogTool::class, ['from' => '2026-05-01', 'to' => '2026-05-31', 'contact_id' => $this->client->id])['entries'], 'action'))->toContain('repositories.repository.created');

    // The link is a record: it starts nothing of the pipeline, which is off.
    expect(WebsitePipeline::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('shows a repository linked in the panel to the website alone', function (): void {
    Repository::factory()->create(['name' => 'solo-sito', 'website_id' => $this->website->id]);
    Repository::factory()->create(['name' => 'di-nessuno']);

    expect(array_column(claudeReads(ContactOverviewTool::class, ['contact_id' => $this->client->id])['repositories'], 'name'))->toBe(['solo-sito']);
});

it('corrects a repository without touching the rest', function (): void {
    $repository = Repository::factory()->create(['name' => 'sito', 'url' => 'https://git.studio.test/sito', 'provider' => RepositoryProvider::GitLab, 'notes' => 'Tema']);

    $edited = claudeReads(SaveRepositoryTool::class, ['repository_id' => $repository->id, 'website_id' => $this->website->id, 'default_branch' => 'develop', 'name' => '']);
    expect($edited['changes'])->toBe([
        ['field' => 'contact_id', 'before' => null, 'after' => (string) $this->client->id],
        ['field' => 'website_id', 'before' => null, 'after' => (string) $this->website->id],
        ['field' => 'default_branch', 'before' => 'main', 'after' => 'develop'],
    ])->and($repository->refresh()->provider)->toBe(RepositoryProvider::GitLab)
        ->and($repository->name)->toBe('sito')->and($repository->notes)->toBe('Tema')
        ->and(AuditEntry::query()->where('action', 'repositories.repository.updated')->count())->toBe(1);

    claude(SaveRepositoryTool::class, ['repository_id' => $repository->id, 'website_id' => 0, 'contact_id' => 0, 'notes' => ''])->assertOk();
    expect($repository->refresh()->website_id)->toBeNull()->and($repository->contact_id)->toBeNull()->and($repository->notes)->toBeNull();
});

it('refuses a repository that would be wrong or double', function (array $arguments, string $message): void {
    Repository::factory()->create(['name' => 'sito', 'url' => 'https://github.com/studio/sito']);

    claude(SaveRepositoryTool::class, $arguments)->assertHasErrors([$message]);
    expect(Repository::query()->count())->toBe(1);
})->with([
    'no address' => [['name' => 'x'], 'serve quando si crea'],
    'not an address' => [['url' => 'github.com/studio/x'], 'indirizzo del repository'],
    'same repository over SSH' => [['url' => 'git@github.com:Studio/sito.git'], 'già registrato: sito (id'],
    'unknown website' => [['url' => 'https://github.com/studio/x', 'website_id' => 999_999], 'Questo sito non esiste'],
    'unknown id' => [['repository_id' => 999_999], 'Questo repository non esiste'],
]);

it('never links a client to another client\'s website', function (): void {
    $other = Contact::factory()->create();
    claude(SaveRepositoryTool::class, ['url' => 'https://github.com/studio/x', 'website_id' => $this->website->id, 'contact_id' => $other->id])->assertHasErrors(['altro cliente']);

    expect(Repository::query()->count())->toBe(0);
});

it('registers a client with hosting and repository in the same step, or nothing', function (): void {
    $account = Studio::account();
    $arguments = [
        'contact' => ['kind' => 'company', 'business_name' => 'Fioreria Prova Srl'],
        'website' => ['url' => 'https://fioreria.test', 'hosting_provider' => 'Contabo', 'hosting_cost' => '60', 'hosting_renews_on' => '2027-01-10', 'hosting_frequency' => 'yearly', 'hosting_account_id' => $account->id],
        'repository' => ['url' => 'https://github.com/studio/fioreria'],
    ];

    $data = claudeReads(RegisterClientTool::class, $arguments);
    $website = Website::query()->where('host', 'fioreria.test')->sole();
    expect($data['repository'])->toMatchArray(['name' => 'fioreria', 'contact_id' => $data['contact']['id'], 'website_id' => $website->id])
        ->and($website->hosting_cost_cents)->toBe(6000)->and($website->hosting_account_id)->toBe($account->id);

    $contacts = Contact::query()->count();
    claude(RegisterClientTool::class, ['contact' => ['kind' => 'company', 'business_name' => 'Altra Srl'], 'repository' => ['url' => 'https://github.com/studio/fioreria.git']])->assertHasErrors(['già registrato']);
    expect(Contact::query()->count())->toBe($contacts);
});
