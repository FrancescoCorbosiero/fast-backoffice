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

    public const string QUANTITY = 'regex:/^\d{1,6}([.,]\d{1,4})?$/';

    public const string PERCENT = 'regex:/^\d{1,2}([.,]\d{1,2})?$/';

    public const string DATE = 'date_format:Y-m-d';

    public const array MESSAGES = [
        'regex' => 'Il campo :attribute non è un numero leggibile: usa cifre e al massimo due decimali, senza separatore delle migliaia (es. "1500.00").',
        'date_format' => 'Il campo :attribute è una data nel formato :format.',
    ];
}
