<?php

declare(strict_types=1);

namespace App\Modules\Journal\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Journal\Data\EntryData;
use App\Modules\Journal\Data\EntryInput;
use App\Modules\Journal\Enums\EntryKind;
use App\Modules\Journal\Models\JournalEntry;
use App\Modules\Websites\Queries\Websites;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * Writes or corrects an entry of the journal. A website brings its client
 * along. The audit trail says that an entry was written, never its text:
 * a monologue would otherwise be readable there.
 */
final readonly class SaveEntry
{
    public function __construct(
        private ConnectionInterface $db,
        private FindContact $contacts,
        private Websites $websites,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function save(EntryInput $input, ?int $entryId = null): EntryData
    {
        return $this->db->transaction(function () use ($input, $entryId): EntryData {
            $entry = $entryId === null ? new JournalEntry : JournalEntry::query()->lockForUpdate()->findOrFail($entryId);
            $entry->fill($this->attributes($input, $entry));
            $changed = array_keys($entry->getDirty());
            $entry->save();
            $data = $entry->toData();

            if ($changed !== []) {
                $this->audit->record($entryId === null ? 'journal.entry.created' : 'journal.entry.updated', $data->reference(), [
                    'kind' => $data->kind->value,
                    'occurred_on' => $data->occurredOn->toDateString(),
                    ...($entryId === null ? [] : ['changed' => $changed]),
                ]);
            }

            return $data;
        });
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function attributes(EntryInput $input, JournalEntry $entry): array
    {
        $errors = [];
        $kind = $input->kind;
        $website = $input->websiteId === null ? null : $this->websites->find($input->websiteId);
        $contactId = $input->contactId ?? $website?->contactId;
        $contact = $contactId === null ? null : $this->contacts->resolve($contactId);

        if ($kind === null) {
            $errors['kind'] = 'Scegli il tipo di annotazione.';
        } elseif ($entry->exists && $entry->kind === EntryKind::Monologue && $kind !== EntryKind::Monologue) {
            $errors['kind'] = 'Un monologo resta privato e non cambia tipo: scrivi una nuova annotazione con ciò che ne ricavi.';
        } elseif (mb_strlen($input->text) > $kind->maxLength()) {
            $errors['text'] = 'Il testo supera i '.number_format($kind->maxLength(), 0, ',', '.').' caratteri: '.($kind === EntryKind::Monologue ? 'dividilo in più monologhi.' : 'riassumilo, oppure salvalo come monologo.');
        }
        if ($input->text === '') {
            $errors['text'] = 'Scrivi il testo dell\'annotazione.';
        }
        if ($input->occurredOn === null) {
            $errors['occurred_on'] = 'Indica il giorno.';
        } elseif ($input->occurredOn->greaterThan(Date::today())) {
            $errors['occurred_on'] = 'Il diario non ha date future: per una cosa da fare usa il tipo "da fare" con la data di oggi.';
        }
        if ($contactId !== null && $contact === null) {
            $errors['contact_id'] = 'Contatto sconosciuto.';
        }
        if ($input->websiteId !== null && $website === null) {
            $errors['website_id'] = 'Sito sconosciuto.';
        } elseif ($website !== null && $contact !== null && $website->contactId !== $contact->id) {
            $errors['website_id'] = 'Questo sito è di un altro cliente.';
        }
        if ($kind === EntryKind::Monologue && ($input->contactId !== null || $input->websiteId !== null)) {
            $errors['contact_id'] = 'Un monologo resta privato: non si collega a un cliente o a un sito.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $attributes = [
            'kind' => $kind,
            'occurred_on' => $input->occurredOn?->toDateString(),
            'text' => $input->text,
            'contact_id' => $contact?->id,
            'website_id' => $website?->id,
        ];
        // A call repeated by mistake: only the panel could delete the extra one.
        $same = $entry->exists ? null : JournalEntry::query()->where($attributes)->first();

        if ($same !== null) {
            throw ValidationException::withMessages(['text' => "Questa annotazione c'è già (id {$same->id})."]);
        }

        return $attributes;
    }
}
