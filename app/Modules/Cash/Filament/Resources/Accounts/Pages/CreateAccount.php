<?php

declare(strict_types=1);

namespace App\Modules\Cash\Filament\Resources\Accounts\Pages;

use App\Modules\Cash\Actions\SaveAccount;
use App\Modules\Cash\Data\AccountInput;
use App\Modules\Cash\Filament\Resources\Accounts\AccountResource;
use App\Modules\Cash\Models\Account;
use App\Support\Filament\FormErrors;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateAccount extends CreateRecord
{
    protected static string $resource = AccountResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $account = app(SaveAccount::class)->save(AccountInput::fromArray($data));
        } catch (ValidationException $exception) {
            FormErrors::onSchema($this->form, $exception);
        }

        return Account::query()->findOrFail($account->id);
    }

    protected function getRedirectUrl(): string
    {
        return AccountResource::getUrl('index');
    }
}
