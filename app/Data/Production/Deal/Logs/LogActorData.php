<?php

namespace App\Data\Production\Deal\Logs;

use Spatie\LaravelData\Data;

class LogActorData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $role,
    ) {}
}
