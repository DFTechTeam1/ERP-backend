<?php

use App\Models\User;
use Modules\Company\Models\DivisionBackup;
use Modules\Company\Models\PositionBackup;
use Modules\Hrd\Models\Employee;
use Modules\Hrd\Models\EmployeeTransferHistory;
use Modules\Hrd\Models\EmploymentStatus;
use Modules\Hrd\Models\GreatdayCostCenter;
use Modules\Hrd\Models\GreatdayJobGrade;
use Modules\Hrd\Models\GreatdayWorkLocation;
use Modules\Hrd\Services\EmployeeService;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;

/**
 * EmployeeService::getAllEmployees() is the Laravel re-implementation of the Express endpoint
 * GET /api/v2/hrd/employees. These tests pin the contract the V2 frontend consumes:
 *
 *   envelope : { error:false, message:'Employees retrieved successfully', code:200,
 *               data:{ paginated:[...], totalData:int } }
 *   item     : EmployeeListTableDto (~30 flat fields + nested career_histories[])
 *
 * Request params mirror Express: page, limit, name (LIKE), status (employment_status_id),
 * position (comma-separated position uids). Terminal+active employment statuses are excluded
 * by default. Ordering is created_at DESC.
 */
function empV2Svc(): EmployeeService
{
    return app(EmployeeService::class);
}

function empV2Status(string $code, string $name, bool $terminal = false): EmploymentStatus
{
    return EmploymentStatus::factory()->create([
        'code' => $code,
        'name' => $name,
        'is_active' => true,
        'is_terminal' => $terminal,
    ]);
}

/**
 * Build a transfer-history row. The table has many NOT NULL, FK-constrained columns with no
 * default, so this spins up placeholder referenced rows and force-writes them, letting callers
 * pass only the fields their assertion cares about.
 */
function empV2History(array $overrides): EmployeeTransferHistory
{
    $position = PositionBackup::factory()->create();
    $workLocation = GreatdayWorkLocation::factory()->create();
    $costCenter = GreatdayCostCenter::factory()->create();
    $status = EmploymentStatus::factory()->create(['is_active' => true, 'is_terminal' => false]);
    $ref = Employee::factory()->create();

    return EmployeeTransferHistory::forceCreate(array_merge([
        'from_position_id' => $position->id,
        'from_position_name' => '',
        'to_position_id' => $position->id,
        'to_position_name' => '',
        'from_work_location_id' => $workLocation->id,
        'to_work_location_id' => $workLocation->id,
        'from_work_location_name' => '',
        'to_work_location_name' => '',
        'from_cost_center_id' => $costCenter->id,
        'to_cost_center_id' => $costCenter->id,
        'from_cost_center_name' => '',
        'to_cost_center_name' => '',
        'transfer_type' => 'MUTATION',
        'effective_date' => date('Y-m-d'),
        'transferred_by' => $ref->id,
        'status' => 'pending',
        'to_boss_id' => $ref->id,
        'to_boss_name' => '',
        'from_boss_id' => $ref->id,
        'from_boss_name' => '',
        'to_employment_status_id' => $status->id,
        'to_employment_status_name' => '',
        'from_employment_status_id' => $status->id,
        'from_employment_status_name' => '',
    ], $overrides));
}

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    actingAs(User::factory()->create());
});

