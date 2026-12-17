<?php

declare(strict_types=1);

/**
 * @param  list<string>  $arguments
 * @param  array<string, string>|null  $environment
 * @return array{exitCode: int, stdout: string, stderr: string}
 */
function runStatusScript(array $arguments, ?array $environment = null): array
{
    $process = proc_open(
        ['bash', 'build/scripts/status.sh', ...$arguments],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 3),
        $environment,
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exitCode' => proc_close($process), 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
}

function makeStatusBuildsDirectory(): string
{
    $directory = sys_get_temp_dir().'/deli-geo-status-'.bin2hex(random_bytes(4));
    mkdir($directory);

    return $directory;
}

/**
 * @return array{attempts: list<array<string, mixed>>, rejected_build_ids: list<string>}
 */
function readStatusFile(string $directory): array
{
    return json_decode((string) file_get_contents($directory.'/status.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('records attempts newest last and keeps fifty', function (): void {
    $directory = makeStatusBuildsDirectory();

    $first = runStatusScript(['record', $directory, 'build', '2026-01-01', 'failed', '2026-01-01T02:00:00Z', 'tiles']);
    $second = runStatusScript(['record', $directory, 'activation', '2026-01-01', 'activated', '2026-01-01T03:00:00Z']);
    $status = readStatusFile($directory);

    expect($first['exitCode'])->toBe(0)
        ->and($second['exitCode'])->toBe(0)
        ->and($status['rejected_build_ids'])->toBe([])
        ->and($status['attempts'])->toHaveCount(2)
        ->and($status['attempts'][0])->toMatchArray([
            'kind' => 'build',
            'build_id' => '2026-01-01',
            'outcome' => 'failed',
            'started_at' => '2026-01-01T02:00:00Z',
            'failed_step' => 'tiles',
            'reason' => null,
        ])
        ->and($status['attempts'][0]['finished_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/')
        ->and($status['attempts'][1]['kind'])->toBe('activation')
        ->and($status['attempts'][1]['failed_step'])->toBeNull();

    foreach (range(1, 52) as $number) {
        runStatusScript(['record', $directory, 'build', '2026-02-01', 'published', sprintf('2026-02-01T00:00:%02dZ', $number % 60)]);
    }
    $status = readStatusFile($directory);

    expect($status['attempts'])->toHaveCount(50)
        ->and($status['attempts'][49]['started_at'])->toBe('2026-02-01T00:00:52Z');
});

it('rejects and releases a build', function (): void {
    $directory = makeStatusBuildsDirectory();

    runStatusScript(['reject', $directory, '2026-01-01', 'tile smoke test failed']);
    runStatusScript(['reject', $directory, '2026-01-01', 'tile smoke test failed']);
    $rejected = readStatusFile($directory);

    expect($rejected['rejected_build_ids'])->toBe(['2026-01-01'])
        ->and($rejected['attempts'][0])->toMatchArray([
            'kind' => 'rejection',
            'build_id' => '2026-01-01',
            'outcome' => 'rejected',
            'reason' => 'tile smoke test failed',
            'failed_step' => null,
        ]);

    runStatusScript(['release', $directory, '2026-01-01']);
    $released = readStatusFile($directory);

    expect($released['rejected_build_ids'])->toBe([])
        ->and(end($released['attempts']))->toMatchArray(['kind' => 'rejection', 'outcome' => 'released', 'reason' => null]);
});

it('answers is-rejected by exit status', function (): void {
    $directory = makeStatusBuildsDirectory();

    expect(runStatusScript(['is-rejected', $directory, '2026-01-01'])['exitCode'])->toBe(1);

    runStatusScript(['reject', $directory, '2026-01-01', 'bad']);

    expect(runStatusScript(['is-rejected', $directory, '2026-01-01'])['exitCode'])->toBe(0)
        ->and(runStatusScript(['is-rejected', $directory, '2026-01-02'])['exitCode'])->toBe(1);
});

it('starts over from a corrupt status file', function (): void {
    $directory = makeStatusBuildsDirectory();
    file_put_contents($directory.'/status.json', '{not json');

    expect(runStatusScript(['is-rejected', $directory, '2026-01-01'])['exitCode'])->toBe(1);

    $result = runStatusScript(['record', $directory, 'build', '2026-01-01', 'published', '2026-01-01T02:00:00Z']);

    expect($result['exitCode'])->toBe(0)
        ->and(file_get_contents($directory.'/status.json.corrupt'))->toBe('{not json')
        ->and(readStatusFile($directory)['attempts'])->toHaveCount(1);
});

it('refuses unknown commands and arguments', function (): void {
    $directory = makeStatusBuildsDirectory();

    expect(runStatusScript(['frobnicate', $directory])['exitCode'])->toBe(1)
        ->and(runStatusScript(['record', $directory, 'build', '2026-01-01', 'activated', '2026-01-01T02:00:00Z'])['exitCode'])->toBe(1)
        ->and(runStatusScript(['reject', $directory, 'not-a-date', 'x'])['exitCode'])->toBe(1);
});

it('answers not rejected without logging an error', function (): void {
    $directory = makeStatusBuildsDirectory();
    $result = runStatusScript(['is-rejected', $directory, '2026-01-01']);

    expect($result['exitCode'])->toBe(1)
        ->and($result['stderr'])->toBe('');
});

it('exits 2 when is-rejected cannot answer', function (): void {
    $directory = makeStatusBuildsDirectory();

    expect(runStatusScript(['is-rejected', $directory])['exitCode'])->toBe(2)
        ->and(runStatusScript(['is-rejected', $directory, 'yesterday'])['exitCode'])->toBe(2);
});

it('exits 2 when jq fails with a status other than true or false', function (): void {
    // Regression: any jq status except 0 and 1 collapsed into "not rejected" (1).
    $directory = makeStatusBuildsDirectory();
    $stubDirectory = makeStatusBuildsDirectory();
    file_put_contents($stubDirectory.'/jq', "#!/bin/bash\nexit 5\n");
    chmod($stubDirectory.'/jq', 0755);

    $result = runStatusScript(['is-rejected', $directory, '2026-01-01'], ['PATH' => $stubDirectory.':'.getenv('PATH')]);

    expect($result['exitCode'])->toBe(2)
        ->and($result['stderr'])->toContain('status 5');
});

it('accepts a deferred activation and an upload step written by a host wrapper', function (): void {
    $directory = makeStatusBuildsDirectory();

    $deferred = runStatusScript(['record', $directory, 'activation', '2026-01-01', 'deferred', '2026-01-01T02:00:00Z']);
    $upload = runStatusScript(['record', $directory, 'build', '2026-01-01', 'failed', '2026-01-01T02:00:00Z', 'upload']);
    $invalid = runStatusScript(['record', $directory, 'build', '2026-01-01', 'failed', '2026-01-01T02:00:00Z', 'Bad Step!']);

    expect($deferred['exitCode'])->toBe(0)
        ->and($upload['exitCode'])->toBe(0)
        ->and($invalid['exitCode'])->toBe(1)
        ->and(readStatusFile($directory)['attempts'])->toHaveCount(2)
        ->and(readStatusFile($directory)['attempts'][1]['failed_step'])->toBe('upload');
});

// Regression: rejection is keyed by build id, so a build id that is published again must not stay rejected.
it('lifts the rejection when the build id is published again', function (): void {
    $directory = makeStatusBuildsDirectory();
    runStatusScript(['reject', $directory, '2026-01-01', 'bad']);
    runStatusScript(['reject', $directory, '2026-01-02', 'bad']);

    runStatusScript(['record', $directory, 'build', '2026-01-01', 'published', '2026-01-03T02:00:00Z']);
    $status = readStatusFile($directory);

    expect($status['rejected_build_ids'])->toBe(['2026-01-02'])
        ->and(end($status['attempts']))->toMatchArray(['kind' => 'build', 'build_id' => '2026-01-01', 'outcome' => 'published']);
});
