<?php

declare(strict_types=1);

/**
 * @return array{float, float, float, float} min_lon, min_lat, max_lon, max_lat of the region polygon
 */
function smokeRegionBoundingBox(string $name): array
{
    $feature = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/build/regions/'.$name.'.geojson'), true, flags: JSON_THROW_ON_ERROR);
    $polygons = $feature['geometry']['type'] === 'Polygon' ? [$feature['geometry']['coordinates']] : $feature['geometry']['coordinates'];
    $longitudes = [];
    $latitudes = [];

    foreach ($polygons as $rings) {
        foreach ($rings as $ring) {
            foreach ($ring as [$longitude, $latitude]) {
                $longitudes[] = $longitude;
                $latitudes[] = $latitude;
            }
        }
    }

    return [min($longitudes), min($latitudes), max($longitudes), max($latitudes)];
}

/**
 * @return array{depot: array{float, float}, stops: list<array{float, float}>, addresses: list<array{postal_code: string, street_name: string, house_number: string}>}
 */
function readSmokeFile(string $name): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/build/regions/'.$name.'.smoke.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('gives every region a complete smoke file', function (string $name): void {
    $smoke = readSmokeFile($name);
    [$minLon, $minLat, $maxLon, $maxLat] = smokeRegionBoundingBox($name);

    expect($smoke['stops'])->toHaveCount(4)
        ->and($smoke['addresses'])->not->toBeEmpty();

    foreach ([$smoke['depot'], ...$smoke['stops']] as $point) {
        expect($point)->toHaveCount(2)
            ->and($point[0])->toBeBetween($minLon, $maxLon)
            ->and($point[1])->toBeBetween($minLat, $maxLat);
    }

    foreach ($smoke['addresses'] as $address) {
        expect(array_keys($address))->toBe(['postal_code', 'street_name', 'house_number'])
            ->and($address['postal_code'])->toBeString()->not->toBeEmpty()
            ->and($address['street_name'])->toBeString()->not->toBeEmpty()
            ->and($address['house_number'])->toBeString()->not->toBeEmpty();
    }
})->with(['berlin', 'rheinland-pfalz', 'hessen', 'baden-wuerttemberg']);

it('writes the smoke addresses of the selected regions into the manifest', function (): void {
    $repositoryRoot = dirname(__DIR__, 3);
    $dataDirectory = sys_get_temp_dir().'/deli-geo-publish-'.bin2hex(random_bytes(4));
    $workDirectory = $dataDirectory.'/work';
    mkdir($workDirectory.'/valhalla', 0777, true);
    mkdir($workDirectory.'/map', 0777, true);
    mkdir($dataDirectory.'/cache', 0777, true);
    mkdir($dataDirectory.'/builds', 0777, true);

    foreach (['addresses.geojsonseq.gz', 'postcode-areas.geojsonseq.gz', 'valhalla/valhalla_tiles.tar', 'valhalla/admins.sqlite', 'valhalla/valhalla.json', 'map/map.pmtiles'] as $stub) {
        file_put_contents($workDirectory.'/'.$stub, 'stub');
    }
    file_put_contents($workDirectory.'/map-sources.json', '{"basemap": {"url": "https://example.test/basemap.pmtiles"}}');
    file_put_contents($dataDirectory.'/cache/source.json', '{"url": "https://example.test/source.osm.pbf"}');

    $process = proc_open(
        ['bash', 'build/scripts/publish.sh'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $repositoryRoot,
        [
            'PATH' => (string) getenv('PATH'),
            'DELI_GEO_DATA_DIRECTORY' => $dataDirectory,
            'DELI_GEO_REGIONS' => 'hessen,berlin',
            'DELI_GEO_BUILD_ID' => '2026-12-17',
        ],
    );
    stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    expect($exitCode)->toBe(0, (string) $stderr);

    $manifest = json_decode((string) file_get_contents($dataDirectory.'/builds/2026-12-17/manifest.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['smoke_addresses'])->toBe([...readSmokeFile('hessen')['addresses'], ...readSmokeFile('berlin')['addresses']])
        ->and($manifest['smoke_addresses'])->toHaveCount(5)
        ->and($manifest['smoke_addresses'][0])->toBe(['postal_code' => '65183', 'street_name' => 'Marktstraße', 'house_number' => '16'])
        ->and($manifest['smoke_addresses'][4])->toBe(['postal_code' => '10178', 'street_name' => 'Rathausstraße', 'house_number' => '15']);
});
