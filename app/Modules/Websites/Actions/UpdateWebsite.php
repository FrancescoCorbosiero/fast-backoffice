<?php

declare(strict_types=1);

namespace App\Modules\Websites\Actions;

use App\Modules\Audit\Actions\RecordAuditEntry;
use App\Modules\Websites\Data\WebsiteData;
use App\Modules\Websites\Data\WebsiteInput;
use App\Modules\Websites\Models\Website;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;

final readonly class UpdateWebsite
{
    public function __construct(
        private ConnectionInterface $db,
        private CreateWebsite $create,
        private RecordAuditEntry $audit,
    ) {}

    /**
     * @throws ValidationException
     */
    public function update(int $websiteId, WebsiteInput $input): WebsiteData
    {
        $this->create->validate($input, $websiteId);
        $website = Website::query()->findOrFail($websiteId);
        $attributes = CreateWebsite::attributes($input);

        // The anchor of the hosting cadence survives edits that don't move the renewal date.
        if ($input->hostingStartedOn === null && $website->hosting_started_on !== null && $website->hosting_renews_on?->toDateString() === $input->hostingRenewsOn?->toDateString()) {
            $attributes['hosting_started_on'] = $website->hosting_started_on->toDateString();
        }

        return $this->db->transaction(function () use ($website, $attributes): WebsiteData {
            $website->fill($attributes);
            $changed = array_keys($website->getDirty());
            $website->save();
            $data = $website->toData();

            if ($changed !== []) {
                $this->audit->record('websites.website.updated', $data->reference(), ['name' => $data->name, 'changed' => $changed]);
            }

            return $data;
        });
    }
}
