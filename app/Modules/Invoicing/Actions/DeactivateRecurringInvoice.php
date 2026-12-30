<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Invoicing\Data\RecurringInvoiceData;
use App\Modules\Invoicing\Models\RecurringInvoice;
use Illuminate\Database\ConnectionInterface;

/**
 * The schedule stops issuing; what it issued stays.
 */
final readonly class DeactivateRecurringInvoice
{
    public function __construct(
        private ConnectionInterface $db,
        private RecordAuditEntry $audit,
    ) {}

    public function deactivate(int $recurringInvoiceId): RecurringInvoiceData
    {
        return $this->db->transaction(function () use ($recurringInvoiceId): RecurringInvoiceData {
            $schedule = RecurringInvoice::query()->lockForUpdate()->findOrFail($recurringInvoiceId);
            $wasActive = $schedule->is_active;
            $schedule->forceFill(['is_active' => false])->save();
            $data = $schedule->toData();

            if ($wasActive) {
                $this->audit->record('invoicing.recurring_invoice.stopped', $data->reference(), ['name' => $data->name]);
            }

            return $data;
        });
    }
}
