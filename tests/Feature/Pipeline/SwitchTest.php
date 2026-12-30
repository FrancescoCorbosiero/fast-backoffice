<?php

declare(strict_types=1);

use App\Kernel\Reference;
use App\Modules\Assistant\Support\Present;
use App\Modules\Audit\Filament\Resources\AuditEntries\Tables\AuditEntriesTable;
use App\Modules\Contacts\Events\ContactsMerged;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Pipeline\Models\ChangeRequest;
use App\Modules\Scheduling\JobRegistry;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Pipeline\Site;

afterEach(function (): void {
    // As phpunit.xml sets it, for the tests that follow.
    $_ENV['PIPELINE_ENABLED'] = 'true';
    putenv('PIPELINE_ENABLED=true');
});

it('hides the panel pages, the portal and the jobs when the pipeline is off', function (): void {
    $this->bootWith('PIPELINE_ENABLED', 'false');
    signInAsOwner();
    $site = Site::make();

    foreach (['/admin/change-requests', '/admin/change-requests/create', '/admin/website-pipelines', '/area-clienti', '/area-clienti/accedi'] as $url) {
        $this->get($url)->assertNotFound();
    }
    $this->post('/area-clienti/accedi', ['email' => 'cliente@example.test'])->assertNotFound();

    $this->get('/admin')->assertOk()->assertDontSee('Richieste di modifica')->assertDontSee('Pipeline siti')->assertDontSee('Anteprime da approvare');
    $this->get("/admin/contacts/{$site['contact']->id}")->assertOk()->assertDontSee('Richieste di modifica');
    $this->get("/admin/websites/{$site['website']->id}")->assertOk()->assertDontSee('Nuova richiesta');
    $this->get('/admin/system/jobs')->assertOk()->assertDontSee('Pubblica le richieste approvate');

    expect(array_filter(array_keys(app(JobRegistry::class)->all()), fn (string $key): bool => str_starts_with($key, 'pipeline.')))->toBe([])
        ->and(array_filter(array_keys(Route::getRoutes()->getRoutesByName()), fn (string $name): bool => str_starts_with($name, 'portal.')))->toBe([]);
});

it('keeps the data whole while the pipeline is off, and links to no page that is gone', function (): void {
    $this->bootWith('PIPELINE_ENABLED', 'false');
    $site = Site::make();
    $request = ChangeRequest::factory()->create(['contact_id' => $site['contact']->id, 'website_id' => $site['website']->id]);
    $target = Contact::factory()->create();

    event(new ContactsMerged($target->id, $site['contact']->id));

    expect($request->refresh()->contact_id)->toBe($target->id)
        ->and(Present::link(Reference::to('change_request', $request->id)))->toBeNull()
        ->and(AuditEntriesTable::subjectUrl('change_request:'.$request->id))->toBeNull()
        ->and(AuditEntriesTable::subjectUrl('contact:'.$target->id))->not->toBeNull();
});

it('still sends the panel to its login when the pipeline is off', function (): void {
    $this->bootWith('PIPELINE_ENABLED', 'false');

    $this->get('/admin/contacts')->assertRedirect('/admin/login');
});

it('has everything back when the pipeline is on', function (string $value): void {
    $this->bootWith('PIPELINE_ENABLED', $value);
    signInAsOwner();

    $this->get('/admin/change-requests')->assertOk();
    $this->get('/area-clienti/accedi')->assertOk();
    expect(app(JobRegistry::class)->find('pipeline.deploy-approved'))->not->toBeNull()
        ->and(Present::link(Reference::to('change_request', 1)))->toEndWith('/admin/change-requests/1');
})->with(['true', '1', 'on']);

it('is off in the templates and passed to the worker, which runs only with its profile', function (): void {
    $compose = Symfony\Component\Yaml\Yaml::parseFile(base_path('docker-compose.prod.yml'));

    expect((string) file_get_contents(base_path('.env.production.example')))->toContain("PIPELINE_ENABLED=false\n")
        ->and($compose['services']['pipeline-worker']['profiles'])->toBe(['pipeline'])
        ->and($compose['services']['pipeline-worker']['environment']['PIPELINE_ENABLED'])->toBe('${PIPELINE_ENABLED:-false}');
});
