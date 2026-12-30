<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Models;

use App\Modules\Invoicing\Data\IncomeInvoicingData;
use App\Modules\Invoicing\Enums\IncomeOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What became of the invoice for an income that has none in the app: issued
 * by hand on the Agenzia's portal, or not due. One row per cash movement,
 * gone with it.
 *
 * @property int $id
 * @property int $movement_id
 * @property IncomeOutcome $outcome
 * @property ?string $number
 * @property ?CarbonImmutable $issued_on
 * @property ?string $reason
 */
class IncomeInvoicing extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'movement_id' => 'integer',
            'outcome' => IncomeOutcome::class,
            'issued_on' => 'immutable_date',
        ];
    }

    public function toData(): IncomeInvoicingData
    {
        return new IncomeInvoicingData($this->movement_id, $this->outcome, $this->number, $this->issued_on, $this->reason);
    }
}
