<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assistant\AssistantServiceProvider;
use App\Modules\Assistant\Mcp\BackofficeServer;
use App\Modules\Audit\Enums\AuditChannel;
use App\Modules\Audit\Models\AuditEntry;
use App\Modules\Contacts\Models\Contact;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

const CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

beforeEach(function (): void {
    Artisan::call('assistant:keys');
    preg_match_all("/^PASSPORT_(PRIVATE|PUBLIC)_KEY='(.+)'$/m", Artisan::output(), $keys);
    config(['passport.private_key' => $keys[2][0], 'passport.public_key' => $keys[2][1]]);
});

/**
 * What Claude does the first time: registers, sends the owner to approve,
 * and exchanges the code.
 *
 * @return array{access: string, refresh: string, client: string}
 */
function connectClaude(TestCase $test, User $owner): array
{
    $client = $test->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [CLAUDE_CALLBACK]])->assertSuccessful()->json('client_id');
    $verifier = str_repeat('verifier-', 8);
    $query = http_build_query([
        'client_id' => $client,
        'redirect_uri' => CLAUDE_CALLBACK,
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'xyz',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]);

    $test->actingAs($owner, 'web')->get('/oauth/authorize?'.$query)->assertOk()
        ->assertSee('Collegare Claude al gestionale?')->assertSee('claude.ai')->assertSee('Non potrà emettere fatture');
    $location = (string) $test->post('/oauth/authorize', ['state' => 'xyz', 'client_id' => $client, 'auth_token' => session('authToken')])->assertRedirect()->headers->get('Location');
    expect($location)->toStartWith(CLAUDE_CALLBACK.'?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $answer);

    $tokens = $test->post('/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => CLAUDE_CALLBACK, 'code' => $answer['code'], 'code_verifier' => $verifier,
    ])->assertOk();

    // The browser and Claude don't share a session.
    app('auth')->forgetGuards();
    session()->flush();

    return ['access' => $tokens->json('access_token'), 'refresh' => $tokens->json('refresh_token'), 'client' => $client];
}

/**
 * @param  array<string, mixed>  $params
 * @return array<string, mixed>
 */
function rpc(string $method, array $params = []): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params];
}

it('answers a stranger with 401 and where to authorize, never with data', function (): void {
    $response = $this->postJson('/mcp', rpc('tools/list'))->assertUnauthorized();

    expect($response->headers->get('WWW-Authenticate'))->toContain('resource_metadata')
        ->and($this->post('/mcp', rpc('tools/list'))->status())->toBe(401);
    $this->withToken('made-up')->postJson('/mcp', rpc('tools/list'))->assertUnauthorized();
});

it('does not take the panel\'s session for a token', function (): void {
    $this->actingAs(User::factory()->create(), 'web')->postJson('/mcp', rpc('tools/list'))->assertUnauthorized();
});

it('connects Claude after the owner signs in and approves, and signs what it writes', function (): void {
    $owner = User::factory()->create();
    $tokens = connectClaude($this, $owner);

    $this->withToken($tokens['access'])->postJson('/mcp', rpc('tools/list'))->assertOk()->assertJsonPath('result.tools.0.name', 'search_contacts')
        ->assertJsonCount(39, 'result.tools')->assertJsonMissingPath('result.nextCursor'); // all in one page
    $this->withToken($tokens['access'])->postJson('/mcp', rpc('tools/call', [
        'name' => 'register_client',
        'arguments' => ['contact' => ['kind' => 'company', 'business_name' => 'Fioreria Prova Srl']],
    ]))->assertOk()->assertJsonPath('result.isError', false);

    $entry = AuditEntry::query()->where('action', 'contacts.contact.created')->sole();
    expect($entry->channel)->toBe(AuditChannel::Assistant)
        ->and($entry->actor_id)->toBe($owner->id);

    app('auth')->shouldUse('web'); // the token's request made "api" the default guard
    signInAsOwner();
    $this->flushHeaders()->get('/admin/audit-entries')->assertOk()->assertSee('titolare, con Claude');
});

