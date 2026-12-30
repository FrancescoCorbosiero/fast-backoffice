<?php

declare(strict_types=1);

use App\Modules\Assistant\Mcp\Tools\ActivityLogTool;
use App\Modules\Assistant\Mcp\Tools\ContactOverviewTool;
use App\Modules\Assistant\Mcp\Tools\ListJournalTool;
use App\Modules\Assistant\Mcp\Tools\MonthlyReportTool;
use App\Modules\Assistant\Mcp\Tools\SaveJournalEntryTool;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Websites\Models\Website;
use Carbon\CarbonImmutable;
use Tests\Feature\Invoicing\Studio;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 10:00'));
    Studio::configure();
    $this->client = Studio::client();
    $this->website = Website::factory()->create(['contact_id' => $this->client->id]);
});

it('notes work on a website and corrects it, saying what it was', function (): void {
    $data = claudeReads(SaveJournalEntryTool::class, ['kind' => 'work', 'text' => 'Corretto il carrello', 'website_id' => $this->website->id]);

    expect($data['created'])->toBeTrue()
        ->and($data['entry'])->toMatchArray(['kind' => 'work', 'occurred_on' => '2026-12-30', 'text' => 'Corretto il carrello', 'contact_id' => $this->client->id, 'website_id' => $this->website->id])
        ->and($data['entry']['url'])->toEndWith('/admin/journal');

    $changed = claudeReads(SaveJournalEntryTool::class, ['entry_id' => $data['entry']['id'], 'occurred_on' => '2026-12-29', 'text' => '']);
    expect($changed['changes'])->toBe([['field' => 'occurred_on', 'before' => '2026-12-30', 'after' => '2026-12-29']])
        ->and($changed['entry']['text'])->toBe('Corretto il carrello');

    claude(SaveJournalEntryTool::class, ['entry_id' => 999, 'text' => 'x'])->assertHasErrors(['non esiste']);
    claude(SaveJournalEntryTool::class, ['text' => 'Senza tipo'])->assertHasErrors();
    claude(SaveJournalEntryTool::class, ['kind' => 'work', 'text' => 'Domani', 'occurred_on' => '2026-12-31'])->assertHasErrors(['date future']);
});

it('writes the same thing once, but the same words for two clients', function (): void {
    $entry = ['kind' => 'work', 'text' => 'Verificati i backup', 'contact_id' => $this->client->id];
    claude(SaveJournalEntryTool::class, $entry)->assertOk();
    claude(SaveJournalEntryTool::class, $entry)->assertHasErrors(["c'è già"]);
    claude(SaveJournalEntryTool::class, [...$entry, 'contact_id' => 0])->assertOk();

    expect(JournalEntry::query()->count())->toBe(2);
});

it('turns a to-do into what was done', function (): void {
    $todo = claudeReads(SaveJournalEntryTool::class, ['kind' => 'todo', 'text' => 'Chiamare per il rinnovo', 'contact_id' => $this->client->id])['entry'];
    expect(claudeReads(ListJournalTool::class, ['kind' => 'todo'])['entries'])->toHaveCount(1)
        ->and(claudeReads(MonthlyReportTool::class, ['month' => '2026-12'])['journal'])->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2027-01-02 10:00'));
    claude(SaveJournalEntryTool::class, ['entry_id' => $todo['id'], 'kind' => 'call', 'occurred_on' => '2027-01-02'])->assertOk();

    expect(claudeReads(ListJournalTool::class, ['kind' => 'todo'])['entries'])->toBe([])
        ->and(array_column(claudeReads(MonthlyReportTool::class, ['month' => '2027-01'])['journal'], 'kind'))->toBe(['call']);
});

