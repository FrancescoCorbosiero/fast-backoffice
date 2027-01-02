<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;

it('seeds no user and no guessable password', function (): void {
    $this->seed(DatabaseSeeder::class);

    expect(User::query()->exists())->toBeFalse();
});

it('never creates a user with the password "password"', function (): void {
    $this->artisan('owner:create', ['email' => 'owner@studio.test', '--password' => 'password'])->assertFailed();

    expect(User::query()->exists())->toBeFalse();
});

it('opens Horizon to the signed-in owner, and only to them', function (): void {
    expect(Gate::forUser(User::factory()->create())->allows('viewHorizon'))->toBeTrue()
        ->and(Gate::forUser(null)->allows('viewHorizon'))->toBeFalse();

    $this->get('/horizon')->assertForbidden();
});

it('reads settings from config, never env, so config:cache cannot reset them', function (): void {
    expect(config('backoffice.files_disk'))->toBe('files-local')
        ->and(config('backoffice.currency'))->toBe('EUR')
        ->and(config('app.timezone'))->toBe('Europe/Rome');
});

it('keeps the owner model free of mass-assignable secrets', function (): void {
    $user = new User;

    expect($user->isFillable('app_authentication_secret'))->toBeFalse()
        ->and($user->isFillable('app_authentication_recovery_codes'))->toBeFalse();
});

it('hashes passwords on the way in', function (): void {
    $owner = User::factory()->create(['password' => 'a long and private password']);

    expect($owner->password)->not->toBe('a long and private password')
        ->and(Hash::check('a long and private password', $owner->password))->toBeTrue();
});

it('ships a production environment template with debug off and no secret filled in', function (): void {
    $template = (string) file_get_contents(base_path('.env.production.example'));

    expect($template)->toContain("APP_ENV=production\n")->toContain("APP_DEBUG=false\n")->toContain("SESSION_SECURE_COOKIE=true\n")->toContain("ASSISTANT_ENABLED=false\n")
        ->and(preg_match('/^(APP_KEY|DB_PASSWORD|PEC_PASSWORD|AWS_SECRET_ACCESS_KEY|FILES_S3_SECRET|CALCOM_WEBHOOK_SECRET|LEADS_WEBHOOK_SECRET|PASSPORT_PRIVATE_KEY)=\S*[A-Za-z0-9+\/]{16,}/m', $template))->toBe(0)
        ->and((string) file_get_contents(base_path('.gitignore')))->toContain(".env.production\n");
});

it('keeps development tooling out of the runtime dependencies', function (): void {
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);
    $runtime = array_keys(is_array($composer) && is_array($composer['require'] ?? null) ? $composer['require'] : []);

    foreach (['pestphp/pest', 'larastan/larastan', 'laravel/pint', 'fakerphp/faker', 'mockery/mockery', 'laravel/pail', 'barryvdh/laravel-debugbar', 'laravel/telescope'] as $package) {
        expect($runtime)->not->toContain($package);
    }

    $dockerfile = (string) file_get_contents(base_path('docker/prod/Dockerfile'));
    expect($dockerfile)->toContain('composer install --no-dev')->toContain('rm -rf tests');
    expect((string) file_get_contents(base_path('docker/prod/entrypoint.sh')))->toContain('APP_KEY is not set');
});

it('keeps .env files and the deploy key out of the images', function (): void {
    // The Dockerfile copies the whole build context: without these lines
    // .env.production (every secret) and the pipeline's deploy key end up in
    // the app and worker images, where the worker's client code can read them.
    $ignored = preg_split('/\R/', (string) file_get_contents(base_path('.dockerignore')));

    expect($ignored)->toContain('.env')->toContain('.env.*')->toContain('docker/secrets')
        ->and((string) file_get_contents(base_path('docker/prod/Dockerfile')))->toContain('COPY --chown=www-data:www-data . .');
});

