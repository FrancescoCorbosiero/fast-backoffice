<?php

declare(strict_types=1);

namespace App\Modules\Cash\Actions;

use App\Kernel\Reference;
use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Cash\Data\CategoryData;
use App\Modules\Cash\Enums\CategoryKind;
use App\Modules\Cash\Models\Category;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

final readonly class CreateCategory
{
    public function __construct(
        private ConnectionInterface $db,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function create(string $name, CategoryKind $kind): CategoryData
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => 'Dai alla categoria un nome, al massimo di 60 caratteri.']);
        }
        if (Category::query()->where('kind', $kind->value)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => "La categoria «{$name}» esiste già."]);
        }

        return $this->db->transaction(function () use ($name, $kind): CategoryData {
            $data = Category::query()->create(['name' => $name, 'kind' => $kind, 'is_active' => true])->toData();
            $this->audit->record('cash.category.created', Reference::to('cash_category', $data->id), ['name' => $data->name, 'kind' => $kind->value]);

            return $data;
        });
    }
}
