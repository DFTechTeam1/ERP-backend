<?php

namespace App\Data\Employee;

use Spatie\LaravelData\Data;

class TransferHistoryListData extends Data
{
    public function __construct(
        public readonly string $history_id,
        public readonly string $employee_id,
        public readonly string $transfer_type,
        public readonly string $transfer_type_label,
        public readonly string $title,
        public readonly string $position,
        public readonly string $division,
        public readonly string $date_range,
        public readonly string $effective_date,
        public readonly string $effective_date_raw,
        public readonly ?string $notes,

        public readonly string $previous_position_name,
        public readonly string $previous_cost_center_name,
        public readonly string $previous_cost_center_code,
        public readonly string $previous_work_location_name,
        public readonly string $previous_work_location_code,
        public readonly string $previous_employment_status_name,
        public readonly string $previous_employment_status_code,
        public readonly string $previous_boss_name,

        public readonly string $current_position_name,
        public readonly string $current_cost_center_name,
        public readonly string $current_cost_center_code,
        public readonly string $current_work_location_name,
        public readonly string $current_work_location_code,
        public readonly string $current_employment_status_name,
        public readonly string $current_employment_status_code,
        public readonly string $current_boss_name,
    ) {}
}