it('keeps a monologue whole and out of everything else', function (): void {
    $text = trim(str_repeat('Però perché così? ', 2_700));
    $id = claudeReads(SaveJournalEntryTool::class, ['kind' => 'monologue', 'text' => $text])['entry']['id'];

    expect(JournalEntry::query()->sole()->text)->toBe($text)
        ->and(claudeReads(ListJournalTool::class, ['entry_id' => $id])['entries'][0])->toMatchArray(['text' => $text, 'text_is_cut' => false, 'characters' => mb_strlen($text)]);

    $listed = claudeReads(ListJournalTool::class, ['kind' => 'monologue'])['entries'][0];
    expect(mb_strlen($listed['text']))->toBe(301)->and($listed['text_is_cut'])->toBeTrue()
        ->and(claudeReads(ListJournalTool::class)['entries'])->toBe([])
        ->and(claudeReads(ListJournalTool::class, ['term' => 'perché'])['entries'])->toBe([])
        ->and(claudeReads(MonthlyReportTool::class)['journal'])->toBe([])
        ->and(claudeReads(ContactOverviewTool::class, ['contact_id' => $this->client->id])['latest_journal'])->toBe([])
        ->and((string) json_encode(AuditEntry::query()->get(), JSON_UNESCAPED_UNICODE))->not->toContain('perché così');

    claude(SaveJournalEntryTool::class, ['kind' => 'monologue', 'text' => 'Penso', 'contact_id' => $this->client->id])->assertHasErrors(['resta privato']);
    claude(SaveJournalEntryTool::class, ['entry_id' => $id, 'text' => 'Riassunto'])->assertHasErrors(["resta com'è stato detto"]);
    claude(SaveJournalEntryTool::class, ['entry_id' => $id, 'kind' => 'decision'])->assertHasErrors(['non cambia tipo']);
    claude(SaveJournalEntryTool::class, ['entry_id' => $id, 'occurred_on' => '2026-12-28'])->assertOk();
    expect(JournalEntry::query()->sole()->text)->toBe($text);
});

it('finds entries by period, client, website and word, newest first', function (): void {
    JournalEntry::factory()->create(['occurred_on' => '2026-12-01', 'text' => 'Sconto del 10% deciso', 'contact_id' => $this->client->id, 'kind' => 'decision']);
    JournalEntry::factory()->create(['occurred_on' => '2026-12-20', 'text' => 'Dieci plugin aggiornati', 'contact_id' => $this->client->id, 'website_id' => $this->website->id]);
    JournalEntry::factory()->create(['occurred_on' => '2026-12-10', 'text' => 'Sistemato l\'ufficio 100']);

    $texts = fn (array $arguments): array => array_map(fn (array $entry): string => explode(' ', $entry['text'])[0], claudeReads(ListJournalTool::class, $arguments)['entries']);
    expect($texts([]))->toBe(['Dieci', 'Sistemato', 'Sconto'])
        ->and($texts(['from' => '2026-12-01', 'to' => '2026-12-10']))->toBe(['Sistemato', 'Sconto'])
        ->and($texts(['contact_id' => $this->client->id]))->toBe(['Dieci', 'Sconto'])
        ->and($texts(['website_id' => $this->website->id]))->toBe(['Dieci'])
        ->and($texts(['term' => 'PLUGIN']))->toBe(['Dieci'])
        ->and($texts(['term' => '10%']))->toBe(['Sconto'])
        ->and(claudeReads(ContactOverviewTool::class, ['contact_id' => $this->client->id])['latest_journal'])->toHaveCount(2);

    JournalEntry::factory()->count(101)->create();
    $many = claudeReads(ListJournalTool::class);
    expect($many['entries'])->toHaveCount(100)->and($many['more_not_shown'])->toBeTrue();
    claude(ListJournalTool::class, ['contact_id' => 999])->assertHasErrors(['non esiste']);
});

it('puts a client\'s entries in their audit trail', function (): void {
    claude(SaveJournalEntryTool::class, ['kind' => 'decision', 'text' => 'Canone invariato', 'contact_id' => $this->client->id])->assertOk();

    $entry = claudeReads(ActivityLogTool::class, ['contact_id' => $this->client->id])['entries'][0];
    expect($entry)->toMatchArray(['action' => 'journal.entry.created', 'details' => ['kind' => 'decision', 'occurred_on' => '2026-12-30']])
        ->and($entry['url'])->toEndWith('/admin/journal');
});
