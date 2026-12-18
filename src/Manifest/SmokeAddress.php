<?php

declare(strict_types=1);

namespace DeLiCompanion\Geo\Manifest;

final readonly class SmokeAddress
{
    public function __construct(
        public string $postalCode,
        public string $streetName,
        public string $houseNumber,
    ) {}
}
