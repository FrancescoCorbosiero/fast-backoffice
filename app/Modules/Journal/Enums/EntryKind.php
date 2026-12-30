<?php

declare(strict_types=1);

namespace App\Modules\Journal\Enums;

enum EntryKind: string
{
    case Work = 'work';
    case Call = 'call';
    case Decision = 'decision';
    /** Still to do. Once done it becomes one of the kinds above, on the day it was done. */
    case Todo = 'todo';
    /** The owner thinking aloud, kept whole and private: never linked to a client or a website, never in a report. */
    case Monologue = 'monologue';

    public function label(): string
    {
        return match ($this) {
            self::Work => 'Lavoro',
            self::Call => 'Telefonata',
            self::Decision => 'Decisione',
            self::Todo => 'Da fare',
            self::Monologue => 'Monologo',
        };
    }

    /**
     * A monologue may be long: about an hour of speech, and still one
     * answer of the connector.
     */
    public function maxLength(): int
    {
        return $this === self::Monologue ? 50_000 : 2_000;
    }

    /**
     * What happened, as the month's report tells it.
     *
     * @return list<self>
     */
    public static function done(): array
    {
        return [self::Work, self::Call, self::Decision];
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
