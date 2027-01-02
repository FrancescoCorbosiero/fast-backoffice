<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Support;

/**
 * The formats a tool accepts. An amount like "1.500" is refused rather than
 * guessed: it could be one and a half or fifteen hundred.
 */
final readonly class Rules
{
    public const string AMOUNT = 'regex:/^\d{1,9}([.,]\d{1,2})?$/';

    /** A balance can be below zero. */
    public const string SIGNED_AMOUNT = 'regex:/^-?\d{1,9}([.,]\d{1,2})?$/';

    public const string QUANTITY = 'regex:/^\d{1,6}([.,]\d{1,4})?$/';

    public const string PERCENT = 'regex:/^\d{1,2}([.,]\d{1,2})?$/';

    public const string DATE = 'date_format:Y-m-d';

    public const string CONFIRM_AUTO_RENEW = 'Con un costo, il rinnovo si registra da solo alla scadenza: indica anche auto_renew, dopo aver chiesto al titolare se il registrar rinnova davvero il dominio da solo.';

    public const array MESSAGES = [
        'regex' => 'Il campo :attribute non è un numero leggibile: usa cifre e al massimo due decimali, senza separatore delle migliaia (es. "1500.00").',
        'required_without' => 'Il campo :attribute serve quando si crea un nuovo elemento.',
        'date_format' => 'Il campo :attribute è una data nel formato :format.',
    ];

    /**
     * Fields that can be changed but not emptied: an empty string means the
     * same as leaving them out.
     *
     * @param  array<array-key, mixed>  $input
     * @param  list<string>  $fields
     * @return array<array-key, mixed>
     */
    public static function withoutBlank(array $input, array $fields): array
    {
        foreach ($fields as $field) {
            if (($input[$field] ?? null) === '') {
                unset($input[$field]);
            }
        }

        return $input;
    }
}
