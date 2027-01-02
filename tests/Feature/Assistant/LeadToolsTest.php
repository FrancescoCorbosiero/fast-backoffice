<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\ActivityLogTool;
use App\Modules\Assistant\Mcp\Tools\ConvertLeadTool;
use App\Modules\Assistant\Mcp\Tools\ListLeadsTool;
use App\Modules\Assistant\Mcp\Tools\SaveLeadTool;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use Carbon\CarbonImmutable;
use Tests\Feature\Invoicing\Studio;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 10:00'));
    Studio::configure();
});

it('registers a lead and follows it call after call', function (): void {
    $data = claudeReads(SaveLeadTool::class, ['name' => 'Marta Blu', 'company' => 'Blu Social', 'phone' => '333 1234567', 'source' => 'Instagram', 'estimated_value' => '1500.00']);
    expect($data['created'])->toBeTrue()
        ->and($data['lead'])->toMatchArray(['name' => 'Marta Blu', 'status' => 'new', 'estimated_value' => '1500.00 EUR', 'next_follow_up_on' => null, 'notes' => null])
        ->and($data['lead']['url'])->toEndWith('/admin/leads/'.$data['lead']['id']);
    $id = $data['lead']['id'];

    claude(SaveLeadTool::class, ['lead_id' => $id, 'status' => 'contacted', 'add_note' => 'Interessata a un sito', 'note_on' => '2027-01-01', 'next_follow_up_on' => '2027-01-15'])->assertOk();
    $second = claudeReads(SaveLeadTool::class, ['lead_id' => $id, 'add_note' => 'Vuole una prova', 'next_follow_up_on' => '']);

    expect($second['lead'])->toMatchArray(['status' => 'contacted', 'phone' => '333 1234567', 'next_follow_up_on' => null, 'notes' => "01/01/2027: Interessata a un sito\n02/01/2027: Vuole una prova"])
        ->and($second['changes'])->toBe([
            ['field' => 'next_follow_up_on', 'before' => '2027-01-15', 'after' => null],
            ['field' => 'notes', 'before' => '01/01/2027: Interessata a un sito', 'after' => "01/01/2027: Interessata a un sito\n02/01/2027: Vuole una prova"],
        ]);

    $actions = AuditEntry::query()->orderBy('id')->pluck('action')->all();
    expect($actions)->toContain('leads.lead.created', 'leads.lead.updated', 'leads.lead.moved')
        ->and((string) json_encode(AuditEntry::query()->get()))->not->toContain('Interessata');

    claude(SaveLeadTool::class, ['lead_id' => 999, 'name' => 'x'])->assertHasErrors(['non esiste']);
    claude(SaveLeadTool::class, ['company' => 'Senza nome'])->assertHasErrors();
    claude(SaveLeadTool::class, ['lead_id' => $id, 'estimated_value' => '1.500'])->assertHasErrors(['numero leggibile']);
    claude(SaveLeadTool::class, ['lead_id' => $id, 'add_note' => 'Domani', 'note_on' => '2027-01-03'])->assertHasErrors(['data futura']);
    claude(SaveLeadTool::class, ['lead_id' => $id, 'status' => 'won'])->assertHasErrors();
});

it('loses a lead with its reason and reopens it', function (): void {
    $id = Lead::factory()->create(['next_follow_up_on' => '2027-01-10'])->id;

    claude(SaveLeadTool::class, ['lead_id' => $id, 'lost_reason' => 'Costa troppo'])->assertHasErrors(['solo per un lead perso']);
    claude(SaveLeadTool::class, ['lead_id' => $id, 'status' => 'lost', 'next_follow_up_on' => '2027-06-01'])->assertHasErrors(['non si risente']);

    expect(claudeReads(SaveLeadTool::class, ['lead_id' => $id, 'status' => 'lost', 'lost_reason' => 'Costa troppo'])['lead'])->toMatchArray(['status' => 'lost', 'lost_reason' => 'Costa troppo', 'next_follow_up_on' => null])
        ->and(claudeReads(SaveLeadTool::class, ['lead_id' => $id, 'phone' => '06 555'])['lead']['lost_reason'])->toBe('Costa troppo')
        ->and(claudeReads(SaveLeadTool::class, ['lead_id' => $id, 'lost_reason' => 'Ha scelto altri'])['lead']['lost_reason'])->toBe('Ha scelto altri')
        ->and(claudeReads(SaveLeadTool::class, ['lead_id' => $id, 'status' => 'contacted', 'next_follow_up_on' => '2027-02-01'])['lead'])->toMatchArray(['status' => 'contacted', 'lost_reason' => null, 'next_follow_up_on' => '2027-02-01']);
});

it('stops a double, unless the owner says it is another one', function (array $second, bool $isDouble): void {
    claude(SaveLeadTool::class, ['name' => 'Marta Blu', 'company' => 'Blu Social', 'email' => 'marta@blu.example', 'phone' => '+39 333 1234567'])->assertOk();

    $response = claude(SaveLeadTool::class, $second);
    $isDouble ? $response->assertHasErrors(['lead simile']) : $response->assertOk();
    if ($isDouble) {
        claude(SaveLeadTool::class, [...$second, 'allow_duplicate' => true])->assertOk();
    }

    expect(Lead::query()->count())->toBe(2);
})->with([
    'same name, no company' => [['name' => 'marta blu'], true],
    'same email' => [['name' => 'M. Blu', 'email' => 'Marta@Blu.example'], true],
    'same phone, written otherwise' => [['name' => 'M. Blu', 'phone' => '333-123.45.67'], true],
    'same name, another company' => [['name' => 'Marta Blu', 'company' => 'Altra'], false],
    'another person' => [['name' => 'Luca Blu'], false],
]);

