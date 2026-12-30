<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Mcp\Tools;

use App\Kernel\Money\Money;
use App\Modules\Assistant\Data\LateCustomer;
use App\Modules\Assistant\Data\LateDocument;
use App\Modules\Assistant\Queries\LateCustomers;
use App\Modules\Assistant\Support\Present;
use Illuminate\Support\Facades\Date;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LatePaymentsTool extends Tool
{
    protected string $name = 'late_payments';

    protected string $title = 'Clienti in ritardo';

    protected string $description = 'Chi è in ritardo coi pagamenti oggi: fatture e richieste di pagamento scadute, raggruppate per cliente, con giorni di ritardo e importo residuo.';

    public function __construct(private readonly LateCustomers $late) {}

    public function handle(Request $request): ResponseFactory
    {
        $late = $this->late->on(Date::today());

        return Response::structured([
            'today' => Date::today()->toDateString(),
            'total_outstanding' => Present::money(Money::sum(array_map(fn (LateCustomer $customer): Money => $customer->outstanding, $late))),
            'customers' => array_map(fn (LateCustomer $customer): array => [
                'contact_id' => $customer->contactId,
                'name' => $customer->name,
                'email' => $customer->email,
                'phone' => $customer->phone,
                'outstanding' => Present::money($customer->outstanding),
                'documents' => array_map(fn (LateDocument $document): array => [
                    'title' => $document->title,
                    'due_on' => $document->dueOn->toDateString(),
                    'days_late' => $document->daysLate,
                    'outstanding' => Present::money($document->outstanding),
                    'url' => Present::link($document->reference),
                ], $customer->documents),
            ], $late),
        ]);
    }
}
