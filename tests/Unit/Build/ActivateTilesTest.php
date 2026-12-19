<?php

declare(strict_types=1);

/**
 * Builds a sandbox: a builds directory with two published builds, a tiles link on the first one,
 * a stub docker that logs its calls and consumes one exit status per run (0 when none are left) and a stub smoke script that consumes one exit status per run.
 *
 * @return array{root: string, builds: string, link: string, env: array<string, string>}
 */
function makeActivationSandbox(string $smokeStatuses, string $dockerStatuses = ''): array
{
    $root = sys_get_temp_dir().'/deli-geo-activate-'.bin2hex(random_bytes(4));
    mkdir($root.'/bin', 0777, true);

    foreach (['2026-01-01', '2026-01-02'] as $buildId) {
        mkdir($root.'/builds/'.$buildId.'/valhalla', 0777, true);
        file_put_contents($root.'/builds/'.$buildId.'/valhalla/valhalla_tiles.tar', 'tiles');
        file_put_contents($root.'/builds/'.$buildId.'/valhalla/valhalla.json', '{}');
        $regions = $buildId === '2026-01-01' ? [['name' => 'berlin']] : [['name' => 'berlin'], ['name' => 'hessen']];
        file_put_contents($root.'/builds/'.$buildId.'/manifest.json', json_encode(['regions' => $regions], JSON_THROW_ON_ERROR));
    }
    symlink($root.'/builds/2026-01-01/valhalla', $root.'/tiles');

    file_put_contents($root.'/bin/docker', "#!/bin/bash\nprintf '%s\\n' \"\$*\" >> \"\${STUB_ROOT}/docker.log\"\nstatus_file=\"\${STUB_ROOT}/docker.statuses\"\nstatus=\"\$(head -n 1 \"\${status_file}\")\"\nsed -i 1d \"\${status_file}\"\nexit \"\${status:-0}\"\n");
    file_put_contents($root.'/docker.statuses', $dockerStatuses);
    file_put_contents($root.'/smoke.sh', "#!/bin/bash\nprintf 'smoke\\n' >> \"\${STUB_ROOT}/smoke.log\"\nprintf '%s\\n' \"\${DELI_GEO_SMOKE_REGIONS-unset}\" >> \"\${STUB_ROOT}/regions.log\"\nstatus_file=\"\${STUB_ROOT}/smoke.statuses\"\nstatus=\"\$(head -n 1 \"\${status_file}\")\"\nsed -i 1d \"\${status_file}\"\nexit \"\${status}\"\n");
    file_put_contents($root.'/smoke.statuses', $smokeStatuses);
    chmod($root.'/bin/docker', 0755);
    chmod($root.'/smoke.sh', 0755);

    return [
        'root' => $root,
        'builds' => $root.'/builds',
        'link' => $root.'/tiles',
        'env' => [
            'PATH' => $root.'/bin:'.getenv('PATH'),
            'STUB_ROOT' => $root,
            'DELI_GEO_TILES_LINK' => $root.'/tiles',
            'DELI_GEO_COMPOSE_FILE' => $root.'/compose.yaml',
            'DELI_GEO_SMOKE_SCRIPT' => $root.'/smoke.sh',
        ],
    ];
}

/**
 * @param  array{root: string, builds: string, link: string, env: array<string, string>}  $sandbox
 * @return array{exitCode: int, stdout: string, stderr: string}
 */
function runActivation(array $sandbox, string $buildId, string $script = 'build/scripts/activate_tiles.sh'): array
{
    $process = proc_open(
        ['bash', $script, $sandbox['builds'], $buildId],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 3),
        $sandbox['env'],
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exitCode' => proc_close($process), 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
}

/**
 * @param  array{root: string, builds: string, link: string, env: array<string, string>}  $sandbox
 * @return array{attempts: list<array<string, mixed>>, rejected_build_ids: list<string>}
 */
