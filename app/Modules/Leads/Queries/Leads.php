<?php

declare(strict_types=1);

namespace App\Modules\Leads\Queries;

use App\Modules\Leads\Data\LeadData;
use App\Modules\Leads\Data\LeadInput;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final readonly class Leads
{
    public function find(int $id): ?LeadData
    {
        return Lead::query()->find($id)?->toData();
    }

    /**
     * @return list<LeadData> oldest first
     */
    public function open(): array
    {
        return $this->map(Lead::query()->open()->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /**
     * Open leads whose follow-up is on or before today, oldest follow-up first.
     *
     * @return list<LeadData>
     */
    public function followUpsDue(CarbonImmutable $today): array
    {
        return $this->map(Lead::query()->open()->whereNotNull('next_follow_up_on')->where('next_follow_up_on', '<=', $today->startOfDay()->toDateString())->orderBy('next_follow_up_on')->orderBy('id')->get()->all());
    }

    /**
     * Who to call back first, then those with no date, oldest first.
     *
     * @param  list<LeadStatus>  $statuses
     * @param  ?CarbonImmutable  $dueBy  only follow-ups on or before this day
     * @param  ?string  $term  part of the name, company, email, phone or notes
     * @return list<LeadData>
     */
    public function search(array $statuses, ?string $source = null, ?CarbonImmutable $dueBy = null, ?string $term = null, int $limit = 100): array
    {
        $query = Lead::query()->whereIn('status', array_map(fn (LeadStatus $s): string => $s->value, $statuses))
            ->when($source !== null, fn (Builder $query) => $query->whereRaw('lower(source) = ?', [mb_strtolower(trim((string) $source))]))
            ->when($dueBy !== null, fn (Builder $query) => $query->where('next_follow_up_on', '<=', $dueBy?->toDateString()))
            ->when($term !== null, function (Builder $query) use ($term): void {
                $like = '%'.addcslashes(trim((string) $term), '%_\\').'%';
                $query->where(function (Builder $query) use ($like): void {
                    foreach (['name', 'company', 'email', 'phone', 'notes'] as $column) {
                        $query->orWhere($column, 'ilike', $like);
                    }
                });
            })
            ->orderByRaw('next_follow_up_on asc nulls last')->orderBy('id')->limit($limit);

        return $this->map($query->get()->all());
    }

    /**
     * Where the leads came from, as it was written each time.
     *
     * @return array<string, int> source → count, by name
     */
    public function sources(): array
    {
        $sources = [];
        foreach (Lead::query()->whereNotNull('source')->orderBy('source')->pluck('source')->all() as $source) {
            if (is_string($source)) {
                $sources[$source] = ($sources[$source] ?? 0) + 1;
            }
        }

        return $sources;
    }

    /**
     * A lead that looks like the same one: same email, same phone however
     * it is written, or same name without two different companies.
     */
    public function sameAs(LeadInput $input): ?LeadData
    {
        $phone = mb_substr((string) preg_replace('/\D/', '', (string) $input->phone), -9);

        return Lead::query()->where(function (Builder $query) use ($input, $phone): void {
            $query->where(function (Builder $query) use ($input): void {
                $query->whereRaw('lower(name) = ?', [mb_strtolower($input->name)]);
                if ($input->company !== null) {
                    $query->whereRaw('(company is null or lower(company) = ?)', [mb_strtolower($input->company)]);
                }
            });
            if ($input->email !== null) {
                $query->orWhereRaw('lower(email) = ?', [$input->email]);
            }
            if ($phone !== '') {
                $query->orWhereRaw("right(regexp_replace(phone, '\D', '', 'g'), 9) = ?", [$phone]);
            }
        })->orderBy('id')->first()?->toData();
    }

    /**
     * How many leads sit in each status, in one query.
     *
     * @return array<string, int> status value → count
     */
    public function pipeline(): array
    {
        $counts = [];
        foreach (LeadStatus::cases() as $status) {
            $counts[$status->value] = 0;
        }

        foreach (Lead::query()->selectRaw('status, count(*) as n')->groupBy('status')->get() as $row) {
            $status = $row->getAttribute('status');
            $n = $row->getAttribute('n');
            if ($status instanceof LeadStatus && is_numeric($n)) {
                $counts[$status->value] = (int) $n;
            }
        }

        return $counts;
    }

    /**
     * @return list<LeadData>
     */
    public function forContact(int $contactId): array
    {
        return $this->map(Lead::query()->where('contact_id', $contactId)->orderByDesc('id')->get()->all());
    }

    /**
     * @param  array<int, Lead>  $leads
     * @return list<LeadData>
     */
    private function map(array $leads): array
    {
        return array_values(array_map(fn (Lead $lead): LeadData => $lead->toData(), $leads));
    }
}