it('renews the token by itself, and is cut off by one command', function (): void {
    $tokens = connectClaude($this, User::factory()->create());

    $renewed = $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $tokens['client'], 'refresh_token' => $tokens['refresh']])->assertOk();
    expect($renewed->json('expires_in'))->toBeLessThanOrEqual(3600);

    $this->artisan('assistant:disconnect')->assertSuccessful();
    app('auth')->forgetGuards();

    $this->withToken($renewed->json('access_token'))->postJson('/mcp', rpc('tools/list'))->assertUnauthorized();
    expect(DB::table('oauth_clients')->count())->toBe(0);
});

it('sends an authorization code nowhere but to Claude', function (): void {
    $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai.evil.test/callback']])->assertStatus(400);
    $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => ['https://evil.test/callback']])->assertStatus(400);

    expect(DB::table('oauth_clients')->count())->toBe(0);
});

it('asks for the panel\'s login before the approval', function (): void {
    $client = $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [CLAUDE_CALLBACK]])->json('client_id');

    $this->get('/oauth/authorize?'.http_build_query(['client_id' => $client, 'redirect_uri' => CLAUDE_CALLBACK, 'response_type' => 'code', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']))
        ->assertRedirect('/admin/login');
    expect(session('url.intended'))->toContain('/oauth/authorize');
});

it('offers no tool that issues, sends, deploys or deletes', function (): void {
    $names = [];
    $tools = (new ReflectionClass(BackofficeServer::class))->getDefaultProperties()['tools'];
    foreach ($tools as $tool) {
        $names[] = app($tool)->name();
    }

    // A new tool is added here on purpose: Claude can call it without asking (docs/assistant.md).
    expect($names)->toBe(['search_contacts', 'contact_overview', 'list_leads', 'save_lead', 'convert_lead', 'register_client', 'update_client', 'update_website', 'update_domain', 'log_domain_renewal', 'save_repository', 'start_subscription', 'update_subscription', 'stop_subscription', 'list_services', 'save_service', 'create_quote', 'update_quote', 'find_invoices', 'save_invoice_draft', 'late_payments', 'invoices_to_issue', 'mark_income_invoiced', 'record_payment', 'list_accounts', 'save_account', 'list_expenses', 'save_expense', 'list_recurring_expenses', 'save_recurring_expense', 'log_recurring_expense', 'list_income', 'save_income', 'cash_flow_projection', 'websites_status', 'monthly_report', 'activity_log', 'list_journal', 'save_journal_entry']);
});

it('tells Claude to offer the optional fields before creating, tool by tool', function (): void {
    $server = (new ReflectionClass(BackofficeServer::class))->getDefaultProperties();
    expect($server['instructions'])->toContain('Prima di creare un record fermati una volta', 'non richiedere ciò che ha saltato');

    $asking = [];
    foreach ($server['tools'] as $tool) {
        if (str_contains(app($tool)->description(), 'Prima di creare proponi anche:')) {
            $asking[] = app($tool)->name();
        }
    }

    // Every tool that creates a record but the journal's, which Claude writes by itself, and a payment, which has only required fields.
    expect($asking)->toBe(['save_lead', 'register_client', 'save_repository', 'start_subscription', 'save_service', 'create_quote', 'save_invoice_draft', 'save_account', 'save_expense', 'save_recurring_expense', 'save_income']);
});

it('opens nothing while it is switched off', function (): void {
    $register = Passport::$registersRoutes;
    config(['assistant.enabled' => false]);

    try {
        (new AssistantServiceProvider(app()))->register();
        expect(Passport::$registersRoutes)->toBeFalse();
    } finally {
        Passport::$registersRoutes = $register;
    }

    expect((string) file_get_contents(config_path('assistant.php')))->toContain("env('ASSISTANT_ENABLED', false)");
});

it('writes no channel for what the owner does in the panel', function (): void {
    signInAsOwner();
    app(App\Modules\Audit\Actions\RecordAuditEntry::class)->record('settings.saved');

    expect(AuditEntry::query()->sole()->channel)->toBeNull()->and(Contact::query()->count())->toBe(0);
});
