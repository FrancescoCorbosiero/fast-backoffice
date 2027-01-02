<?php

declare(strict_types=1);

namespace App\Modules\Leads\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $submission_id
 * @property string $outcome
 * @property ?int $lead_id
 * @property CarbonImmutable $received_at
 */
class LeadRequest extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['received_at' => 'immutable_datetime'];
    }
}
