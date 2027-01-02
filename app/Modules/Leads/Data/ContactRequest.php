<?php

declare(strict_types=1);

namespace App\Modules\Leads\Data;

use App\Support\Shape;
use Illuminate\Validation\ValidationException;

/**
 * What someone wrote in a contact form of one of the studio's sites
 * (docs/leads-webhook.md). Long texts are cut rather than refused: the
 * person has already left the page.
 */
final readonly class ContactRequest
{
    /**
     * @param  array<string, string>  $details  label → answer
     * @param  bool  $isBot  the field that people don't see was filled in
     */
    public function __construct(
        public string $submissionId,
        public string $site,
        public string $name,
        public string $email,
        public string $message,
        public ?string $phone = null,
        public ?string $company = null,
        public array $details = [],
        public bool $isBot = false,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws ValidationException
     */
    public static function fromArray(array $data): self
    {
        $required = [];
        foreach (['submission_id' => 100, 'site' => 50, 'name' => 120, 'email' => 190, 'message' => 10_000] as $field => $length) {
            $value = self::text($data, $field, $length);
            if ($value === null) {
                throw ValidationException::withMessages([$field => "Missing: {$field}."]);
            }
            $required[$field] = $value;
        }

        $details = [];
        $given = is_array($data['details'] ?? null) ? $data['details'] : [];
        foreach (array_slice(array_keys($given), 0, 20) as $label) {
            $answer = self::text($given, $label, 500);
            if ($answer !== null) {
                $details[mb_substr((string) $label, 0, 60)] = $answer;
            }
        }

        return new self(
            submissionId: $required['submission_id'],
            site: $required['site'],
            name: (string) preg_replace('/\s+/u', ' ', $required['name']),
            email: mb_strtolower($required['email']),
            message: $required['message'],
            phone: self::text($data, 'phone', 40),
            company: self::text($data, 'company', 160),
            details: $details,
            isBot: self::text($data, 'honeypot', 10) !== null,
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function text(array $data, string|int $key, int $length): ?string
    {
        $text = trim((string) Shape::nullableString([(string) $key => $data[$key] ?? null], (string) $key));

        return $text === '' ? null : mb_substr($text, 0, $length);
    }
}
