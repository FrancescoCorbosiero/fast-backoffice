<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * Runs bin/prod in a copy of the repository's layout, where docker and git
 * only write down how they were called. The fake docker answers with the
 * STUB_* variables in $answers; "{root}" stands for the copy's folder.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $answers
 * @return array{process: Process, calls: list<string>, root: string, env: string, mode: int}
 */
function runProd(array $arguments, ?string $envFile = "APP_ENV=production\n", array $answers = [], ?string $typed = null): array
{
    $root = sys_get_temp_dir().'/bin-prod-'.bin2hex(random_bytes(6));
    mkdir($root.'/bin', 0o777, true);
    mkdir($root.'/stub');
    copy(dirname(__DIR__, 2).'/bin/prod', $root.'/bin/prod');
    touch($root.'/docker-compose.prod.yml');
    touch($root.'/docker-compose.proxy.yml');
    if ($envFile !== null) {
        file_put_contents($root.'/.env.production', $envFile);
        chmod($root.'/.env.production', 0o600);
    }

    file_put_contents($root.'/stub/docker', <<<'SH'
        #!/bin/sh
        printf 'docker %s\n' "$*" >> "$STUB_LOG"
        [ -z "${COMPOSE_FILE-}" ] || printf 'COMPOSE_FILE in the environment: %s\n' "$COMPOSE_FILE" >> "$STUB_LOG"
        case "$*" in
            *"ps -aq"*) printf '%s' "${STUB_CONTAINERS-}" ;;
            *"ps -q pipeline-worker"*) printf '%s' "${STUB_WORKER-}" ;;
            *"config --hash"*) printf '%s' "${STUB_HASHES-}" ;;
            *"config --services"*) printf '%s' "${STUB_SERVICES-}" ;;
            *"project.config_files"*) printf '%s' "${STUB_CONFIG_FILES-}" ;;
            *"compose.config-hash"*) printf '%s' "${STUB_STATES-}" ;;
            "image inspect"*) printf '%s' "${STUB_IMAGE-}" ;;
            *"tar -C"*) tar -cf - -T /dev/null ;;
            *pg_dump*) [ -z "${STUB_DUMP_FAILS-}" ] || exit 1 ;;
            *"psql -XAt"*_copy_check*) printf '%s' "${STUB_ROWS_RESTORED-contacts 3}" ;;
            *"psql -XAt"*) printf '%s' "${STUB_ROWS-contacts 3}" ;;
            *reservedSize*) printf '%s' "${STUB_RESERVED-0}" ;;
        esac
        SH);
    file_put_contents($root.'/stub/git', "#!/bin/sh\nprintf 'git %s\\n' \"\$*\" >> \"\$STUB_LOG\"\n");
    foreach (['bin/prod', 'stub/docker', 'stub/git'] as $executable) {
        chmod($root.'/'.$executable, 0o755);
    }

    // A COMPOSE_FILE left in the shell must not choose the files.
    $environment = ['PATH' => $root.'/stub:'.getenv('PATH'), 'STUB_LOG' => $root.'/calls.log', 'COMPOSE_FILE' => 'from-the-shell.yml'];
    foreach ($answers as $name => $value) {
        $environment[$name] = str_replace('{root}', $root, $value);
    }

    $process = new Process([$root.'/bin/prod', ...$arguments], $root, $environment);
    if ($typed !== null) {
        // At a terminal, as the owner is: util-linux's script gives bin/prod one.
        $process = new Process(['script', '-qec', $root.'/bin/prod '.implode(' ', $arguments), '/dev/null'], $root, $environment, $typed."\n");
    }
    $process->run();

    $calls = is_file($root.'/calls.log') ? file($root.'/calls.log', FILE_IGNORE_NEW_LINES) : false;
    $file = $root.'/.env.production';
    $env = is_file($file) ? (string) file_get_contents($file) : '';
    $mode = is_file($file) ? fileperms($file) & 0o777 : 0;
    (new Process(['rm', '-rf', $root]))->run();

    return ['process' => $process, 'calls' => $calls === false ? [] : $calls, 'root' => $root, 'env' => $env, 'mode' => $mode];
}

const PROD_COMPOSE = 'docker compose -f docker-compose.prod.yml --env-file .env.production';
const PROD_COMPOSE_PIPELINE = PROD_COMPOSE.' --profile pipeline';
const PIPELINE_ON = "APP_ENV=production\nPIPELINE_ENABLED='true' # change requests\n";