function readActivationStatus(array $sandbox): array
{
    return json_decode((string) file_get_contents($sandbox['builds'].'/status.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('refuses a rejected build without touching the link', function (): void {
    $sandbox = makeActivationSandbox("0\n");
    exec('bash build/scripts/status.sh reject '.escapeshellarg($sandbox['builds']).' 2026-01-02 broken');

    $result = runActivation($sandbox, '2026-01-02');

    expect($result['exitCode'])->toBe(2)
        ->and($result['stderr'])->toContain('Build 2026-01-02 is rejected')
        ->and(readlink($sandbox['link']))->toBe($sandbox['root'].'/builds/2026-01-01/valhalla')
        ->and(file_exists($sandbox['root'].'/docker.log'))->toBeFalse();
});

it('switches back, rejects the build and exits 1 when the smoke test fails', function (): void {
    $sandbox = makeActivationSandbox("1\n0\n");

    $result = runActivation($sandbox, '2026-01-02');
    $status = readActivationStatus($sandbox);

    expect($result['exitCode'])->toBe(1)
        ->and(readlink($sandbox['link']))->toBe($sandbox['root'].'/builds/2026-01-01/valhalla')
        ->and(trim((string) file_get_contents($sandbox['root'].'/smoke.log')))->toBe("smoke\nsmoke")
        ->and($status['rejected_build_ids'])->toBe(['2026-01-02'])
        ->and($status['attempts'])->toHaveCount(2)
        ->and($status['attempts'][0])->toMatchArray(['kind' => 'rejection', 'reason' => 'tile smoke test failed'])
        ->and($status['attempts'][1])->toMatchArray(['kind' => 'activation', 'build_id' => '2026-01-02', 'outcome' => 'switched_back']);
});

it('exits 3 when the previous tiles fail their smoke test too', function (): void {
    $sandbox = makeActivationSandbox("1\n1\n");

    $result = runActivation($sandbox, '2026-01-02');
    $status = readActivationStatus($sandbox);

    expect($result['exitCode'])->toBe(3)
        ->and($status['attempts'][1]['outcome'])->toBe('unhealthy')
        ->and($status['rejected_build_ids'])->toBe(['2026-01-02']);
});

it('exits 3 when nothing was active before', function (): void {
    $sandbox = makeActivationSandbox("1\n");
    unlink($sandbox['link']);

    $result = runActivation($sandbox, '2026-01-02');

    expect($result['exitCode'])->toBe(3)
        ->and(readActivationStatus($sandbox)['attempts'][1]['outcome'])->toBe('unhealthy');
});

it('treats a Valhalla start failure like a failed smoke test', function (): void {
    $sandbox = makeActivationSandbox("0\n", "1\n0\n");

    $result = runActivation($sandbox, '2026-01-02');
    $status = readActivationStatus($sandbox);

    expect($result['exitCode'])->toBe(1)
        ->and(readlink($sandbox['link']))->toBe($sandbox['root'].'/builds/2026-01-01/valhalla')
        ->and(trim((string) file_get_contents($sandbox['root'].'/smoke.log')))->toBe('smoke')
        ->and($status['rejected_build_ids'])->toBe(['2026-01-02'])
        ->and($status['attempts'][0])->toMatchArray(['kind' => 'rejection', 'reason' => 'tile activation failed'])
        ->and($status['attempts'][1]['outcome'])->toBe('switched_back');
});

it('exits 3 when Valhalla fails to start on the previous tiles too', function (): void {
    $sandbox = makeActivationSandbox('', "1\n1\n");

    $result = runActivation($sandbox, '2026-01-02');
    $status = readActivationStatus($sandbox);

    expect($result['exitCode'])->toBe(3)
        ->and($status['attempts'][1]['outcome'])->toBe('unhealthy')
        ->and($status['rejected_build_ids'])->toBe(['2026-01-02']);
});

it('records an activation', function (): void {
    $sandbox = makeActivationSandbox("0\n");

    $result = runActivation($sandbox, '2026-01-02');
    $status = readActivationStatus($sandbox);

    expect($result['exitCode'])->toBe(0)
        ->and(readlink($sandbox['link']))->toBe($sandbox['root'].'/builds/2026-01-02/valhalla')
        ->and($status['attempts'])->toHaveCount(1)
        ->and($status['attempts'][0])->toMatchArray(['kind' => 'activation', 'build_id' => '2026-01-02', 'outcome' => 'activated'])
        ->and($status['rejected_build_ids'])->toBe([])
        ->and($result['stderr'])->not->toContain('[ERROR]');
});

it('derives the smoke regions from the manifests and lets the variable win', function (): void {
    $sandbox = makeActivationSandbox("1\n0\n");
    runActivation($sandbox, '2026-01-02');

    expect(trim((string) file_get_contents($sandbox['root'].'/regions.log')))->toBe("berlin,hessen\nberlin");

    $explicit = makeActivationSandbox("0\n");
    $explicit['env']['DELI_GEO_SMOKE_REGIONS'] = 'hessen';
    runActivation($explicit, '2026-01-02');

    expect(trim((string) file_get_contents($explicit['root'].'/regions.log')))->toBe('hessen');
});

it('refuses while another activation holds the lock', function (): void {
    $sandbox = makeActivationSandbox("0\n");
    $lock = fopen($sandbox['builds'].'/.activation.lock', 'c');
    flock($lock, LOCK_EX);

    $result = runActivation($sandbox, '2026-01-02');
    fclose($lock);

    expect($result['exitCode'])->toBe(2)
        ->and($result['stderr'])->toContain('Another activation is running')
        ->and(readlink($sandbox['link']))->toBe($sandbox['root'].'/builds/2026-01-01/valhalla')
        ->and(file_exists($sandbox['root'].'/docker.log'))->toBeFalse();
});

// Regression: is-rejected exits 1 for "not rejected", so errors must not look like it and let a rejected build through.
it('refuses when the rejection state cannot be read', function (): void {
    $sandbox = makeActivationSandbox("0\n");
    $scripts = $sandbox['root'].'/scripts';
    mkdir($scripts);
    foreach (['activate_tiles.sh', 'common.sh'] as $file) {
        copy(dirname(__DIR__, 3).'/build/scripts/'.$file, $scripts.'/'.$file);
        chmod($scripts.'/'.$file, 0755);
    }
    file_put_contents($scripts.'/status.sh', "#!/bin/bash\nexit 127\n");
    chmod($scripts.'/status.sh', 0755);

    $result = runActivation($sandbox, '2026-01-02', $scripts.'/activate_tiles.sh');

    expect($result['exitCode'])->toBe(2)
        ->and($result['stderr'])->toContain('Cannot read the rejection state of build 2026-01-02')
        ->and(readlink($sandbox['link']))->toBe($sandbox['root'].'/builds/2026-01-01/valhalla');

    unlink($scripts.'/status.sh');
    $missing = runActivation($sandbox, '2026-01-02', $scripts.'/activate_tiles.sh');

    expect($missing['exitCode'])->toBe(2)
        ->and($missing['stderr'])->toContain('status.sh');
});

it('exits 2 for an unexpected error before the link is touched and 3 after it', function (): void {
    $before = makeActivationSandbox("0\n");
    unlink($before['root'].'/builds/2026-01-02/valhalla/valhalla.json');
    chmod($before['builds'], 0555);
    $refused = runActivation($before, '2026-01-02');
    chmod($before['builds'], 0755);

    $after = makeActivationSandbox("0\n");
    mkdir($after['link'].'.new');
    $failed = runActivation($after, '2026-01-02');

    expect($refused['exitCode'])->toBe(2)
        ->and($failed['exitCode'])->toBe(3);
});

// Regression: re-activating the serving build must not switch back to itself and reject it.
it('re-tests the build that already serves without rejecting it', function (): void {
    $sandbox = makeActivationSandbox("0\n1\n");

    $success = runActivation($sandbox, '2026-01-01');
    $failure = runActivation($sandbox, '2026-01-01');
    $status = readActivationStatus($sandbox);

    expect($success['exitCode'])->toBe(0)
        ->and($failure['exitCode'])->toBe(3)
        ->and($status['rejected_build_ids'])->toBe([])
        ->and($status['attempts'])->toHaveCount(2)
        ->and($status['attempts'][0]['outcome'])->toBe('activated')
        ->and($status['attempts'][1]['outcome'])->toBe('unhealthy')
        ->and(readlink($sandbox['link']))->toBe($sandbox['root'].'/builds/2026-01-01/valhalla');
});

// Regression: a failed first activation on the geo server left the link on the rejected build, so the next activation
// took the build for the serving one and changed nothing.
it('removes the link and stops Valhalla when a first activation fails', function (): void {
    $sandbox = makeActivationSandbox("1\n");
    unlink($sandbox['link']);

    $result = runActivation($sandbox, '2026-01-02');

    expect($result['exitCode'])->toBe(3)
        ->and(is_link($sandbox['link']))->toBeFalse()
        ->and((string) file_get_contents($sandbox['root'].'/docker.log'))->toContain('stop valhalla')
        ->and(readActivationStatus($sandbox)['rejected_build_ids'])->toBe(['2026-01-02']);
});
