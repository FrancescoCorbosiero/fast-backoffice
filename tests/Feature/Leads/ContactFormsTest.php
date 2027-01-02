<?php

declare(strict_types=1);

use App\Modules\Contacts\Models\Contact;
use App\Modules\Leads\Actions\ConvertLead;
use App\Modules\Leads\Data\ConversionInput;
use App\Modules\Leads\Data\LeadInput;
use App\Modules\Leads\Enums\LeadStatus;
use App\Modules\Leads\Models\Lead;
use App\Modules\Leads\Models\LeadRequest;
use App\Support\WebhookSignature;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-05 10:00'));
    config(['leads.webhook_secret' => 'form_secret']);
    $this->send = function (array $fields = [], ?string $secret = 'form_secret') {
        static $n = 0;
        $body = (string) json_encode(['submission_id' => 'request-'.++$n, 'site' => 'studio.example', 'name' => 'Anna Neri', 'email' => 'Anna@Neri.example', 'message' => 'Vorrei un sito', ...$fields]);

        return $this->call('POST', '/webhooks/leads', [], [], [], $secret === null ? [] : ['HTTP_X_SIGNATURE_256' => WebhookSignature::sign($body, $secret)], $body);
    };
});

it('turns a request into a lead to answer today', function (): void {
    ($this->send)(['phone' => '333 1', 'company' => 'Neri srl', 'details' => ['Argomento' => 'Sito', 'Budget' => '', 'Strano' => ['x']]])
        ->assertOk()->assertExactJson(['outcome' => 'created']);

    $lead = Lead::query()->sole()->toData();
    expect($lead->status)->toBe(LeadStatus::New)
        ->and($lead->name)->toBe('Anna Neri')->and($lead->email)->toBe('anna@neri.example')->and($lead->phone)->toBe('333 1')->and($lead->company)->toBe('Neri srl')
        ->and($lead->source)->toBe('Modulo studio.example')
        ->and($lead->nextFollowUpOn?->toDateString())->toBe('2027-01-05')
        ->and($lead->notes)->toBe("05/01/2027: ha scritto dal modulo di studio.example\nArgomento: Sito\nVorrei un sito")
        ->and(LeadRequest::query()->sole()->lead_id)->toBe($lead->id);
});

it('lets in only what is signed, and nothing without a secret', function (): void {
    ($this->send)(secret: null)->assertStatus(401);
    ($this->send)(secret: 'another')->assertStatus(401);
    config(['leads.webhook_secret' => '']);
    ($this->send)(secret: '')->assertStatus(401);

    expect(Lead::query()->count())->toBe(0);
});

it('handles a request once, and can take it again after a mistake', function (): void {
    ($this->send)(['submission_id' => 'same', 'email' => 'not an address'])->assertStatus(422)->assertJsonPath('outcome', 'invalid');
    ($this->send)(['submission_id' => 'same'])->assertJsonPath('outcome', 'created');
    ($this->send)(['submission_id' => 'same'])->assertOk()->assertJsonPath('outcome', 'duplicate');
    ($this->send)(['message' => '  '])->assertStatus(422);

    expect(Lead::query()->count())->toBe(1)->and(Lead::query()->sole()->notes)->toEndWith('Vorrei un sito');
});

it('only adds a note to a lead that is already there', function (?string $followUp, string $expected): void {
    Lead::factory()->create(['name' => 'Anna N.', 'email' => 'anna@neri.example', 'phone' => '06 1', 'status' => LeadStatus::Qualified, 'notes' => 'Sentita', 'next_follow_up_on' => $followUp]);

    ($this->send)(['phone' => '333 1', 'company' => 'Altra'])->assertJsonPath('outcome', 'updated');

    expect(Lead::query()->sole()->toData())
        ->name->toBe('Anna N.')->phone->toBe('06 1')->company->toBe('Fioreria Verdi')->status->toBe(LeadStatus::Qualified)
        ->notes->toBe("Sentita\n\n05/01/2027: ha scritto dal modulo di studio.example\nTelefono: 333 1\nVorrei un sito")
        ->and(Lead::query()->sole()->next_follow_up_on?->toDateString())->toBe($expected);
})->with([[null, '2027-01-05'], ['2027-02-01', '2027-01-05'], ['2027-01-02', '2027-01-02']]);

it('reopens a lost lead that writes again, unless it was spam', function (string $reason, LeadStatus $status): void {
    Lead::factory()->create(['email' => 'anna@neri.example', 'status' => LeadStatus::Lost, 'lost_reason' => $reason]);

    ($this->send)()->assertJsonPath('outcome', 'updated');

    $lead = Lead::query()->sole();
    expect($lead->status)->toBe($status)->and($lead->next_follow_up_on?->toDateString())->toBe($status === LeadStatus::Lost ? null : '2027-01-05');
})->with([['Costa troppo', LeadStatus::Contacted], ['Spam', LeadStatus::Lost]]);

it('starts a new lead for a client and when the notes are full', function (): void {
    $client = Contact::factory()->create(['email' => 'anna@neri.example']);
    Lead::factory()->create(['email' => 'anna@neri.example', 'status' => LeadStatus::Won, 'contact_id' => $client->id]);
    ($this->send)()->assertJsonPath('outcome', 'created');
    $second = Lead::query()->orderByDesc('id')->firstOrFail();
    expect($second->notes)->toContain("È già tra i contatti: {$client->display_name} (id {$client->id})");

    $second->forceFill(['notes' => str_repeat('a', LeadInput::NOTES_LENGTH)])->save();
    ($this->send)()->assertJsonPath('outcome', 'created');
    expect(Lead::query()->count())->toBe(3)->and($second->refresh()->notes)->toBe(str_repeat('a', LeadInput::NOTES_LENGTH));
});

it('keeps what looks like spam out of the way, and drops bots', function (array $fields, string $outcome): void {
    ($this->send)($fields)->assertOk()->assertJsonPath('outcome', $outcome);

    $lead = Lead::query()->first();
    match ($outcome) {
        'ignored' => expect($lead)->toBeNull(),
        'spam' => expect($lead?->status)->toBe(LeadStatus::Lost)->and($lead?->lost_reason)->toStartWith('Spam')->and($lead?->next_follow_up_on)->toBeNull(),
        default => expect($lead?->status)->toBe(LeadStatus::New),
    };
})->with([
    'bot' => [['honeypot' => 'x'], 'ignored'],
    'empty honeypot' => [['honeypot' => ''], 'created'],
    'many links' => [['message' => 'http://a.example https://b.example www.c.example'], 'spam'],
    'markup' => [['message' => 'Guarda [url=http://a.example]qui[/url]'], 'spam'],
    'address in the name' => [['name' => 'Vinci https://a.example'], 'spam'],
    'two links, one with www' => [['message' => 'Il sito è https://www.a.example, mi piace https://b.example'], 'created'],
]);

it('hands a contact only as many notes as it holds', function (): void {
    $lead = Lead::factory()->create(['notes' => str_repeat('a', 9_000).' ultima']);
    $contact = Contact::query()->findOrFail(app(ConvertLead::class)->convert($lead->id, new ConversionInput)->contactId);

    expect(mb_strlen((string) $contact->notes))->toBeLessThan(5_000)->and($contact->notes)->toEndWith('ultima');
});