it('keeps the notes within what the panel accepts', function (): void {
    $id = Lead::factory()->create(['notes' => str_repeat('a', 19_990)])->id;

    claude(SaveLeadTool::class, ['lead_id' => $id, 'add_note' => 'Una riga in più'])->assertHasErrors(['accorcia prima']);
    claude(SaveLeadTool::class, ['lead_id' => $id, 'notes' => 'In breve', 'add_note' => 'Una riga in più'])->assertOk();

    expect(Lead::query()->sole()->notes)->toBe("In breve\n02/01/2027: Una riga in più");
});

it('says who to call back, and filters by source, status and word', function (): void {
    Lead::factory()->create(['name' => 'Senza data', 'source' => 'Fiera']);
    Lead::factory()->create(['name' => 'Domenica', 'source' => 'Fiera', 'next_follow_up_on' => '2027-01-03']);
    Lead::factory()->create(['name' => 'In ritardo', 'source' => 'Instagram', 'status' => LeadStatus::Contacted, 'next_follow_up_on' => '2026-12-20', 'notes' => str_repeat('a', 300).'sconto 10%']);
    Lead::factory()->create(['name' => 'Perso', 'source' => 'Fiera', 'status' => LeadStatus::Lost]);

    $names = fn (array $filters): array => array_column(claudeReads(ListLeadsTool::class, $filters)['leads'], 'name');
    $all = claudeReads(ListLeadsTool::class);

    expect(array_column($all['leads'], 'name'))->toBe(['In ritardo', 'Domenica', 'Senza data'])
        ->and(array_column($all['leads'], 'follow_up_is_due'))->toBe([true, false, false])
        ->and($all['leads'][0]['notes'])->toStartWith('…')->toEndWith('sconto 10%')
        ->and($all['by_status'])->toBe(['new' => 2, 'contacted' => 1, 'qualified' => 0, 'won' => 0, 'lost' => 1])
        ->and($all['sources'])->toBe([['source' => 'Fiera', 'leads' => 3], ['source' => 'Instagram', 'leads' => 1]])
        ->and($names(['due_by' => '2027-01-03']))->toBe(['In ritardo', 'Domenica'])
        ->and($names(['source' => 'fiera', 'status' => 'all']))->toBe(['Domenica', 'Senza data', 'Perso'])
        ->and($names(['status' => 'lost']))->toBe(['Perso'])
        ->and($names(['term' => 'SCONTO 10%']))->toBe(['In ritardo'])
        ->and($names(['term' => '1_%']))->toBe([])
        ->and(mb_strlen(claudeReads(ListLeadsTool::class, ['lead_id' => $all['leads'][0]['id']])['leads'][0]['notes']))->toBe(310);

    claude(ListLeadsTool::class, ['lead_id' => 999])->assertHasErrors(['non esiste']);
});

it('turns a lead into a client once', function (): void {
    $id = Lead::factory()->create(['notes' => 'Vuole un sito'])->id;
    $data = claudeReads(ConvertLeadTool::class, ['lead_id' => $id]);

    expect($data['contact_created'])->toBeTrue()
        ->and($data['contact'])->toMatchArray(['name' => 'Fioreria Verdi', 'kind' => 'company', 'email' => 'giulia@verdi.example'])
        ->and($data['missing_for_invoicing'])->not->toBe([])
        ->and($data['lead'])->toMatchArray(['status' => 'won', 'contact_id' => $data['contact']['id']])
        ->and(array_column(claudeReads(ActivityLogTool::class, ['contact_id' => $data['contact']['id']])['entries'], 'action'))->toContain('leads.lead.converted');

    claude(ConvertLeadTool::class, ['lead_id' => $id])->assertHasErrors(['già diventato cliente']);
    claude(SaveLeadTool::class, ['lead_id' => $id, 'phone' => '1'])->assertHasErrors(['già diventato cliente']);
    claude(ConvertLeadTool::class, ['lead_id' => 999])->assertHasErrors(['non esiste']);
    claude(ConvertLeadTool::class, ['lead_id' => Lead::factory()->create(['status' => LeadStatus::Lost])->id])->assertHasErrors(['riaprilo prima']);
});

it('links a lead to the client already there instead of doubling them', function (): void {
    $client = Studio::client(['email' => 'giulia@verdi.example']);
    $id = Lead::factory()->create()->id;

    claude(ConvertLeadTool::class, ['lead_id' => $id])->assertHasErrors(['Esiste già']);
    claude(ConvertLeadTool::class, ['lead_id' => $id, 'contact_id' => 999])->assertHasErrors(['non esiste']);
    expect(claudeReads(ConvertLeadTool::class, ['lead_id' => $id, 'contact_id' => $client->id]))->toMatchArray(['contact_created' => false])
        ->and(Contact::query()->count())->toBe(1);

    claude(ConvertLeadTool::class, ['lead_id' => Lead::factory()->create()->id, 'allow_homonym' => true])->assertOk();
    expect(Contact::query()->count())->toBe(2);
});
