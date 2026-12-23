<?php

namespace App\Data\Production\Lead;

use Spatie\LaravelData\Data;

/**
 * Payload for updating a single cell/column of a project lead row (ported from the Node
 * `updateProjectLedCellDto`). `newValue` is applied to the field mapped from `column`; when
 * `isColor` is true the value is stored under `column` inside the lead's `cell_options` JSON
 * instead of the mapped field.
 */
class UpdateLeadColumnData extends Data
{
    public function __construct(
        public readonly string $column,
        public readonly mixed $newValue = null,
        public readonly mixed $oldValue = null,
        public readonly bool $isColor = false,
        public readonly ?string $backgroundColor = null,
    ) {}
}
