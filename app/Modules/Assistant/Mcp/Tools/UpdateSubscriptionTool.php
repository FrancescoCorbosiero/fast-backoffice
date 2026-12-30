<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Dates\Frequency;
use App\Modules\Assistant\Support\Changes;
use App\Modules\Assistant\Support\Lines;
use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Invoicing\Actions\UpdateRecurringInvoice;
use App\Modules\Invoicing\Data\RecurringInvoiceData;
use App\Modules\Invoicing\Data\RecurringInvoiceInput;
use App\Modules\Invoicing\Queries\RecurringInvoices;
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
class UpdateSubscriptionTool extends Tool
{
    protected string $name = 'update_subscription';

    protected string $title = 'Corregge il canone di un sito';

    protected string $description = 'Cambia il canone di un sito dalla prossima fattura in poi: solo i campi indicati, e le righe, se passate, sostituiscono tutte quelle presenti. Le bozze e le fatture già create non cambiano.';

    public function __construct(
        private readonly UpdateRecurringInvoice $update,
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
            'lines' => Lines::schema($schema)->description('Tutte le righe di ogni fattura, non solo quelle cambiate.'),
            'payment_terms_days' => $schema->integer()->min(0)->max(365),
            'frequency' => $schema->string()->enum(array_column(Frequency::cases(), 'value'))->description('Solo finché il canone non ha ancora creato fatture.'),
            'first_invoice_on' => $schema->string()->description('YYYY-MM-DD. Solo finché il canone non ha ancora creato fatture.'),
        ];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate([
            'website_id' => ['required', 'integer'],
            'lines' => ['nullable', 'array', 'min:1', 'max:50'],
            ...Lines::RULES,
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'frequency' => ['nullable', Rule::enum(Frequency::class)],
            'first_invoice_on' => ['nullable', Rules::DATE],
        ], Rules::MESSAGES);

        $website = $this->websites->find(Shape::int($input, 'website_id'))
            ?? throw ValidationException::withMessages(['website_id' => 'Questo sito non esiste.']);
        $schedule = $this->schedules->find($website->subscriptionId ?? 0)
            ?? throw ValidationException::withMessages(['website_id' => 'Questo sito non ha un canone: avvialo con start_subscription.']);

        // Its next invoice goes out without anyone looking at it: a wrong price would too.
        if ($schedule->autoIssue) {
            throw ValidationException::withMessages(['website_id' => 'Questo canone emette le fatture da solo: si modifica dal pannello.']);
        }

        $frequency = Frequency::tryFrom(Shape::string($input, 'frequency')) ?? $schedule->frequency;
        $firstOn = Shape::nullableString($input, 'first_invoice_on');
        $firstOn = $firstOn === null ? $schedule->startedOn : CarbonImmutable::parse($firstOn)->startOfDay();
        $moved = ! $firstOn->isSameDay($schedule->startedOn);

        if ($schedule->lastIssuedOn !== null && ($moved || $frequency !== $schedule->frequency)) {
            throw ValidationException::withMessages(['frequency' => 'Il canone ha già creato fatture: per cambiare cadenza o data, fermalo e avviane uno nuovo.']);
        }
        if ($moved && $firstOn->lessThan(Date::today()->startOfMonth())) {
            throw ValidationException::withMessages(['first_invoice_on' => 'La prima fattura non può essere di un mese già passato.']);
        }

        $updated = $this->update->update($schedule->id, new RecurringInvoiceInput(
            name: $schedule->name,
            contactId: $schedule->contactId,
            frequency: $frequency,
            startedOn: $firstOn,
            lines: isset($input['lines']) ? $this->lines->build($input) : $schedule->lines,
            paymentTermsDays: isset($input['payment_terms_days']) ? Shape::int($input, 'payment_terms_days') : $schedule->paymentTermsDays,
            autoIssue: false,
            notes: $schedule->notes,
        ));

        return Response::structured([
            'website' => Present::website($website),
            'subscription' => Present::subscription($updated),
            'changes' => Changes::between(self::fields($schedule), self::fields($updated)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(RecurringInvoiceData $schedule): array
    {
        return [
            'net' => $schedule->net()->toDecimalString(),
            'lines' => implode('; ', array_map(fn (array $line): string => "{$line['description']} × {$line['quantity']}: {$line['unit_price']}", Lines::present($schedule->lines))),
            'payment_terms_days' => $schedule->paymentTermsDays,
            'frequency' => $schedule->frequency->value,
            'first_invoice_on' => $schedule->startedOn->toDateString(),
        ];
    }
}
