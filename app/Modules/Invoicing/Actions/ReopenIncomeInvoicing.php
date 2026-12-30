<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Actions;

use App\Kernel\Reference;
use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Invoicing\Models\IncomeInvoicing;
use Illuminate\Database\ConnectionInterface;

/**
 * Takes back an outcome marked by mistake: the income is to invoice again.
 */
final readonly class ReopenIncomeInvoicing
{
    public function __construct(
        private ConnectionInterface $db,
        private RecordAuditEntry $audit,
    ) {}

    public function reopen(int $movementId): void
    {
        $this->db->transaction(function () use ($movementId): void {
            $outcome = IncomeInvoicing::query()->lockForUpdate()->firstWhere('movement_id', $movementId);

            if ($outcome === null) {
                return;
            }

            $outcome->delete();
            $this->audit->record('invoicing.income.reopened', Reference::to('cash_movement', $movementId), ['before' => MarkIncomeInvoiced::details($outcome->toData())]);
        });
    }
}