it('returns the Express /api/v2/hrd/employees envelope, item shape and career_histories', function () {
    $division = DivisionBackup::create(['name' => 'Creative', 'greatday_position_id' => 1]);
    $position = PositionBackup::create(['name' => 'Animator', 'division_id' => $division->id, 'greatday_position_id' => 2]);
    $activeStatus = empV2Status('PERM', 'Permanent');

    GreatdayJobGrade::create(['name' => 'Grade A', 'code' => 'GA']);
    GreatdayCostCenter::factory()->create(['name_en' => 'Creative CC', 'code' => 'CC1']);

    // Nested career-history targets.
    $toPosition = PositionBackup::create(['name' => 'Senior Animator', 'division_id' => $division->id, 'greatday_position_id' => 3]);
    $toWorkLocation = GreatdayWorkLocation::factory()->create(['name' => 'HQ Surabaya', 'code' => 'HQ']);
    $toCostCenter = GreatdayCostCenter::factory()->create(['name_en' => 'Target CC', 'code' => 'CC2']);
    $toEmploymentStatus = empV2Status('CONTRACT', 'Contract');
    $boss = Employee::factory()->create(['position_id' => $position->id]);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $role = Role::create(['name' => 'Animator Role', 'guard_name' => 'sanctum']);
    $user->assignRole($role);

    $employee = Employee::factory()->create([
        'name' => 'Rangga Pratama',
        'position_id' => $position->id,
        'employment_status_id' => $activeStatus->id,
        'boss_id' => $boss->id,
        'user_id' => $user->id,
        'greatday_job_grade' => 'GA',
        'greatday_cost_center' => 'CC1',
        'greatday_work_location' => 'HQ',
        'greatday_emp_id' => 'GD-123',
        'join_date' => '2024-03-05',
    ]);

    empV2History([
        'employee_id' => $employee->id,
        'transfer_type' => 'MUTATION',
        'to_position_id' => $toPosition->id,
        'to_position_name' => 'Senior Animator',
        'to_work_location_id' => $toWorkLocation->id,
        'to_cost_center_id' => $toCostCenter->id,
        'to_cost_center_name' => 'Target CC',
        'to_employment_status_id' => $toEmploymentStatus->id,
        'to_boss_id' => $boss->id,
        'to_boss_name' => $boss->name,
        'from_position_name' => 'Animator',
        'from_work_location_name' => 'Old WL',
        'from_cost_center_name' => 'Old CC',
        'from_boss_name' => 'Old Boss',
        'from_employment_status_name' => 'Old Status',
        'effective_date' => '2025-06-01',
    ]);

    request()->merge(['page' => 1, 'limit' => 50]);
    $response = empV2Svc()->getAllEmployees();

    expect($response['error'])->toBeFalse()
        ->and($response['message'])->toBe('Employees retrieved successfully')
        ->and($response['code'])->toBe(200);

    $item = collect($response['data']['paginated'])->firstWhere('uid', $employee->uid);

    expect(array_keys($item))->toBe([
        'uid', 'employee_id', 'name', 'photo', 'position', 'division', 'job_grade', 'job_grade_name',
        'join_date', 'work_location', 'supervisor', 'manager', 'cost_center_code', 'cost_center_name',
        'is_erp_user', 'status', 'email_verified', 'is_sync_with_greatday', 'email', 'boss_name', 'boss_uid',
        'role_name', 'role_id', 'position_uid', 'career_histories', 'phone', 'employment_status_name',
        'employment_status_code', 'is_have_plan_to_resign',
    ]);

    expect($item['name'])->toBe('Rangga Pratama')
        ->and($item['position'])->toBe('Animator')
        ->and($item['division'])->toBe('Creative')
        ->and($item['job_grade'])->toBe('GA')
        ->and($item['job_grade_name'])->toBe('Grade A')
        ->and($item['join_date'])->toBe('05 Mar 2024')
        ->and($item['work_location'])->toBe('HQ')
        ->and($item['supervisor'])->toBe($boss->name)
        ->and($item['manager'])->toBe($boss->name)
        ->and($item['cost_center_code'])->toBe('CC1')
        ->and($item['cost_center_name'])->toBe('Creative CC')
        ->and($item['is_erp_user'])->toBeTrue()
        ->and($item['status'])->toBe('Permanent')
        ->and($item['email_verified'])->toBeTrue()
        ->and($item['is_sync_with_greatday'])->toBeTrue()
        ->and($item['email'])->toBe($employee->email)
        ->and($item['boss_uid'])->toBe($boss->uid)
        ->and($item['role_name'])->toBe('Animator Role')
        ->and($item['role_id'])->toBe((string) $role->id)
        ->and($item['position_uid'])->toBe($position->uid)
        ->and($item['employment_status_name'])->toBe('Permanent')
        ->and($item['employment_status_code'])->toBe('PERM')
        ->and($item['is_have_plan_to_resign'])->toBeFalse();

    $career = $item['career_histories'][0];

    expect(array_keys($career))->toBe([
        'history_id', 'employee_id', 'transfer_type', 'position_name', 'cost_center_name', 'effective_date',
        'effective_date_raw', 'employment_status_name', 'current_work_location_name', 'current_work_location_code',
        'current_position_uid', 'current_position_name', 'current_role_name', 'current_job_grade_code',
        'current_job_grade_name', 'current_cost_center_code', 'current_cost_center_name', 'current_boss_name',
        'current_boss_uid', 'current_employment_status_code', 'current_employment_status_name',
        'previous_position_name', 'previous_work_location_name', 'previous_cost_center_name',
        'previous_boss_name', 'previous_employment_status_name',
    ]);

    expect($career['transfer_type'])->toBe('MUTATION')
        ->and($career['position_name'])->toBe('Senior Animator')
        ->and($career['effective_date'])->toBe('1 June 2025')
        ->and($career['employment_status_name'])->toBe('Permanent') // parent employee's current status
        ->and($career['current_work_location_name'])->toBe('HQ Surabaya')
        ->and($career['current_work_location_code'])->toBe('HQ')
        ->and($career['current_position_uid'])->toBe($toPosition->uid)
        ->and($career['current_position_name'])->toBe('Senior Animator')
        ->and($career['current_role_name'])->toBe('Animator Role')
        ->and($career['current_job_grade_code'])->toBe('GA')
        ->and($career['current_job_grade_name'])->toBe('Grade A')
        ->and($career['current_cost_center_code'])->toBe('CC2')
        ->and($career['current_cost_center_name'])->toBe('Target CC')
        ->and($career['current_boss_name'])->toBe($boss->name)
        ->and($career['current_boss_uid'])->toBe($boss->uid)
        ->and($career['current_employment_status_code'])->toBe('CONTRACT')
        ->and($career['current_employment_status_name'])->toBe('Contract')
        ->and($career['previous_position_name'])->toBe('Animator')
        ->and($career['previous_work_location_name'])->toBe('Old WL')
        ->and($career['previous_cost_center_name'])->toBe('Old CC')
        ->and($career['previous_boss_name'])->toBe('Old Boss')
        ->and($career['previous_employment_status_name'])->toBe('Old Status');
});