it('runs every command with .env.production and the production compose file', function (array $arguments, string $expected): void {
    $run = runProd($arguments);

    expect($run['process']->getExitCode())->toBe(0)
        ->and($run['calls'])->toContain(PROD_COMPOSE.' '.$expected)
        ->and(implode("\n", $run['calls']))->not->toContain('COMPOSE_FILE in the environment');
    foreach ($run['calls'] as $call) {
        if (str_starts_with($call, 'docker compose')) {
            expect($call)->toStartWith(PROD_COMPOSE);
        }
    }
})->with([
    'artisan' => [['artisan', 'migrate', '--force'], 'exec app php artisan migrate --force'],
    'mail-test' => [['mail-test', 'owner@studio.test'], 'exec app php artisan mail:test owner@studio.test'],
    'up' => [['up'], 'up -d'],
    'logs' => [['logs', 'horizon'], 'logs --tail=500 horizon'],
    'shell' => [['shell'], 'exec app sh'],
    'backup' => [['backup'], 'exec -T backup backup'],
    'restore-drill' => [['restore-drill'], 'exec -T backup restore latest'],
    'compose' => [['compose', 'ps'], 'ps'],
]);

it('refuses to run without .env.production, before calling docker', function (): void {
    $run = runProd(['status'], envFile: null);

    expect($run['process']->getExitCode())->toBe(1)
        ->and($run['process']->getErrorOutput())->toContain('copy .env.production.example to .env.production')
        ->and($run['calls'])->toBe([]);
});

it('points restart at up, since a restarted container keeps its old .env.production', function (): void {
    $run = runProd(['restart']);

    expect($run['process']->getExitCode())->toBe(1)
        ->and($run['process']->getErrorOutput())->toContain('bin/prod up recreates what changed')
        ->and(implode("\n", $run['calls']))->not->toContain(' up ')->not->toContain(' restart');
});

it('lets COMPOSE_FILE in .env.production choose the compose files', function (): void {
    $run = runProd(['up'], "APP_ENV=production\nCOMPOSE_FILE=docker-compose.prod.yml:docker-compose.proxy.yml\n");

    expect($run['calls'])->toContain('docker compose --env-file .env.production up -d')
        ->and(implode("\n", $run['calls']))->not->toContain(' -f ')->not->toContain('COMPOSE_FILE in the environment');
});

it('keeps the compose files the running containers were created with, so an up keeps the proxy overlay', function (): void {
    $run = runProd(['up'], answers: [
        'STUB_CONTAINERS' => "c0ffee\n",
        'STUB_CONFIG_FILES' => '{root}/docker-compose.prod.yml,{root}/docker-compose.proxy.yml',
    ]);

    expect($run['calls'])->toContain("docker compose -f {$run['root']}/docker-compose.prod.yml -f {$run['root']}/docker-compose.proxy.yml --env-file .env.production up -d");
});

it('falls back to the production compose file when those files are gone', function (): void {
    $run = runProd(['up'], answers: [
        'STUB_CONTAINERS' => "c0ffee\n",
        'STUB_CONFIG_FILES' => '/srv/moved-away/docker-compose.prod.yml',
    ]);

    expect($run['calls'])->toContain(PROD_COMPOSE.' up -d');
});

it('tells which containers run with the current .env.production, compose files and images', function (): void {
    $run = runProd(['status'], answers: [
        'STUB_CONTAINERS' => "a1\nh1\ns1\n",
        'STUB_HASHES' => "app 111\nhorizon 222\nscheduler 444\nweb 333\n",
        'STUB_STATES' => "app running 2026-11-08T10:12:33.1Z 111 sha256:built fast-backoffice/app:latest\n"
            ."horizon running 2026-11-08T10:12:34.1Z 999 sha256:built fast-backoffice/app:latest\n"
            ."scheduler running 2026-11-08T10:12:35.1Z 444 sha256:older fast-backoffice/app:latest\n",
        'STUB_IMAGE' => 'sha256:built',
    ]);

    expect($run['process']->getOutput())
        ->toMatch('/^app +running +2026-11-08 10:12 +yes$/m')
        ->toMatch('/^horizon +running +2026-11-08 10:12 +no, created before \.env\.production or the compose files changed: bin\/prod up recreates it$/m')
        ->toMatch('/^scheduler +running +2026-11-08 10:12 +no, its image was rebuilt since: bin\/prod up recreates it$/m')
        ->toMatch('/^web +- +- +not created: bin\/prod up creates it$/m');
});

