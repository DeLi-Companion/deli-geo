<?php

declare(strict_types=1);

/**
 * Runs the real build.sh with stub step scripts; the step named in $failingStep exits with $failingExitCode.
 *
 * @return array{exitCode: int, data: string}
 */
function runBuildWithStubSteps(?string $failingStep, string $buildId = '2026-03-01', bool $lockHeld = false, int $failingExitCode = 1): array
{
    $root = sys_get_temp_dir().'/deli-geo-build-'.bin2hex(random_bytes(4));
    mkdir($root.'/scripts', 0777, true);
    mkdir($root.'/data/builds/2026-03-01', 0777, true);
    foreach (['build.sh', 'common.sh', 'status.sh'] as $file) {
        copy(dirname(__DIR__, 3).'/build/scripts/'.$file, $root.'/scripts/'.$file);
        chmod($root.'/scripts/'.$file, 0755);
    }
    foreach (['download', 'addresses', 'postcode_areas', 'tiles', 'map', 'publish'] as $step) {
        file_put_contents($root.'/scripts/'.$step.'.sh', '#!/bin/bash'."\n".($step === $failingStep ? 'exit '.$failingExitCode : 'exit 0')."\n");
        chmod($root.'/scripts/'.$step.'.sh', 0755);
    }

    $lock = null;
    if ($lockHeld) {
        $lock = fopen($root.'/data/.build.lock', 'c');
        flock($lock, LOCK_EX);
    }

    $process = proc_open(
        ['bash', $root.'/scripts/build.sh'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        ['PATH' => (string) getenv('PATH'), 'DELI_GEO_DATA_DIRECTORY' => $root.'/data', 'DELI_GEO_BUILD_ID' => $buildId],
    );
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);

    $exitCode = proc_close($process);
    if ($lock !== null) {
        fclose($lock);
    }

    return ['exitCode' => $exitCode, 'data' => $root.'/data'];
}

/**
 * @return list<array<string, mixed>>
 */
function readBuildAttempts(string $dataDirectory): array
{
    return json_decode((string) file_get_contents($dataDirectory.'/builds/status.json'), true, flags: JSON_THROW_ON_ERROR)['attempts'];
}

/**
 * Regression: bash runs the EXIT trap with status 0 after SIGTERM, which recorded a stopped build as published.
 *
 * @return array{exitCode: int, data: string}
 */
function runBuildStoppedBySignal(string $signal): array
{
    $root = sys_get_temp_dir().'/deli-geo-build-'.bin2hex(random_bytes(4));
    mkdir($root.'/scripts', 0777, true);
    mkdir($root.'/data', 0777, true);
    foreach (['build.sh', 'common.sh', 'status.sh'] as $file) {
        copy(dirname(__DIR__, 3).'/build/scripts/'.$file, $root.'/scripts/'.$file);
        chmod($root.'/scripts/'.$file, 0755);
    }
    foreach (['download', 'addresses', 'postcode_areas', 'tiles', 'map', 'publish'] as $step) {
        $body = $step === 'tiles' ? 'touch "'.$root.'/tiles.started"; sleep 30' : 'exit 0';
        file_put_contents($root.'/scripts/'.$step.'.sh', "#!/bin/bash\n".$body."\n");
        chmod($root.'/scripts/'.$step.'.sh', 0755);
    }

    $process = proc_open(
        ['bash', $root.'/scripts/build.sh'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        ['PATH' => (string) getenv('PATH'), 'DELI_GEO_DATA_DIRECTORY' => $root.'/data', 'DELI_GEO_BUILD_ID' => '2026-03-02'],
    );
    $waited = 0;
    while (! file_exists($root.'/tiles.started') && $waited++ < 100) {
        usleep(100_000);
    }
    $pid = proc_get_status($process)['pid'];
    exec('kill -'.$signal.' '.$pid);

    $exitCode = -1;
    for ($waited = 0; $waited < 100; $waited++) {
        $status = proc_get_status($process);
        if (! $status['running']) {
            $exitCode = $status['exitcode'];
            break;
        }
        usleep(100_000);
    }
    proc_terminate($process, 9);
    proc_close($process);

    return ['exitCode' => $exitCode, 'data' => $root.'/data'];
}

it('records a build stopped by a signal as failed with its step', function (string $signal, int $expectedExitCode): void {
    $result = runBuildStoppedBySignal($signal);
    $attempts = readBuildAttempts($result['data']);

    expect($result['exitCode'])->toBe($expectedExitCode)
        ->and($attempts)->toHaveCount(1)
        ->and($attempts[0])->toMatchArray(['kind' => 'build', 'outcome' => 'failed', 'failed_step' => 'tiles']);
})->with(['TERM' => ['TERM', 143], 'INT' => ['INT', 130]]);

it('records the step that failed', function (string $step): void {
    $result = runBuildWithStubSteps($step, '2026-03-02');
    $attempts = readBuildAttempts($result['data']);

    expect($result['exitCode'])->toBe(1)
        ->and($attempts)->toHaveCount(1)
        ->and($attempts[0])->toMatchArray(['kind' => 'build', 'build_id' => '2026-03-02', 'outcome' => 'failed', 'failed_step' => $step]);
})->with(['download', 'addresses', 'postcode_areas', 'tiles', 'map', 'publish']);

it('records a published build', function (): void {
    $result = runBuildWithStubSteps(null, '2026-03-02');
    $attempts = readBuildAttempts($result['data']);

    expect($result['exitCode'])->toBe(0)
        ->and($attempts[0])->toMatchArray(['outcome' => 'published', 'failed_step' => null]);
});

it('records no attempt when the build id already exists', function (): void {
    $result = runBuildWithStubSteps(null, '2026-03-01');

    expect($result['exitCode'])->toBe(2)
        ->and(file_exists($result['data'].'/builds/status.json'))->toBeFalse();
});

it('records no attempt when another build holds the lock', function (): void {
    $result = runBuildWithStubSteps(null, '2026-03-02', lockHeld: true);

    expect($result['exitCode'])->toBe(2)
        ->and(file_exists($result['data'].'/builds/status.json'))->toBeFalse();
});

it('records no attempt for an invalid build id', function (): void {
    $result = runBuildWithStubSteps(null, 'yesterday');

    expect($result['exitCode'])->toBe(2)
        ->and(file_exists($result['data'].'/builds/status.json'))->toBeFalse();
});

it('exits 1 when a step fails with status 2', function (): void {
    // Regression: exit 2 means "refused, nothing recorded"; a failed step must not leak its own status 2.
    $result = runBuildWithStubSteps('addresses', '2026-03-03', failingExitCode: 2);
    $attempts = readBuildAttempts($result['data']);

    expect($result['exitCode'])->toBe(1)
        ->and($attempts)->toHaveCount(1)
        ->and($attempts[0])->toMatchArray(['kind' => 'build', 'outcome' => 'failed', 'failed_step' => 'addresses']);
});
