<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Modules\Assistant\Support\Present;
use App\Modules\Assistant\Support\Rules;
use App\Modules\Invoicing\Queries\RecurringInvoices;
use App\Modules\Websites\Actions\StopSubscription;
use App\Modules\Websites\Queries\Websites;
use App\Support\Shape;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive(false)]
class StopSubscriptionTool extends Tool
{
    protected string $name = 'stop_subscription';

    protected string $title = 'Ferma il canone di un sito';

    protected string $description = 'Ferma il canone di un sito: non crea più fatture. Le bozze e le fatture già create restano. Si può riavviare con start_subscription. Fermalo solo se il titolare lo chiede.';

    public function __construct(
        private readonly StopSubscription $stop,
        private readonly Websites $websites,
        private readonly RecurringInvoices $schedules,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['website_id' => $schema->integer()->description('Id del sito, da contact_overview.')->required()];
    }

    public function handle(Request $request): ResponseFactory
    {
        $input = $request->validate(['website_id' => ['required', 'integer']], Rules::MESSAGES);

        $website = $this->websites->find(Shape::int($input, 'website_id'))
            ?? throw ValidationException::withMessages(['website_id' => 'Questo sito non esiste.']);
        $scheduleId = $website->subscriptionId
            ?? throw ValidationException::withMessages(['website_id' => 'Questo sito non ha un canone.']);

        $website = $this->stop->stop($website->id);
        $schedule = $this->schedules->find($scheduleId);

        return Response::structured([
            'website' => Present::website($website),
            'stopped_subscription' => $schedule === null ? null : Present::subscription($schedule),
        ]);
    }
}
