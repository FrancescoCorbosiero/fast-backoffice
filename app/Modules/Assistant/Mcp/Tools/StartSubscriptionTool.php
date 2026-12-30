<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Dates\Frequency;
use App\Modules\Assistant\Support\Lines;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Invoicing\Queries\RecurringInvoices;
use App\Modules\Websites\Actions\StartSubscription;
use App\Modules\Websites\Enums\WebsiteStatus;
use App\Modules\Websites\Queries\Websites;
use App\Support\Shape;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class StartSubscriptionTool extends Tool
{
    protected string $name = 'start_subscription';

    protected string $title = 'Avvia il canone di un sito';

    protected string $description = 'Avvia il canone di un sito: a ogni scadenza il gestionale prepara una fattura in bozza, che il titolare controlla ed emette. Non emette e non invia nulla. Un sito ha un solo canone. Prima di creare proponi anche: giorni per pagare.';

    public function __construct(
        private readonly StartSubscription $start,
        private readonly Websites $websites,
        private readonly RecurringInvoices $schedules,
        private readonly Lines $lines,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'website_id' => $schema->integer()->description('Id del sito, da contact_overview.')->required(),
            'lines' => Lines::schema($schema)->description('Le righe di ogni fattura, con il prezzo per una cadenza: 200 al mese è "200.00" con monthly.')->required(),
            'frequency' => $schema->string()->enum(array_column(Frequency::cases(), 'value'))->required(),
            'first_invoice_on' => $schema->string()->description('Data della prima bozza, YYYY-MM-DD, anche futura. Il suo giorno del mese vale per tutte le successive.')->required(),
            'payment_terms_days' => $schema->integer()->min(0)->max(365)->description('Giorni per pagare dall\'emissione. Quelli delle impostazioni se assente.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'website_id' => ['required', 'integer'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            ...Lines::RULES,
            'frequency' => ['required', Rule::enum(Frequency::class)],
            'first_invoice_on' => ['required', Rules::DATE],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ], Rules::MESSAGES);

        $website = $this->websites->find(Shape::int($input, 'website_id'))
            ?? throw ValidationException::withMessages(['website_id' => 'Questo sito non esiste.']);

        if ($website->subscriptionId !== null) {
            throw ValidationException::withMessages(['website_id' => 'Questo sito ha già un canone: correggilo con update_subscription, oppure fermalo prima.']);
        }
        if ($website->status !== WebsiteStatus::Active) {
            throw ValidationException::withMessages(['website_id' => 'Il sito non è attivo: va riattivato dal pannello prima di avviare un canone.']);
        }

        $firstOn = CarbonImmutable::parse(Shape::string($input, 'first_invoice_on'))->startOfDay();
        // An older start would make one draft a day until it catches up.
        if ($firstOn->lessThan(Date::today()->startOfMonth())) {
            throw ValidationException::withMessages(['first_invoice_on' => 'La prima fattura non può essere di un mese già passato: per gli arretrati prepara le singole bozze.']);
        }

        $website = $this->start->start(
            $website->id,
            $this->lines->build($input),
            Frequency::from(Shape::string($input, 'frequency')),
            $firstOn,
            autoIssue: false,
            paymentTermsDays: isset($input['payment_terms_days']) ? Shape::int($input, 'payment_terms_days') : null,
        );
        $schedule = $this->schedules->find($website->subscriptionId ?? 0);

        return Response::structured([
            'website' => Present::website($website),
            'subscription' => $schedule === null ? null : Present::subscription($schedule),
            'next_step' => 'A ogni scadenza trovi la fattura in bozza con find_invoices. Per emetterla serve il pannello.',
        ]);
    }
}