it('gives the pipeline worker the APP_NAME its queue and cache keys are named after', function (): void {
    // Redis and cache keys are prefixed with a slug of APP_NAME. A worker
    // without it listens on "laravel-database-queues:pipeline" while the app
    // queues on "fast-backoffice-database-queues:pipeline": requests stay
    // "In coda" for ever. The worker has no env_file, so it must be listed.
    $compose = Symfony\Component\Yaml\Yaml::parseFile(base_path('docker-compose.prod.yml'));
    $worker = $compose['services']['pipeline-worker']['environment'] ?? [];

    expect($worker)->toHaveKey('APP_NAME')
        ->and($worker['APP_NAME'])->toBe('${APP_NAME:?}')
        ->and($compose['services']['app']['env_file'] ?? null)->toBe('.env.production');
});

it('debug is off unless the environment says otherwise', function (): void {
    expect((string) file_get_contents(base_path('config/app.php')))->toContain("'debug' => (bool) env('APP_DEBUG', false)")
        ->and(config('app.env'))->toBe('testing');
});

it('keeps the panel behind the login and the public endpoints public', function (): void {
    $this->get('/admin')->assertRedirect();
    $this->get('/admin/invoices')->assertRedirect();
    $this->get('/up')->assertOk();
    $this->post('/webhooks/calcom', [], ['CONTENT_TYPE' => 'application/json'])->assertStatus(401);
    $this->get('/unsubscribe/nope')->assertNotFound();
});

it('never leaks exceptions on the public endpoints', function (): void {
    $this->call('POST', '/webhooks/ses', [], [], [], [], 'not json')->assertStatus(400)->assertJson(['outcome' => 'rejected']);
});

it('lets a change request\'s photos through every layer, and keeps them private', function (): void {
    $megabytes = function (string $value): int {
        $number = (int) $value;

        return match (strtoupper(substr(trim($value), -1))) {
            'G' => $number * 1024,
            'M' => $number,
            'K' => intdiv($number, 1024),
            default => intdiv($number, 1024 * 1024),
        };
    };
    $maxMb = (int) config('pipeline.attachments.max_mb');
    $totalMb = (int) config('pipeline.attachments.max_total_mb');

    // PHP takes a photo of max_mb, and every photo of a request in one POST; Cloudflare stops bodies over 100 MB.
    foreach (['docker/prod/php.ini', 'docker/dev/php.ini'] as $file) {
        $ini = parse_ini_file(base_path($file));
        expect($ini)->toBeArray()
            ->and($megabytes((string) $ini['upload_max_filesize']))->toBeGreaterThanOrEqual($maxMb)
            ->and($megabytes((string) $ini['post_max_size']))->toBeGreaterThan($totalMb)->toBeLessThanOrEqual(100);
    }
    expect($totalMb)->toBeLessThan(100)
        ->and(config('livewire.temporary_file_upload.rules'))->toContain('max:'.($maxMb * 1024));

    // A private local disk, never served, on the volume app, scheduler and the worker (read-only) share.
    expect(config('filesystems.disks.pipeline-uploads'))->toMatchArray(['driver' => 'local', 'serve' => false, 'visibility' => 'private'])
        ->and((string) config('filesystems.disks.pipeline-uploads.root'))->not->toStartWith(public_path());
    $compose = Symfony\Component\Yaml\Yaml::parseFile(base_path('docker-compose.prod.yml'));
    $mount = 'pipeline_uploads:/var/www/html/storage/app/pipeline-uploads';
    expect($compose['services']['app']['volumes'])->toContain($mount)
        ->and($compose['services']['scheduler']['volumes'])->toContain($mount)
        ->and($compose['services']['pipeline-worker']['volumes'])->toContain($mount.':ro')
        ->and($compose['services']['backup']['volumes'])->toContain('pipeline_uploads:/srv/pipeline-uploads')
        ->and($compose['volumes'])->toHaveKey('pipeline_uploads');
});
