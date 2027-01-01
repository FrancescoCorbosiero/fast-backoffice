<?php

declare(strict_types=1);

namespace App\Modules\Cash\Filament\Resources\RecurringExpenses\Pages;

use App\Modules\Cash\Actions\SaveRecurringExpense;
use App\Modules\Cash\Data\RecurringExpenseInput;
use App\Modules\Cash\Filament\Resources\RecurringExpenses\RecurringExpenseResource;
use App\Modules\Cash\Models\RecurringExpense;
use App\Support\Filament\FormErrors;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateRecurringExpense extends CreateRecord
{
    protected static string $resource = RecurringExpenseResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $expense = app(SaveRecurringExpense::class)->save(RecurringExpenseInput::fromArray($data));
        } catch (ValidationException $exception) {
            FormErrors::onSchema($this->form, $exception);
        }

        return RecurringExpense::query()->findOrFail($expense->id);
    }

    protected function getRedirectUrl(): string
    {
        return RecurringExpenseResource::getUrl('index');
    }
}
