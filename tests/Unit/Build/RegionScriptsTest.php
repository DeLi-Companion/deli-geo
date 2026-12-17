<?php

declare(strict_types=1);

/**
 * @return array{exitCode: int, stdout: string, stderr: string}
 */
function runCommonFunction(string $call): array
{
    $repositoryRoot = dirname(__DIR__, 3);
    $process = proc_open(
        ['bash', '-c', 'source build/scripts/common.sh; '.$call],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $repositoryRoot,
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exitCode' => proc_close($process), 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
}

/**
 * @param  array<string, array{float, float, float, float}>  $squares  name => min_lon, min_lat, max_lon, max_lat
 */
function writeRegionSquares(array $squares): string
{
    $directory = sys_get_temp_dir().'/deli-geo-regions-'.bin2hex(random_bytes(4));
    mkdir($directory);

    foreach ($squares as $name => [$minLon, $minLat, $maxLon, $maxLat]) {
        file_put_contents($directory.'/'.$name.'.geojson', json_encode([
            'type' => 'Feature',
            'properties' => ['name' => $name, 'source' => 'https://example.test/'.$name.'.poly'],
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [[[$minLon, $minLat], [$maxLon, $minLat], [$maxLon, $maxLat], [$minLon, $maxLat], [$minLon, $minLat]]],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    return $directory;
}

it('prints the union bounding box of several regions', function (): void {
    $directory = writeRegionSquares(['first' => [1, 2, 3, 4], 'second' => [4, 5, 5, 6]]);

    $result = runCommonFunction('read_union_bbox '.escapeshellarg($directory).' first,second');

    expect($result['exitCode'])->toBe(0)
        ->and(trim($result['stdout']))->toBe('1,2,5,6');
});

it('refuses an unknown region', function (): void {
    $directory = writeRegionSquares(['first' => [1, 2, 3, 4]]);

    $result = runCommonFunction('read_union_bbox '.escapeshellarg($directory).' first,nowhere');

    expect($result['exitCode'])->toBe(1)
        ->and($result['stderr'])->toContain('Unknown region nowhere');
});

it('builds a feature collection of the selected regions', function (): void {
    $directory = writeRegionSquares(['first' => [1, 2, 3, 4], 'second' => [4, 5, 5, 6], 'third' => [7, 8, 9, 10]]);

    $result = runCommonFunction('regions_feature_collection '.escapeshellarg($directory).' second,first');
    $collection = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);

    expect($result['exitCode'])->toBe(0)
        ->and($collection['type'])->toBe('FeatureCollection')
        ->and($collection['features'])->toHaveCount(2)
        ->and($collection['features'][0]['properties']['name'])->toBe('second')
        ->and($collection['features'][1]['properties']['name'])->toBe('first');
});

it('ships a valid polygon for every production region', function (string $name): void {
    $path = dirname(__DIR__, 3).'/build/regions/'.$name.'.geojson';
    $feature = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

    expect($feature['type'])->toBe('Feature')
        ->and($feature['geometry']['type'])->toBeIn(['Polygon', 'MultiPolygon'])
        ->and($feature['properties']['name'])->toBe($name)
        ->and($feature['properties']['source'])->toBe('https://download.geofabrik.de/europe/germany/'.$name.'.poly');

    $polygons = $feature['geometry']['type'] === 'Polygon' ? [$feature['geometry']['coordinates']] : $feature['geometry']['coordinates'];
    $longitudes = [];
    $latitudes = [];

    foreach ($polygons as $rings) {
        foreach ($rings as $ring) {
            expect(count($ring))->toBeGreaterThanOrEqual(4)
                ->and($ring[0])->toBe($ring[count($ring) - 1]);

            foreach ($ring as [$longitude, $latitude]) {
                $longitudes[] = $longitude;
                $latitudes[] = $latitude;
            }
        }
    }

    expect(min($longitudes))->toBeGreaterThanOrEqual(5.8)
        ->and(min($latitudes))->toBeGreaterThanOrEqual(47.2)
        ->and(max($longitudes))->toBeLessThanOrEqual(15.1)
        ->and(max($latitudes))->toBeLessThanOrEqual(55.1);
})->with(['berlin', 'rheinland-pfalz', 'hessen', 'baden-wuerttemberg']);
