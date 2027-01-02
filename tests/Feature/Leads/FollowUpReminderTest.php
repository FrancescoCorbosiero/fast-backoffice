<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Integrations\FollowUpsDue;
use App\Modules\Leads\Jobs\SendFollowUpReminder;
use App\Modules\Leads\Models\Lead;
use App\Modules\Scheduling\Actions\RunJob;
use App\Modules\Scheduling\Enums\RunTrigger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-04 07:30'));
    User::factory()->create(['email' => 'owner@studio.test']);
    Mail::fake();
    $this->run = fn () => app(SendFollowUpReminder::class)->run();
});

it('writes to the owner who to call back, late ones first', function (): void {
    $today = Lead::factory()->create(['name' => "Anna D'Oro", 'company' => null, 'next_follow_up_on' => '2027-01-04', 'notes' => 'Cosa riservata']);
    Lead::factory()->create(['name' => 'In ritardo', 'company' => 'Bar & Co', 'phone' => null, 'email' => null, 'status' => LeadStatus::Contacted, 'next_follow_up_on' => '2026-12-30']);
    Lead::factory()->create(['name' => 'Domani', 'next_follow_up_on' => '2027-01-05']);

    expect(($this->run)()->succeeded())->toBeTrue();

    Mail::assertSentCount(1);
    Mail::assertSent(FollowUpsDue::class, function (FollowUpsDue $mail) use ($today): bool {
        $mail->assertTo('owner@studio.test');
        $mail->assertHasSubject('2 contatti da risentire');
        $mail->assertSeeInOrderInText(['In ritardo · Bar & Co (dal 30/12/2026)', "Anna D'Oro (oggi)", '+39 333 0000000 · giulia@verdi.example', url("/admin/leads/{$today->id}")]);
        $mail->assertSeeInOrderInHtml(['In ritardo', 'dal 30/12/2026', "Anna D'Oro"]);
        $mail->assertDontSeeInText('Domani');
        $mail->assertDontSeeInText('Cosa riservata');

        return true;
    });
});

it('names the only one in the subject', function (): void {
    Lead::factory()->create(['next_follow_up_on' => '2027-01-04']);
    ($this->run)();

    Mail::assertSent(FollowUpsDue::class, fn (FollowUpsDue $mail): bool => $mail->hasSubject('Da risentire: Giulia Verdi · Fioreria Verdi'));
});

it('sends nothing when there is nobody to call back', function (): void {
    Lead::factory()->create(['next_follow_up_on' => null]);
    Lead::factory()->create(['status' => LeadStatus::Lost, 'next_follow_up_on' => '2027-01-01']);

    expect(($this->run)()->succeeded())->toBeTrue();
    Mail::assertNothingSent();
});

it('is a scheduled job, and fails when the email cannot leave', function (): void {
    Lead::factory()->create(['next_follow_up_on' => '2027-01-04']);
    expect(app(RunJob::class)->run('leads.follow-ups', RunTrigger::Manual)->exitCode)->toBe(0);

    User::query()->delete();
    expect(app(RunJob::class)->run('leads.follow-ups', RunTrigger::Manual)->exitCode)->toBe(1);
});
