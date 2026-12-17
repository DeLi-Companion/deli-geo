<?php

declare(strict_types=1);

use DeLiCompanion\Geo\Loading\AddressLoader;
use DeLiCompanion\Geo\Loading\GeoSchema;
use DeLiCompanion\Geo\Manifest\ManifestReader;
use DeLiCompanion\Geo\Tests\Support\FixtureBuild;
use DeLiCompanion\Geo\Tests\Support\TestDatabase;

beforeEach(function (): void {
    $this->connection = TestDatabase::fresh();
    $this->buildsDirectory = FixtureBuild::temporaryDirectory();
    $this->loader = new AddressLoader($this->connection);
});

afterEach(function (): void {
    FixtureBuild::removeDirectory($this->buildsDirectory);
});

it('rejects, lists and releases builds', function (): void {
    (new GeoSchema($this->connection))->createLiveTables();

    $this->loader->reject('2026-10-01', 'smoke test failed');
    $this->loader->reject('2026-11-01', 'too few addresses');
    $this->loader->reject('2026-09-01', 'checksum');
    $this->loader->reject('2026-10-01', 'smoke test failed');

    expect($this->loader->rejectedBuildIds())->toBe(['2026-11-01', '2026-10-01', '2026-09-01']);

    $this->loader->release('2026-10-01');
    $this->loader->release('2000-01-01');

    expect($this->loader->rejectedBuildIds())->toBe(['2026-11-01', '2026-09-01']);
});

it('keeps the reason of the latest rejection', function (): void {
    $this->loader->reject('2026-10-01', 'first reason');
    $this->loader->reject('2026-10-01', 'second reason');

    $row = $this->connection->query('SELECT build_id, reason FROM geo_rejected_builds')->fetchAll(PDO::FETCH_ASSOC);

    expect($row)->toBe([['build_id' => '2026-10-01', 'reason' => 'second reason']]);
});

it('reports the loaded next build until it is activated', function (): void {
    (new GeoSchema($this->connection))->createLiveTables();
    $manifest = (new ManifestReader)->read(FixtureBuild::create(
        $this->buildsDirectory,
        '2026-10-27',
        FixtureBuild::lines('addresses'),
        FixtureBuild::lines('postcode-areas'),
    ));

    expect($this->loader->loadedNextBuildId())->toBeNull();

    $this->loader->load($manifest);

    expect($this->loader->loadedNextBuildId())->toBe('2026-10-27');

    $this->loader->activate($manifest);

    expect($this->loader->loadedNextBuildId())->toBeNull();
});

it('lists no rejected builds before the state table exists', function (): void {
    expect($this->loader->rejectedBuildIds())->toBe([])
        ->and(TestDatabase::exists($this->connection, 'geo_rejected_builds'))->toBeFalse();
});
