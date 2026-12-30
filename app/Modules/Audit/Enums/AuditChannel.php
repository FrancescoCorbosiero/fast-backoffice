<?php

declare(strict_types=1);

namespace App\Modules\Audit\Enums;

/**
 * Through what the author acted, when it wasn't the panel. The request that
 * comes through a channel puts it in Laravel's context under CONTEXT_KEY, and
 * every entry written meanwhile carries it.
 */
enum AuditChannel: string
{
    public const string CONTEXT_KEY = 'audit.channel';

    case Assistant = 'assistant';

    public function label(): string
    {
        return match ($this) {
            self::Assistant => 'Claude',
        };
    }
}
