<?php

namespace App\Data\Hrd\Resign;

use Spatie\LaravelData\Data;

class ActiveTaskListData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $board,
        public readonly string $project,
        public readonly string $status,
        public readonly string $status_color,
        public readonly ?string $due_date = null,
    ) {}
}
