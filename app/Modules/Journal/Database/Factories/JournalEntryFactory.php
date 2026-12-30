<?php

declare(strict_types=1);

namespace App\Modules\Journal\Database\Factories;

use App\Modules\Journal\Enums\EntryKind;
use App\Modules\Journal\Models\JournalEntry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Date;

/**
 * @extends Factory<JournalEntry>
 */
class JournalEntryFactory extends Factory
{
    protected $model = JournalEntry::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kind' => EntryKind::Work,
            'occurred_on' => Date::today(),
            'text' => 'Aggiornata la pagina '.fake()->unique()->numberBetween(1, 99_999),
        ];
    }

    public function monologue(string $text): self
    {
        return $this->state(['kind' => EntryKind::Monologue, 'text' => $text]);
    }
}
