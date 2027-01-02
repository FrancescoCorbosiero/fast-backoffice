<?php

declare(strict_types=1);

namespace App\Modules\Leads\Integrations;

use App\Modules\Leads\Data\LeadData;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The owner's morning reminder: who to call back, with what it takes to do
 * it. The notes stay in the back office, one link away.
 */
final class FollowUpsDue extends Mailable
{
    /**
     * @param  non-empty-list<LeadData>  $leads
     */
    public function __construct(
        public readonly array $leads,
        public readonly CarbonImmutable $today,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: count($this->leads) === 1
            ? "Da risentire: {$this->leads[0]->title()}"
            : count($this->leads).' contatti da risentire');
    }

    public function content(): Content
    {
        return new Content(view: 'leads.mail.follow-ups', text: 'leads.mail.follow-ups-text', with: [
            'rows' => array_map(fn (LeadData $lead): array => [
                'title' => $lead->title(),
                'when' => $lead->nextFollowUpOn === null || $lead->nextFollowUpOn->isSameDay($this->today) ? 'oggi' : 'dal '.$lead->nextFollowUpOn->format('d/m/Y'),
                'reach' => implode(' · ', array_filter([$lead->phone, $lead->email])),
                'url' => url("/admin/leads/{$lead->id}"),
            ], $this->leads),
        ]);
    }
}
