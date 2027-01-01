<?php

declare(strict_types=1);

namespace App\Modules\Contacts;

use App\Modules\Contacts\Data\ContactInput;
use App\Modules\Contacts\Enums\ContactRole;
use App\Modules\Contacts\Models\Contact;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The short code that stands for a client in an invoice number
 * (design.md §5.2). Every client has one: taken from the name unless the
 * owner chose it, and never lost once assigned.
 */
final class ClientCodes
{
    /** No digits: the progressive has to be readable back from the number. */
    public const string PATTERN = '/^[A-Z]{2,5}$/D';

    /** Legal forms and joining words, which tell no client from another. */
    private const array IGNORED = ['srl', 'srls', 'spa', 'sas', 'snc', 'ss', 'scarl', 'sapa', 'asd', 'ssd', 'aps', 'di', 'de', 'del', 'della', 'dei', 'e', 'il', 'la', 'lo', 'le', 'i', 'gli', 'and', 'the'];

    public function for(ContactInput $input, ?string $current = null): ?string
    {
        return $input->code ?? $current ?? (in_array(ContactRole::Client, $input->roles, true) ? $this->free($input->displayName()) : null);
    }

    private function free(string $name): string
    {
        $taken = Contact::query()->live()->whereNotNull('code')->pluck('code')->all();

        return self::pick($name, array_values(array_filter($taken, is_string(...))));
    }

    /**
     * The first code for the name that nobody has: "Grande Bottega Verde" →
     * GBV, "Mario Rossi" → MRO, "Bellavista" → BEL; then the same with
     * another last letter, then with one more.
     *
     * @param  list<string>  $taken
     */
    public static function pick(string $name, array $taken): string
    {
        $words = self::words($name);
        $letters = implode('', $words);
        $base = str_pad(substr(match (count($words)) {
            0 => '',
            1 => $words[0],
            2 => $words[0][0].$words[1],
            default => $words[0][0].$words[1][0].$words[2][0],
        }, 0, 3), 3, 'X');

        $endings = [...str_split($letters.'X'), ...range('A', 'Z')];
        $candidates = [
            $base,
            ...array_map(fn (string $letter): string => substr($base, 0, 2).$letter, $endings),
            ...array_map(fn (string $letter): string => $base.$letter, $endings),
        ];
        foreach (range('A', 'Z') as $first) {
            foreach (range('A', 'Z') as $second) {
                $candidates[] = $base.$first.$second;
            }
        }

        foreach ($candidates as $candidate) {
            if (! in_array($candidate, $taken, true)) {
                return $candidate;
            }
        }

        throw new RuntimeException("No free client code for \"{$name}\".");
    }

    /**
     * @return list<string> upper case, letters only
     */
    private static function words(string $name): array
    {
        $plain = str_replace('.', '', strtolower(Str::ascii($name)));
        $words = array_values(array_filter(preg_split('/[^a-z]+/', $plain) ?: [], fn (string $word): bool => $word !== ''));
        $telling = array_values(array_filter($words, fn (string $word): bool => ! in_array($word, self::IGNORED, true)));

        return array_map(strtoupper(...), $telling === [] ? $words : $telling);
    }
}
