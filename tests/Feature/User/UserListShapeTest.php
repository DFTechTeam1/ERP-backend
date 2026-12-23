<?php

use App\Models\User;
use App\Models\UserLoginHistory;
use App\Services\UserService;
use Modules\Hrd\Models\Employee;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;

/**
 * UserService::list() is the Laravel re-implementation of the Express
 * `GET /hrd/users` endpoint. The frontend was built against the Express
 * response, so this test pins the contract Laravel must now serve:
 *
 *   envelope : { error:false, message:'Users retrieved successfully', code:200,
 *               data:{ paginated:[...], totalData:int } }
 *   item     : name, email, role, last_login_at, employee_id, uid, role_uid, employee_uid
 *
 * Request params mirror Express: page, limit, name (employee name LIKE),
 * email (LIKE), role_uid (role id). Ordering is created_at DESC.
 */
function userListSvc(): UserService
{
    return app(UserService::class);
}

function userListRole(string $name): Role
{
    return Role::create(['name' => $name, 'guard_name' => 'sanctum']);
}

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $this->actor = User::factory()->create();
    $this->actor->assignRole(userListRole('actor-role'));
    actingAs($this->actor);
});

it('returns the Express /hrd/users envelope and item shape', function () {
    $employee = Employee::factory()->withUser()->create(['name' => 'Budi Santoso']);
    $user = User::where('employee_id', $employee->id)->firstOrFail();
    $user->assignRole(userListRole('Designer'));
    UserLoginHistory::create(['user_id' => $user->id, 'login_at' => '2026-01-05 14:30:05']);

    request()->merge(['page' => 1, 'limit' => 50]);
    $response = userListSvc()->list();

    expect($response['error'])->toBeFalse()
        ->and($response['message'])->toBe('Users retrieved successfully')
        ->and($response['code'])->toBe(200)
        ->and($response['data']['totalData'])->toBe(User::count());

    $item = collect($response['data']['paginated'])->firstWhere('uid', $user->uid);

    expect(array_keys($item))->toBe([
        'name', 'email', 'role', 'last_login_at', 'employee_id', 'uid', 'role_uid', 'employee_uid',
    ]);

    expect($item['name'])->toBe('Budi Santoso')
        ->and($item['email'])->toBe($user->email)
        ->and($item['role'])->toBe('Designer')
        ->and($item['last_login_at'])->toBe('5 January 2026 14:30:05')
        ->and($item['employee_id'])->toBe($employee->employee_id)
        ->and($item['uid'])->toBe($user->uid)
        ->and($item['role_uid'])->toBe((string) Role::where('name', 'Designer')->first()->id)
        ->and($item['employee_uid'])->toBe($employee->uid);
});

it('falls back to N/A / empty string when employee, role or login are absent', function () {
    // The bare actor has no employee relation and no login history.
    request()->merge(['page' => 1, 'limit' => 50]);
    $response = userListSvc()->list();

    $item = collect($response['data']['paginated'])->firstWhere('uid', $this->actor->uid);

    expect($item['name'])->toBe('N/A')
        ->and($item['employee_id'])->toBe('N/A')
        ->and($item['employee_uid'])->toBe('')
        ->and($item['last_login_at'])->toBe('N/A')
        ->and($item['role'])->toBe('actor-role');
});

it('uses the most recent login for last_login_at', function () {
    $employee = Employee::factory()->withUser()->create();
    $user = User::where('employee_id', $employee->id)->firstOrFail();

    UserLoginHistory::create(['user_id' => $user->id, 'login_at' => '2025-02-01 08:00:00']);
    UserLoginHistory::create(['user_id' => $user->id, 'login_at' => '2026-03-10 21:15:45']);

    request()->merge(['page' => 1, 'limit' => 50]);
    $response = userListSvc()->list();

    $item = collect($response['data']['paginated'])->firstWhere('uid', $user->uid);

    expect($item['last_login_at'])->toBe('10 March 2026 21:15:45');
});

it('filters by email (case-insensitive LIKE)', function () {
    $employee = Employee::factory()->withUser()->create();
    $user = User::where('employee_id', $employee->id)->firstOrFail();
    $user->update(['email' => 'unique.target@dfactory.test']);

    request()->merge(['page' => 1, 'limit' => 50, 'email' => 'UNIQUE.TARGET']);
    $response = userListSvc()->list();

    $emails = collect($response['data']['paginated'])->pluck('email');

    expect($emails)->toContain('unique.target@dfactory.test')
        ->and($emails)->not->toContain($this->actor->email)
        ->and($response['data']['totalData'])->toBe(1);
});

it('filters by name against the employee relation', function () {
    $match = Employee::factory()->withUser()->create(['name' => 'Siti Rahma']);
    Employee::factory()->withUser()->create(['name' => 'Andi Wijaya']);

    request()->merge(['page' => 1, 'limit' => 50, 'name' => 'siti']);
    $response = userListSvc()->list();

    $names = collect($response['data']['paginated'])->pluck('name');

    expect($names)->toContain('Siti Rahma')
        ->and($names)->not->toContain('Andi Wijaya')
        ->and($names)->not->toContain('N/A') // excludes users without an employee
        ->and($response['data']['totalData'])->toBe(1);
});

it('filters by role_uid against the role id', function () {
    $role = userListRole('Finance');
    $employee = Employee::factory()->withUser()->create();
    $user = User::where('employee_id', $employee->id)->firstOrFail();
    $user->assignRole($role);

    request()->merge(['page' => 1, 'limit' => 50, 'role_uid' => (string) $role->id]);
    $response = userListSvc()->list();

    $uids = collect($response['data']['paginated'])->pluck('uid');

    expect($uids)->toContain($user->uid)
        ->and($uids)->not->toContain($this->actor->uid)
        ->and($response['data']['totalData'])->toBe(1);
});