it('deploys in the order of the runbook', function (): void {
    $run = runProd(['deploy'], PIPELINE_ON);

    $steps = array_map(fn (string $step): int|false => array_search($step, $run['calls'], true), [
        'git pull --ff-only',
        PROD_COMPOSE_PIPELINE.' build',
        PROD_COMPOSE_PIPELINE.' up -d --no-deps app web',
        PROD_COMPOSE_PIPELINE.' exec -T app php artisan migrate --force',
        PROD_COMPOSE_PIPELINE.' up -d --no-deps horizon scheduler',
        PROD_COMPOSE_PIPELINE.' exec -T horizon php artisan horizon:terminate',
        PROD_COMPOSE_PIPELINE.' up -d --no-deps backup',
        PROD_COMPOSE_PIPELINE.' up -d --no-deps pipeline-worker',
    ]);
    $sorted = $steps;
    sort($sorted);

    expect($run['process']->getExitCode())->toBe(0)
        ->and($steps)->not->toContain(false)
        ->and($steps)->toBe($sorted);
});

it('leaves a pipeline worker in the middle of a request alone', function (array $arguments, string $recreated): void {
    $run = runProd($arguments, PIPELINE_ON, answers: [
        'STUB_WORKER' => "w0rker\n",
        'STUB_RESERVED' => '1',
        'STUB_SERVICES' => "app\nhorizon\npipeline-worker\nweb\n",
    ]);

    expect($run['calls'])->toContain(PROD_COMPOSE_PIPELINE.' '.$recreated)
        ->and(implode("\n", $run['calls']))->not->toMatch('/up -d.* pipeline-worker/')
        ->and($run['process']->getOutput())->toContain('bin/prod up pipeline-worker');
})->with([
    'up' => [['up'], 'up -d app horizon web'],
    'deploy' => [['deploy', '--no-pull'], 'up -d --no-deps backup'],
]);

it('stops the worker and never starts it while the pipeline is off', function (string $envFile, array $arguments): void {
    $run = runProd($arguments, $envFile, ['STUB_WORKER' => "w0rker\n"]);

    expect($run['process']->getExitCode())->toBe(0)
        ->and($run['calls'])->toContain(PROD_COMPOSE_PIPELINE.' stop pipeline-worker')
        ->and(implode("\n", $run['calls']))->not->toMatch('/up -d.* pipeline-worker/')->not->toMatch('/--profile pipeline (up|build)/')
        ->and($run['process']->getOutput())->toContain('the pipeline worker is stopped');
})->with([
    'no line' => ["APP_ENV=production\n", ['up']],
    'false' => ["PIPELINE_ENABLED=false\n", ['up']],
    'the last line wins' => ["PIPELINE_ENABLED=true\nPIPELINE_ENABLED=\"false\"\n", ['up']],
    'one service' => ["PIPELINE_ENABLED=false\n", ['up', 'app']],
    'deploy' => ["PIPELINE_ENABLED=false\n", ['deploy', '--no-pull']],
]);

it('does not cut a request short when the pipeline is turned off', function (): void {
    $run = runProd(['up'], answers: ['STUB_WORKER' => "w0rker\n", 'STUB_RESERVED' => '1']);

    expect(implode("\n", $run['calls']))->not->toContain('stop pipeline-worker')
        ->and($run['process']->getOutput())->toContain('left running');
});

it('refuses to start the worker by name while the pipeline is off', function (): void {
    $run = runProd(['up', 'pipeline-worker']);

    expect($run['process']->getExitCode())->toBe(1)
        ->and($run['process']->getErrorOutput())->toContain('PIPELINE_ENABLED=true')
        ->and(implode("\n", $run['calls']))->not->toContain(' up ');
});

it('says in the status whether the worker is stopped while the pipeline is off', function (): void {
    $stopped = runProd(['status']);
    $running = runProd(['status'], answers: ['STUB_WORKER' => "w0rker\n"]);

    expect($stopped['process']->getOutput())->toMatch('/^pipeline-worker +stopped .*yes, PIPELINE_ENABLED is off$/m')
        ->and($running['process']->getOutput())->toMatch('/^pipeline-worker +running .*bin\/prod up stops it$/m');
});

