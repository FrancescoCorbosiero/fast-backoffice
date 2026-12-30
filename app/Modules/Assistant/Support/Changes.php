<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Support;

use App\Support\Shape;

/**
 * How an edit through Claude works: only the fields that were passed change,
 * an empty string clears one, and the answer says what each was before, so a
 * wrong edit can be put back from the conversation.
 */
final readonly class Changes
{
    /**
     * @param  array<string, mixed>  $current
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    public static function merge(array $current, array $given): array
    {
        return [...$current, ...array_filter(array_intersect_key($given, $current), fn (mixed $value): bool => $value !== null)];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{field: string, before: ?string, after: ?string}>
     */
    public static function between(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $field => $value) {
            if (($before[$field] ?? null) !== $value) {
                $changes[] = ['field' => $field, 'before' => self::text($before, $field), 'after' => self::text($after, $field)];
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function text(array $values, string $field): ?string
    {
        $value = $values[$field] ?? null;

        return is_bool($value) ? ($value ? 'sì' : 'no') : Shape::nullableString($values, $field);
    }
}
