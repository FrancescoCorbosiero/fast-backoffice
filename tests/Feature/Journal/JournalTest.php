<?php

declare(strict_types=1);

use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Contacts\Actions\MergeContacts;
use App\Modules\Contacts\Models\Contact;
use App\Modules\Journal\Actions\SaveEntry;
use App\Modules\Journal\Data\EntryInput;
use App\Modules\Journal\Enums\EntryKind;
use App\Modules\Journal\Filament\Resources\JournalEntries\Pages\ManageJournalEntries;
use App\Modules\Journal\Filament\Widgets\ContactJournalTable;
use App\Modules\Journal\Filament\Widgets\WebsiteJournalTable;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Websites\Models\Website;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Invoicing\Studio;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 10:00'));
    Studio::configure();
    signInAsOwner();
    $this->client = Studio::client();
    $this->website = Website::factory()->create(['contact_id' => $this->client->id, 'name' => 'Sito Bellavista']);
    $this->input = ['kind' => 'work', 'occurred_on' => '2026-12-30', 'text' => 'Corretto il carrello'];
});

it('refuses an entry that would be wrong', function (array $change, string $field): void {
    $input = [...$this->input, ...$change];
    $errors = [];
    try {
        app(SaveEntry::class)->save(EntryInput::fromArray($input));
    } catch (ValidationException $exception) {
        $errors = array_keys($exception->errors());
    }

    expect($errors)->toBe([$field])->and(JournalEntry::query()->count())->toBe(0);
})->with([
    'no kind' => [['kind' => 'other'], 'kind'],
    'no text' => [['text' => '  '], 'text'],
    'no day' => [['occurred_on' => null], 'occurred_on'],
    'tomorrow' => [['occurred_on' => '2026-12-31'], 'occurred_on'],
    'a long note' => [['text' => str_repeat('è', 2001)], 'text'],
    'a very long monologue' => [['kind' => 'monologue', 'text' => str_repeat('è', 50_001)], 'text'],
    'an unknown contact' => [['contact_id' => 999], 'contact_id'],
    'an unknown website' => [['website_id' => 999], 'website_id'],
    'a monologue about a client' => [['kind' => 'monologue', 'contact_id' => 1], 'contact_id'],
]);

it('brings the client along with the website, and refuses someone else\'s', function (): void {
    $entry = app(SaveEntry::class)->save(EntryInput::fromArray([...$this->input, 'website_id' => $this->website->id]));
    expect($entry->contactId)->toBe($this->client->id);

    $stranger = Contact::factory()->create();
    app(SaveEntry::class)->save(EntryInput::fromArray([...$this->input, 'contact_id' => $stranger->id, 'website_id' => $this->website->id]));
})->throws(ValidationException::class, 'di un altro cliente');

it('cannot link a monologue even around the use case', function (): void {
    JournalEntry::factory()->monologue('Penso ad alta voce')->create(['contact_id' => $this->client->id]);
})->throws(QueryException::class, 'journal_monologue_unlinked');

it('follows a merged contact', function (): void {
    $duplicate = Contact::factory()->create();
    $entry = JournalEntry::factory()->create(['contact_id' => $duplicate->id]);

    app(MergeContacts::class)->merge($this->client->id, $duplicate->id);

    expect($entry->refresh()->contact_id)->toBe($this->client->id);
});

it('writes from the contact and the website page, already knowing them', function (): void {
    Livewire::test(ContactJournalTable::class, ['contactId' => $this->client->id])
        ->assertSee('Nessuna annotazione')
        ->mountAction(TestAction::make('new-journal-entry')->table())
        ->assertSchemaStateSet(['contact_id' => $this->client->id, 'kind' => 'work'])
        ->setActionData(['text' => 'Telefonata sui prezzi', 'kind' => 'call'])
        ->callMountedAction()->assertHasNoActionErrors()->assertNotified('Annotazione salvata')->assertSee('Telefonata sui prezzi');

    Livewire::test(WebsiteJournalTable::class, ['websiteId' => $this->website->id])
        ->assertDontSee('Telefonata sui prezzi')
        ->callAction(TestAction::make('new-journal-entry')->table(), ['text' => 'Aggiornati i plugin'])
        ->assertHasNoActionErrors()->assertSee('Aggiornati i plugin');

    expect(JournalEntry::query()->latest('id')->first()?->only(['contact_id', 'website_id']))->toBe(['contact_id' => $this->client->id, 'website_id' => $this->website->id]);
    $this->get("/admin/contacts/{$this->client->id}")->assertOk()->assertSee('Diario');
    $this->get("/admin/websites/{$this->website->id}")->assertOk()->assertSee('Diario');
});

it('lists the journal without a monologue\'s words, which open on request', function (): void {
    $entry = JournalEntry::factory()->create(['text' => 'Rifatta la home', 'contact_id' => $this->client->id, 'website_id' => $this->website->id]);
    $monologue = JournalEntry::factory()->monologue('Vorrei cambiare tutto')->create();

    Livewire::test(ManageJournalEntries::class)
        ->assertSee('Rifatta la home')->assertSee('Pasticceria Bellavista')->assertSee('Sito Bellavista')
        ->assertSee('Testo privato')->assertDontSee('Vorrei cambiare tutto')
        ->filterTable('kind', 'monologue')->assertCanSeeTableRecords([$monologue])->assertCanNotSeeTableRecords([$entry])
        ->mountAction(TestAction::make('edit')->table($monologue))
        ->assertSchemaStateSet(['text' => 'Vorrei cambiare tutto'])
        ->setActionData(['kind' => 'work'])->callMountedAction()->assertHasActionErrors(['kind']);

    expect($monologue->refresh()->kind)->toBe(EntryKind::Monologue);
});

it('drops the links of an entry that becomes a monologue, and deletes from the panel', function (): void {
    $entry = JournalEntry::factory()->create(['contact_id' => $this->client->id, 'website_id' => $this->website->id]);

    Livewire::test(ManageJournalEntries::class)
        ->callAction(TestAction::make('edit')->table($entry), ['kind' => 'monologue'])->assertHasNoActionErrors()
        ->callAction(TestAction::make('delete')->table($entry));

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(AuditEntry::query()->where('subject', "journal_entry:{$entry->id}")->pluck('action')->all())->toBe(['journal.entry.updated', 'journal.entry.deleted']);
});

it('reads the page with the same queries however many entries there are', function (): void {
    $count = function (): int {
        Once::flush(); // a new request
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ManageJournalEntries::class)->assertOk();

        return count(DB::getQueryLog());
    };
    $add = fn (int $times) => collect(range(1, $times))->each(function (): void {
        $contact = Contact::factory()->create();
        JournalEntry::factory()->create(['contact_id' => $contact->id, 'website_id' => Website::factory()->create(['contact_id' => $contact->id])->id]);
    });

    $add(2);
    $few = $count();
    $add(10);
    expect($count())->toBe($few);
});