it('resets only after stopping what writes and checking the copy, then starts everything again', function (): void {
    $run = runProd(['reset'], typed: 'delete everything');
    $calls = implode("\n", $run['calls']);

    expect($run['process']->getExitCode())->toBe(0, $run['process']->getOutput());
    $position = -1;
    foreach (['php artisan data:reset', 'php artisan down', 'stop horizon scheduler', 'pg_dump', 'pg_restore', '_copy_check', 'php artisan data:reset --copy=backups/before-reset-', 'pipeline-uploads -mindepth 1 -delete', 'FLUSHALL', 'php artisan up', 'up -d --no-deps horizon scheduler'] as $step) {
        $next = strpos($calls, $step, $position + 1);
        expect($next)->not->toBeFalse($step);
        $position = (int) $next;
    }
});

it('empties nothing when the copy fails, and starts everything again', function (array $answers): void {
    $run = runProd(['reset'], answers: $answers, typed: 'delete everything');
    $calls = implode("\n", $run['calls']);

    expect($run['process']->getExitCode())->toBe(1)
        ->and($run['process']->getOutput())->toContain('nothing was changed')
        ->and($calls)->not->toContain('--copy=')->not->toContain('-delete')->not->toContain('FLUSHALL')
        ->and($calls)->toContain('php artisan up')->toContain('up -d --no-deps horizon scheduler');
})->with([
    'no dump' => [['STUB_DUMP_FAILS' => '1']],
    'a table differs' => [['STUB_ROWS_RESTORED' => 'contacts 2']],
    'nothing to compare' => [['STUB_ROWS' => '', 'STUB_ROWS_RESTORED' => '']],
]);

it('resets only for a person who types the words', function (?string $typed, string $says): void {
    $run = runProd(['reset'], typed: $typed);

    expect($run['process']->getExitCode())->toBe(1)
        ->and($run['process']->getOutput().$run['process']->getErrorOutput())->toContain($says)
        ->and(implode("\n", $run['calls']))->not->toContain('--copy=')->not->toContain('artisan down');
})->with([
    'no terminal' => [null, 'a person at a terminal'],
    'something else' => ['yes', 'nothing was changed'],
]);

it('does not reset under a running pipeline worker', function (): void {
    $run = runProd(['reset'], answers: ['STUB_WORKER' => "w0rker\n"], typed: 'delete everything');

    expect($run['process']->getExitCode())->toBe(1)->and(implode("\n", $run['calls']))->not->toContain('data:reset');
});

it('makes the key of the contact forms once, saves it and restarts the app with it', function (string $before, string $after): void {
    $run = runProd(['leads-key'], $before);

    preg_match('/^LEADS_WEBHOOK_SECRET=([0-9a-f]{64})$/m', $run['env'], $key);
    expect($run['process']->getExitCode())->toBe(0)
        ->and($key)->not->toBe([])
        ->and($run['env'])->toBe(str_replace('{key}', $key[1], $after))
        ->and($run['mode'])->toBe(0o600)
        ->and($run['process']->getOutput())->toContain($key[1])
        ->and($run['calls'])->toContain(PROD_COMPOSE.' up -d')
        ->and(implode("\n", $run['calls']))->not->toContain($key[1]);
})->with([
    'an empty line' => ["A=1\nLEADS_WEBHOOK_SECRET=\nB=2\n", "A=1\nLEADS_WEBHOOK_SECRET={key}\nB=2\n"],
    'empty quotes and a comment' => ["LEADS_WEBHOOK_SECRET=\"\" # later\nB=2\n", "LEADS_WEBHOOK_SECRET={key}\nB=2\n"],
    'no line' => ["A=1\n# LEADS_WEBHOOK_SECRET=old\n", "A=1\n# LEADS_WEBHOOK_SECRET=old\nLEADS_WEBHOOK_SECRET={key}\n"],
    'no line, and no newline at the end' => ['A=1', "A=1\nLEADS_WEBHOOK_SECRET={key}\n"],
]);

it('only shows a key that is already there', function (string $envFile): void {
    $run = runProd(['leads-key'], $envFile);

    expect($run['process']->getExitCode())->toBe(0)
        ->and($run['process']->getOutput())->toContain("  already-there\n")
        ->and($run['env'])->toBe($envFile)
        ->and(implode("\n", $run['calls']))->not->toContain(' up ');
})->with([["LEADS_WEBHOOK_SECRET=already-there\n"], ["LEADS_WEBHOOK_SECRET='already-there' # the sites\n"]]);
