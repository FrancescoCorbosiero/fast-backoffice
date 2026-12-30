<?php

declare(strict_types=1);

namespace App\Modules\Cash\Actions;

use App\Kernel\Reference;
use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Cash\Data\AccountData;
use App\Modules\Cash\Data\AccountInput;
use App\Modules\Cash\Models\Account;
use App\Modules\Cash\Models\Movement;
use App\Modules\Cash\Queries\Accounts;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Opens an account in the books, or corrects one. An account is never
 * deleted: it is switched off.
 */
final readonly class SaveAccount
{
    public function __construct(
        private ConnectionInterface $db,
        private Accounts $accounts,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function save(AccountInput $input, ?int $accountId = null): AccountData
    {
        return $this->db->transaction(function () use ($input, $accountId): AccountData {
            $account = $accountId === null ? new Account : Account::query()->lockForUpdate()->findOrFail($accountId);
            $this->validate($input, $account);

            $openingBefore = $account->exists ? $account->openingBalance()->toDecimalString() : null;
            $account->fill([
                'name' => $input->name,
                'type' => $input->type,
                'iban' => $input->iban,
                'currency' => $input->openingBalance->currency,
                'opening_balance_cents' => $input->openingBalance->cents,
                'opened_on' => $input->openedOn->toDateString(),
                'is_active' => $input->isActive,
                'sort' => $input->sort ?? $account->sort ?? 0,
            ]);
            $changed = array_keys($account->getDirty());
            $account->save();

            $reference = Reference::to('cash_account', $account->id);
            $opening = $input->openingBalance->toDecimalString();

            if ($openingBefore === null) {
                $this->audit->record('cash.account.created', $reference, ['name' => $input->name, 'opening_balance' => $opening]);
            } elseif ($changed !== []) {
                $this->audit->record('cash.account.updated', $reference, ['changed' => $changed, 'opening_balance_before' => $openingBefore, 'opening_balance_after' => $opening]);
            }

            return $this->accounts->find($account->id) ?? throw new LogicException('The account was just saved.');
        });
    }

    private function validate(AccountInput $input, Account $account): void
    {
        $errors = [];

        if ($input->name === '' || mb_strlen($input->name) > 60) {
            $errors['name'] = 'Dai al conto un nome, al massimo di 60 caratteri.';
        }
        if ($input->iban !== null && ! self::isIban($input->iban)) {
            $errors['iban'] = 'L\'IBAN non è valido.';
        }

        if ($account->exists) {
            $first = Movement::query()->where('account_id', $account->id)->orderBy('occurred_on')->first();

            if ($first !== null && $first->occurred_on->lessThan($input->openedOn)) {
                $errors['opened_on'] = "Il conto ha già movimenti dal {$first->occurred_on->format('d/m/Y')}.";
            }
            if ($first !== null && $account->currency !== $input->openingBalance->currency) {
                $errors['currency'] = 'Il conto ha già movimenti: la valuta non cambia più.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * The shape, and the ISO 13616 check digits.
     */
    private static function isIban(string $iban): bool
    {
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1) {
            return false;
        }

        $remainder = 0;
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $character) {
            foreach (str_split(ctype_digit($character) ? $character : (string) (ord($character) - 55)) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % 97;
            }
        }

        return $remainder === 1;
    }
}
