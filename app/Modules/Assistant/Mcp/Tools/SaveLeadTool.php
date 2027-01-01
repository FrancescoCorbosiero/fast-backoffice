<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Leads\Actions\CreateLead;
use App\Modules\Leads\Actions\MoveLead;
use App\Modules\Leads\Actions\UpdateLead;
use App\Modules\Leads\Data\LeadData;
use App\Modules\Leads\Data\LeadInput;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Queries\Leads;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class SaveLeadTool extends Tool
{
    protected string $name = 'save_lead';

    protected string $title = 'Registra o aggiorna un possibile cliente';

    protected string $description = 'Registra un lead, cioè un possibile cliente, oppure aggiorna quello di lead_id: cambiano solo i campi indicati, una stringa vuota ne svuota uno. Quando il titolare lo ha sentito: add_note con ciò che si sono detti, status e next_follow_up_on, in una sola chiamata. Un lead che ha accettato si passa a cliente con convert_lead. Prima di creare proponi anche: attività, telefono o email, provenienza, quando risentirlo.';

    private const array BLANK = ['name' => null, 'company' => null, 'email' => null, 'phone' => null, 'source' => null, 'estimated_value' => null, 'next_follow_up_on' => null, 'notes' => null, 'status' => 'new', 'lost_reason' => null];

    /** What the panel's form accepts. */
    private const int NOTES = 4000;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly CreateLead $create,
        private readonly UpdateLead $update,
        private readonly MoveLead $move,
        private readonly Leads $leads,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'lead_id' => $schema->integer()->description('Solo per aggiornare un lead esistente, da list_leads.'),
            'name' => $schema->string()->description('Nome della persona, o dell\'attività se la persona non si conosce. Obbligatorio per un nuovo lead.'),
            'company' => $schema->string()->description('Attività o azienda.'),
            'email' => $schema->string(),
            'phone' => $schema->string(),
            'source' => $schema->string()->description('Da dove arriva o da quale elenco. Riusa una provenienza di list_leads, scritta uguale, se è la stessa.'),
            'estimated_value' => $schema->string()->description('Valore stimato in euro, es. "1500.00". Solo se lo dice il titolare.'),
            'next_follow_up_on' => $schema->string()->description('Quando risentirlo, YYYY-MM-DD. Solo per un lead aperto.'),
            'status' => $schema->string()->enum(['new', 'contacted', 'qualified', 'lost'])->description('new: mai sentito. contacted: sentito. qualified: interessato davvero. lost: perso, si può riaprire. Su un nuovo lead new se assente.'),
            'lost_reason' => $schema->string()->description('Perché è perso. Solo per un lead perso.'),
            'add_note' => $schema->string()->description('Aggiunge alle note una riga con la data, senza toccare le altre.'),
            'note_on' => $schema->string()->description('Giorno di add_note, YYYY-MM-DD, mai futuro. Oggi se assente.'),
            'notes' => $schema->string()->description('Sostituisce tutte le note: solo per correggerle. Sito, social e città stanno qui.'),
            'allow_duplicate' => $schema->boolean()->description('Solo se il titolare conferma che non è il lead simile già presente.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'lead_id' => ['nullable', 'integer'],
            'name' => ['required_without:lead_id', 'nullable', 'string', 'max:120'],
            'company' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'string', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40'],
            'source' => ['nullable', 'string', 'max:60'],
            'estimated_value' => ['nullable', 'string', Rules::AMOUNT],
            'next_follow_up_on' => ['nullable', Rules::DATE],
            'status' => ['nullable', Rule::in(['new', 'contacted', 'qualified', 'lost'])],
            'lost_reason' => ['nullable', 'string', 'max:500'],
            'add_note' => ['nullable', 'string', 'max:2000'],
            'note_on' => ['nullable', Rules::DATE, 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:'.self::NOTES],
            'allow_duplicate' => ['nullable', 'boolean'],
        ], [...Rules::MESSAGES, 'note_on.before_or_equal' => 'Una nota non può avere una data futura.']);
        $input = Rules::withoutBlank($input, ['name', 'status', 'add_note', 'note_on']);

        $existing = isset($input['lead_id'])
            ? ($this->leads->find(Shape::int($input, 'lead_id')) ?? throw ValidationException::withMessages(['lead_id' => 'Questo lead non esiste.']))
            : null;
        if ($existing?->status === LeadStatus::Won) {
            throw ValidationException::withMessages(['lead_id' => "Questo lead è già diventato cliente (id {$existing->contactId}): aggiorna il cliente."]);
        }

        $current = $existing === null ? self::BLANK : self::fields($existing);
        $new = Changes::merge($current, $input);
        $new['notes'] = self::notes($new, $input);
        $status = LeadStatus::from(Shape::string($new, 'status'));

        if (! $status->isOpen() && Shape::nullableString($input, 'next_follow_up_on') !== null) {
            throw ValidationException::withMessages(['next_follow_up_on' => 'Un lead perso non si risente: lascialo aperto, oppure togli la data.']);
        }
        if ($status->isOpen() && Shape::nullableString($input, 'lost_reason') !== null) {
            throw ValidationException::withMessages(['lost_reason' => 'Il motivo vale solo per un lead perso: passa anche status lost.']);
        }

        $lead = LeadInput::fromArray($new, $existing->estimatedValue->currency ?? 'EUR');
        if ($existing === null && ! Shape::bool($input, 'allow_duplicate')) {
            $this->refuseDuplicate($lead);
        }

        $saved = $this->db->transaction(function () use ($lead, $existing, $status, $new, $current): LeadData {
            $saved = $existing === null ? $this->create->create($lead) : $this->update->update($existing->id, $lead);
            $reason = Shape::nullableString($new, 'lost_reason');

            return $status !== $saved->status || ($status === LeadStatus::Lost && $reason !== $current['lost_reason'])
                ? $this->move->move($saved->id, $status, $reason)
                : $saved;
        });

        return Response::structured([
            'created' => $existing === null,
            'lead' => Present::lead($saved, CarbonImmutable::instance(Date::today()), whole: true),
            'changes' => $existing === null ? [] : Changes::between($current, self::fields($saved)),
        ]);
    }

    /**
     * What the lead's notes become: the given ones, or the present ones, with
     * the new line under them.
     *
     * @param  array<array-key, mixed>  $new
     * @param  array<array-key, mixed>  $input
     *
     * @throws ValidationException
     */
    private static function notes(array $new, array $input): ?string
    {
        $notes = Shape::nullableString($new, 'notes');
        $line = Shape::nullableString($input, 'add_note');

        if ($line === null) {
            return $notes;
        }

        $day = CarbonImmutable::parse(Shape::string($input, 'note_on', Date::today()->toDateString()))->format('d/m/Y');
        $notes = ($notes === null ? '' : $notes."\n").$day.': '.trim($line);

        if (mb_strlen($notes) > self::NOTES) {
            throw ValidationException::withMessages(['add_note' => 'Le note di questo lead superano i '.self::NOTES.' caratteri: accorcia prima le più vecchie, passando notes.']);
        }

        return $notes;
    }

    /**
     * @throws ValidationException
     */
    private function refuseDuplicate(LeadInput $lead): void
    {
        $same = $this->leads->sameAs($lead);

        if ($same !== null) {
            throw ValidationException::withMessages(['name' => "C'è già un lead simile: {$same->title()} (id {$same->id}, {$same->status->label()}), con lo stesso nome, email o telefono. Aggiorna quello, oppure conferma che è un altro."]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(LeadData $lead): array
    {
        return [
            'name' => $lead->name,
            'company' => $lead->company,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'source' => $lead->source,
            'estimated_value' => $lead->estimatedValue?->toDecimalString(),
            'next_follow_up_on' => $lead->nextFollowUpOn?->toDateString(),
            'notes' => $lead->notes,
            'status' => $lead->status->value,
            'lost_reason' => $lead->lostReason,
        ];
    }
}
