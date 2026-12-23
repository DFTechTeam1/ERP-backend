<?php

use Modules\Company\Models\PositionBackup;
use Modules\Hrd\Models\Employee;
use Modules\Hrd\Models\EmploymentStatus;
use Modules\Hrd\Models\GreatdayCostCenter;
use Modules\Hrd\Models\GreatdayWorkLocation;
use Modules\Hrd\Repository\EmployeeTransferHistoryRepository;

use function Pest\Laravel\assertDatabaseHas;

/**
 * Regression for the EmployeeTransferHistory $fillable typos: the array listed 'to_boos_id' and
 * 'from_cost_Center_name', but the real columns are 'to_boss_id' and 'from_cost_center_name'.
 * Because the keys did not match, mass-assigning those (NOT NULL) columns silently dropped them,
 * which made the normal write path (repository store() -> Model::create()) fail / lose data.
 *
 * This test drives the repository with a full payload and asserts both columns persist.
 */
it('persists to_boss_id and from_cost_center_name through the mass-assignment write path', function () {
    $position = PositionBackup::factory()->create();
    $workLocation = GreatdayWorkLocation::factory()->create();
    $costCenter = GreatdayCostCenter::factory()->create();
    $status = EmploymentStatus::factory()->create(['is_active' => true, 'is_terminal' => false]);
    $employee = Employee::factory()->create();
    $boss = Employee::factory()->create();

    $record = app(EmployeeTransferHistoryRepository::class)->store([
        'employee_id' => $employee->id,
        'transfer_type' => 'MUTATION',
        'status' => 'pending',
        'effective_date' => '2026-01-10',
        'transferred_by' => $employee->id,
        'from_position_id' => $position->id,
        'from_position_name' => 'Junior',
        'to_position_id' => $position->id,
        'to_position_name' => 'Senior',
        'from_work_location_id' => $workLocation->id,
        'to_work_location_id' => $workLocation->id,
        'from_work_location_name' => 'HQ',
        'to_work_location_name' => 'Branch',
        'from_cost_center_id' => $costCenter->id,
        'to_cost_center_id' => $costCenter->id,
        'from_cost_center_name' => 'Old Cost Center',
        'to_cost_center_name' => 'New Cost Center',
        'from_boss_id' => $boss->id,
        'from_boss_name' => 'Old Boss',
        'to_boss_id' => $boss->id,
        'to_boss_name' => 'New Boss',
        'from_employment_status_id' => $status->id,
        'from_employment_status_name' => 'Old Status',
        'to_employment_status_id' => $status->id,
        'to_employment_status_name' => 'New Status',
    ]);

    // The two previously-dropped columns are now set on the returned model...
    expect((int) $record->to_boss_id)->toBe($boss->id)
        ->and($record->from_cost_center_name)->toBe('Old Cost Center');

    // ...and written to the database.
    assertDatabaseHas('employee_transfer_histories', [
        'id' => $record->id,
        'to_boss_id' => $boss->id,
        'from_cost_center_name' => 'Old Cost Center',
    ]);
});
