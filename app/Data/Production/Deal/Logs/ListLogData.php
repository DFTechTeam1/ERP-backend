<?php

namespace App\Data\Production\Deal\Logs;

use Spatie\LaravelData\Data;

class ListLogData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $action,
        public readonly string $title,
        public readonly string $description,
        public readonly ?logactordata $actor,
        public readonly string $created_at,
        public readonly ?object $change,
    ) {}
}
