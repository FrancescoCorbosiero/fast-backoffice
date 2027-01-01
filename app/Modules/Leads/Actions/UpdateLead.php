<?php

declare(strict_types=1);

namespace App\Modules\Leads\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Leads\Data\LeadData;
use App\Modules\Leads\Data\LeadInput;
use App\Modules\Leads\Models\Lead;
use Illuminate\Validation\ValidationException;

final readonly class UpdateLead
{
    public function __construct(private RecordAuditEntry $audit) {}

    /**
     * @throws ValidationException
     */
    public function update(int $leadId, LeadInput $input): LeadData
    {
        CreateLead::validate($input);
        $lead = Lead::query()->findOrFail($leadId);
        $lead->fill(CreateLead::attributes($input));
        $fields = array_keys($lead->getDirty());
        $lead->save();

        // The names of the fields: what a lead told the studio stays in the lead.
        if ($fields !== []) {
            $this->audit->record('leads.lead.updated', $lead->toData()->reference(), ['fields' => $fields]);
        }

        return $lead->toData();
    }
}