it('excludes employees in an active terminal status by default', function () {
    $active = Employee::factory()->create(['employment_status_id' => empV2Status('PERM', 'Permanent')->id]);
    $terminated = Employee::factory()->create(['employment_status_id' => empV2Status('RESIGNED', 'Resigned', terminal: true)->id]);

    request()->merge(['page' => 1, 'limit' => 50]);
    $uids = collect(empV2Svc()->getAllEmployees()['data']['paginated'])->pluck('uid');

    expect($uids)->toContain($active->uid)
        ->and($uids)->not->toContain($terminated->uid);
});

it('filters by an explicit employment status id', function () {
    $statusA = empV2Status('A', 'Status A');
    $statusB = empV2Status('B', 'Status B');
    $a = Employee::factory()->create(['employment_status_id' => $statusA->id]);
    $b = Employee::factory()->create(['employment_status_id' => $statusB->id]);

    request()->merge(['page' => 1, 'limit' => 50, 'status' => (string) $statusA->id]);
    $response = empV2Svc()->getAllEmployees();
    $uids = collect($response['data']['paginated'])->pluck('uid');

    expect($uids)->toContain($a->uid)
        ->and($uids)->not->toContain($b->uid)
        ->and($response['data']['totalData'])->toBe(1);
});

it('filters by name and by position uids', function () {
    $status = empV2Status('PERM', 'Permanent');
    $division = DivisionBackup::create(['name' => 'Ops', 'greatday_position_id' => 5]);
    $posA = PositionBackup::create(['name' => 'Pos A', 'division_id' => $division->id, 'greatday_position_id' => 6]);
    $posB = PositionBackup::create(['name' => 'Pos B', 'division_id' => $division->id, 'greatday_position_id' => 7]);

    $alpha = Employee::factory()->create(['name' => 'Alpha One', 'employment_status_id' => $status->id, 'position_id' => $posA->id]);
    $beta = Employee::factory()->create(['name' => 'Beta Two', 'employment_status_id' => $status->id, 'position_id' => $posB->id]);

    request()->merge(['page' => 1, 'limit' => 50, 'name' => 'alpha']);
    $names = collect(empV2Svc()->getAllEmployees()['data']['paginated'])->pluck('name');
    expect($names)->toContain('Alpha One')->and($names)->not->toContain('Beta Two');

    request()->merge(['page' => 1, 'limit' => 50, 'name' => null, 'position' => $posB->uid]);
    $uids = collect(empV2Svc()->getAllEmployees()['data']['paginated'])->pluck('uid');
    expect($uids)->toContain($beta->uid)->and($uids)->not->toContain($alpha->uid);
});

it('flags is_have_plan_to_resign only for a future TERMINATION', function () {
    $status = empV2Status('PERM', 'Permanent');

    $planning = Employee::factory()->create(['employment_status_id' => $status->id]);
    empV2History([
        'employee_id' => $planning->id,
        'transfer_type' => 'TERMINATION',
        'effective_date' => now()->addDays(30)->format('Y-m-d'),
    ]);

    $pastResign = Employee::factory()->create(['employment_status_id' => $status->id]);
    empV2History([
        'employee_id' => $pastResign->id,
        'transfer_type' => 'TERMINATION',
        'effective_date' => now()->subDays(30)->format('Y-m-d'),
    ]);

    request()->merge(['page' => 1, 'limit' => 50]);
    $paginated = collect(empV2Svc()->getAllEmployees()['data']['paginated']);

    expect($paginated->firstWhere('uid', $planning->uid)['is_have_plan_to_resign'])->toBeTrue()
        ->and($paginated->firstWhere('uid', $pastResign->uid)['is_have_plan_to_resign'])->toBeFalse();
});
