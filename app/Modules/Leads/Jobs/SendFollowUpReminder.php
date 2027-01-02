<?php

declare(strict_types=1);

namespace App\Modules\Leads\Jobs;

use App\Models\User;
use App\Modules\Leads\Integrations\FollowUpsDue;
use App\Modules\Leads\Queries\Leads;
use App\Modules\Scheduling\Contracts\ScheduledJob;
use App\Modules\Scheduling\Data\JobResult;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Support\Facades\Date;

/**
 * Every morning, one email with the leads to call back today or already
 * late; none when there is nobody. It comes back every day until the lead
 * gets another date or is closed. Sent now and not queued, so a provider's
 * refusal is this run's outcome.
 */
final readonly class SendFollowUpReminder implements ScheduledJob
{
    public function __construct(
        private Leads $leads,
        private MailFactory $mail,
        private Config $config,
    ) {}

    public function key(): string
    {
        return 'leads.follow-ups';
    }

    public function label(): string
    {
        return 'Lead da risentire';
    }

    public function description(): string
    {
        return 'Manda al titolare un\'email con i lead da risentire oggi o in ritardo, solo se ce ne sono.';
    }

    public function defaultCron(): string
    {
        return '30 7 * * *';
    }

    public function run(): JobResult
    {
        $today = Date::today();
        $due = $this->leads->followUpsDue($today);

        if ($due === []) {
            return JobResult::success('Nessuno da risentire: nessuna email.');
        }

        $owner = User::query()->orderBy('id')->first();
        if ($owner === null) {
            return JobResult::failure('Manca il titolare: nessuno a cui scrivere.');
        }

        $mailer = $this->config->string('mail.default');
        $this->mail->mailer($mailer)->to($owner->email)->send(new FollowUpsDue($due, $today));

        return JobResult::success(sprintf('Email inviata a %s con il mailer %s. Da risentire: %d.', $owner->email, $mailer, count($due)));
    }
}
