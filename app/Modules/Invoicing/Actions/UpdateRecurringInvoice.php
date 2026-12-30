<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Invoicing\Data\LineInput;
use App\Modules\Invoicing\Data\RecurringInvoiceData;
use App\Modules\Invoicing\Data\RecurringInvoiceInput;
use App\Modules\Invoicing\DocumentContext;
use App\Modules\Invoicing\Models\RecurringInvoice;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

/**
 * Changes a schedule from its next cycle on: the invoices and drafts it
 * already made keep what they say.
 */
final readonly class UpdateRecurringInvoice
{
    public function __construct(
        private ConnectionInterface $db,
        private DocumentContext $context,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function update(int $recurringInvoiceId, RecurringInvoiceInput $input, ?bool $isActive = null): RecurringInvoiceData
    {
        CreateDraft::validateLines($input->lines);
        $this->context->customer($input->contactId);

        if (trim($input->name) === '') {
            throw ValidationException::withMessages(['name' => 'Dai un nome alla ricorrenza.']);
        }

        return $this->db->transaction(function () use ($recurringInvoiceId, $input, $isActive): RecurringInvoiceData {
            $schedule = RecurringInvoice::query()->lockForUpdate()->findOrFail($recurringInvoiceId);
            $before = $schedule->toData();

            $schedule->fill([
                'name' => trim($input->name),
                'contact_id' => $input->contactId,
                'frequency' => $input->frequency,
                'started_on' => $input->startedOn->toDateString(),
                'lines' => array_map(fn (LineInput $line): array => $line->toArray(), $input->lines),
                'payment_terms_days' => $input->paymentTermsDays ?? $schedule->payment_terms_days,
                'auto_issue' => $input->autoIssue,
                'is_active' => $isActive ?? $schedule->is_active,
                'notes' => $input->notes,
            ]);

            // A schedule that hasn't issued yet follows its new first date.
            if ($schedule->last_issued_on === null) {
                $schedule->fill(['next_issue_on' => $input->startedOn->toDateString()]);
            }

            $changed = array_keys($schedule->getDirty());
            $schedule->save();
            $data = $schedule->toData();

            if ($changed !== []) {
                $this->audit->record('invoicing.recurring_invoice.updated', $data->reference(), [
                    'name' => $data->name,
                    'changed' => $changed,
                    'net_before' => $before->net()->toDecimalString(),
                    'net_after' => $data->net()->toDecimalString(),
                ]);
            }

            return $data;
        });
    }
}
