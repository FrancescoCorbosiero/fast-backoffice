<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Console;

use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;

/**
 * Cuts Claude off at once: every token, code and registered client goes.
 * Connecting again asks the owner to sign in and approve.
 */
class DisconnectCommand extends Command
{
    protected $signature = 'assistant:disconnect';

    protected $description = 'Revoke every access the assistant\'s connector was given';

    public function handle(ConnectionInterface $db): int
    {
        $tokens = $db->transaction(function () use ($db): int {
            $db->table('oauth_refresh_tokens')->delete();
            $db->table('oauth_auth_codes')->delete();
            $tokens = $db->table('oauth_access_tokens')->delete();
            $db->table('oauth_clients')->delete();

            return $tokens;
        });

        $this->info("Disconnected: {$tokens} token(s) revoked.");

        return self::SUCCESS;
    }
}
