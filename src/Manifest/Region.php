<?php

declare(strict_types=1);

namespace DeLiCompanion\Geo\Manifest;

final readonly class Region
{
    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $boundingBox  min longitude, min latitude, max longitude, max latitude
     */
    public function __construct(
        public string $name,
        public array $boundingBox,
    ) {}
}
