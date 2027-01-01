<?php

declare(strict_types=1);

namespace App\Modules\Leads\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Leads\Data\LeadData;
use App\Modules\Leads\Data\LeadInput;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use Illuminate\Validation\ValidationException;

final readonly class CreateLead
{
    public function __construct(private RecordAuditEntry $audit) {}

    /**
     * @throws ValidationException
     */
    public function create(LeadInput $input): LeadData
    {
        self::validate($input);

        $lead = Lead::query()->create([...self::attributes($input), 'status' => LeadStatus::New])->toData();
        $this->audit->record('leads.lead.created', $lead->reference(), ['name' => $lead->title(), 'source' => $lead->source]);

        return $lead;
    }

    /**
     * @throws ValidationException
     */
    public static function validate(LeadInput $input): void
    {
        $errors = [];
        if ($input->name === '') {
            $errors['name'] = 'Chi è il contatto?';
        }
        if ($input->email !== null && filter_var($input->email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Non è un indirizzo email valido.';
        }
        if ($input->estimatedValue !== null && $input->estimatedValue->isNegative()) {
            $errors['estimated_value'] = 'Il valore non può essere negativo.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function attributes(LeadInput $input): array
    {
        return [
            'name' => $input->name,
            'company' => $input->company,
            'email' => $input->email,
            'phone' => $input->phone,
            'source' => $input->source,
            'estimated_value_cents' => $input->estimatedValue?->cents,
            'currency' => $input->estimatedValue->currency ?? 'EUR',
            'next_follow_up_on' => $input->nextFollowUpOn?->toDateString(),
            'notes' => $input->notes,
        ];
    }
}
