<?php

declare(strict_types=1);

namespace App\Modules\Leads\Actions;

use App\Modules\Contacts\Queries\FindContact;
use App\Modules\Leads\Data\ContactRequest;
use App\Modules\Leads\Data\LeadInput;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Models\LeadRequest;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * A request from a contact form becomes a lead to answer today, or a note on
 * the lead with that email. Anyone can write anything in a form, so it never
 * changes what is already known about a lead. What looks like spam is kept
 * as a lost lead: a mistake can be reopened, and nobody is reminded of it.
 */
final readonly class ReceiveContactRequest
{
    /** A lead lost for this reason stays lost, whatever else it writes. */
    public const string SPAM = 'Spam';

    private const int TOO_MANY_LINKS = 3;

    public function __construct(
        private ConnectionInterface $db,
        private CreateLead $create,
        private UpdateLead $update,
        private MoveLead $move,
        private FindContact $contacts,
    ) {}

    /**
     * @return string created, updated, spam, ignored (a bot) or duplicate (already handled)
     *
     * @throws ValidationException when the email is not an address
     */
    public function receive(ContactRequest $request): string
    {
        return $this->db->transaction(function () use ($request): string {
            // Two deliveries of one request at the same moment: the second writes nothing.
            $isNew = LeadRequest::query()->insertOrIgnore([
                'submission_id' => $request->submissionId,
                'outcome' => 'ignored',
                'received_at' => Date::now(),
                'created_at' => Date::now(),
                'updated_at' => Date::now(),
            ]) === 1;

            if (! $isNew) {
                return 'duplicate';
            }
            if ($request->isBot) {
                return 'ignored';
            }

            [$outcome, $leadId] = $this->record($request);
            LeadRequest::query()->where('submission_id', $request->submissionId)->update(['outcome' => $outcome, 'lead_id' => $leadId]);

            return $outcome;
        });
    }

    /**
     * @return array{string, int}
     */
    private function record(ContactRequest $request): array
    {
        // A won lead is a client by now: what they ask next is a new lead.
        $known = Lead::query()->whereRaw('lower(email) = ?', [$request->email])->where('status', '!=', LeadStatus::Won->value)
            ->orderByDesc('id')->lockForUpdate()->first();
        $notes = $known === null ? null : trim($known->notes."\n\n".$this->note($request, withPhone: true));

        // Full notes are never cut to make room: another lead starts.
        if ($known !== null && mb_strlen((string) $notes) <= LeadInput::NOTES_LENGTH) {
            $this->append($known, $notes, $request);

            return ['updated', $known->id];
        }

        $isSpam = self::looksLikeSpam($request);
        $lead = $this->create->create(new LeadInput(
            name: $request->name,
            company: $request->company,
            email: $request->email,
            phone: $request->phone,
            source: "Modulo {$request->site}",
            nextFollowUpOn: $isSpam ? null : Date::today(),
            notes: $this->note($request),
        ));

        if ($isSpam) {
            $this->move->move($lead->id, LeadStatus::Lost, self::SPAM.' (riconosciuto dal gestionale)');
        }

        return [$isSpam ? 'spam' : 'created', $lead->id];
    }

    private function append(Lead $known, string $notes, ContactRequest $request): void
    {
        $lead = $known->toData();
        $today = Date::today();
        $isLost = $lead->status === LeadStatus::Lost;
        $staysLost = $isLost && (str_starts_with((string) $lead->lostReason, self::SPAM) || self::looksLikeSpam($request));
        $isSooner = $lead->nextFollowUpOn !== null && $lead->nextFollowUpOn->lessThan($today);

        $this->update->update($lead->id, new LeadInput(
            name: $lead->name,
            company: $lead->company,
            email: $lead->email,
            phone: $lead->phone,
            source: $lead->source,
            estimatedValue: $lead->estimatedValue,
            nextFollowUpOn: $isLost || $isSooner ? $lead->nextFollowUpOn : $today,
            notes: $notes,
        ));

        if ($isLost && ! $staysLost) {
            $this->move->move($lead->id, LeadStatus::Contacted, nextFollowUpOn: $today);
        }
    }

    private function note(ContactRequest $request, bool $withPhone = false): string
    {
        $client = $this->contacts->byEmail($request->email);
        $lines = [Date::today()->format('d/m/Y').": ha scritto dal modulo di {$request->site}"];

        if ($client !== null) {
            $lines[] = "È già tra i contatti: {$client->displayName} (id {$client->id})";
        }
        if ($withPhone && $request->phone !== null) {
            $lines[] = "Telefono: {$request->phone}";
        }
        foreach ($request->details as $label => $answer) {
            $lines[] = "{$label}: {$answer}";
        }

        return implode("\n", [...$lines, $request->message]);
    }

    /**
     * Only what people hardly ever write: a wrong guess hides a client.
     */
    private static function looksLikeSpam(ContactRequest $request): bool
    {
        return preg_match('~https?://|www\.~i', $request->name) === 1
            || preg_match('~\[url[=\]]|<a\s~i', $request->message) === 1
            || preg_match_all('~https?://|(?<![/\w])www\.~i', $request->message) >= self::TOO_MANY_LINKS;
    }
}
