<?php

declare(strict_types=1);

namespace App\Modules\Journal\Models;

use App\Modules\Journal\Data\EntryData;
use App\Modules\Journal\Database\Factories\JournalEntryFactory;
use App\Modules\Journal\Enums\EntryKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property EntryKind $kind
 * @property CarbonImmutable $occurred_on
 * @property string $text
 * @property ?int $contact_id
 * @property ?int $website_id
 */
class JournalEntry extends Model
{
    /** @use HasFactory<JournalEntryFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['kind' => EntryKind::class, 'occurred_on' => 'immutable_date'];
    }

    protected static function newFactory(): JournalEntryFactory
    {
        return JournalEntryFactory::new();
    }

    public function toData(): EntryData
    {
        return new EntryData($this->id, $this->kind, $this->occurred_on, $this->text, $this->contact_id, $this->website_id);
    }
}
