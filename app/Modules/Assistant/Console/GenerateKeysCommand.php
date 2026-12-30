<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Console;

use Illuminate\Console\Command;

/**
 * Prints the key pair that signs the connector's tokens, as the two lines
 * .env.production needs. Nothing is stored.
 */
class GenerateKeysCommand extends Command
{
    protected $signature = 'assistant:keys';

    protected $description = 'Print a new key pair for the assistant\'s connector, ready for .env.production';

    public function handle(): int
    {
        $key = openssl_pkey_new(['private_key_bits' => 4096, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($key === false || $details === false || ! openssl_pkey_export($key, $private) || ! is_string($private) || ! is_string($details['key'] ?? null)) {
            $this->error('OpenSSL could not create the keys.');

            return self::FAILURE;
        }

        $this->line("PASSPORT_PRIVATE_KEY='".self::oneLine($private)."'");
        $this->line("PASSPORT_PUBLIC_KEY='".self::oneLine($details['key'])."'");

        return self::SUCCESS;
    }

    private static function oneLine(string $pem): string
    {
        return str_replace("\n", '\n', trim($pem));
    }
}
