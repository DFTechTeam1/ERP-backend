<?php

namespace Modules\Hrd\Http\Controllers\Api;

use App\Enums\Cache\CacheKey;
use App\Enums\Employee\Status;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Modules\Email\Services\WhatsappService;
use Modules\Hrd\Data\Employee\BulkSyncEmployeeData;
use Modules\Hrd\Data\Employee\EmployeeChangeSyncData;
use Modules\Hrd\Data\Employee\LinkEmployeeData;
use Modules\Hrd\Data\Resign\ResignData;
use Modules\Hrd\Http\Requests\Employee\AddAsUser;
use Modules\Hrd\Http\Requests\Employee\Create;
use Modules\Hrd\Http\Requests\Employee\EmergencyContact;
use Modules\Hrd\Http\Requests\Employee\Family;
use Modules\Hrd\Http\Requests\Employee\Update;
use Modules\Hrd\Http\Requests\Employee\UpdateBasicInfo;
use Modules\Hrd\Http\Requests\Employee\UpdateEmployeeV2;
use Modules\Hrd\Http\Requests\Employee\UpdateEmployment;
use Modules\Hrd\Http\Requests\Employee\UpdateIdentity;
use Modules\Hrd\Http\Requests\ResendVerification;
use Modules\Hrd\Models\Employee;
use Modules\Hrd\Repository\EmployeeRepository;
use Modules\Hrd\Services\EmployeeService;

class EmployeeController extends Controller
{
    private $employeeService;

    private $repo;

    public function __construct(
        EmployeeService $employeeService,
        EmployeeRepository $repo
    ) {
        $this->employeeService = $employeeService;

        $this->repo = $repo;
    }

    /**
     * Get list of data
     *
     * @return JsonResponse
     */
    public function list()
    {
        $selects = [
            'id',
            'uid',
            'name',
            'address',
            'employee_id',
            'nickname',
            'branch_id',
            'position_id',
            'level_staff',
            'status',
            'join_date',
            'end_date',
            'email',
            'date_of_birth',
            'place_of_birth',
            'phone',
            'religion',
            'gender',
            'martial_status',
            'user_id',
            'nickname',
        ];

        return apiResponse(
            $this->employeeService->list(
                implode(',', $selects),
                '',
                [
                    'position:id,uid,name',
                    'user:id,uid,email,employee_id',
                    'branch:id,short_name',
                    'jobLevel:id,name',
                    'resignData:id,employee_id,resign_date',
                ]
            )
        );
    }

    /**
     * V2 employee table listing, migrated from Express GET /api/v2/hrd/employees.
     */
    public function getAllEmployees(): JsonResponse
    {
        return apiResponse($this->employeeService->getAllEmployees());
    }

    /**
     * Get list of 3D modeller Employee
     */
    public function get3DModeller(string $projectUid, string $taskUid): JsonResponse
    {
        return apiResponse($this->employeeService->get3DModeller($projectUid, $taskUid));
    }

    public function generateRandomPassword(): JsonResponse
    {
        return apiResponse(generalResponse(
            message: 'Success',
            error: false,
            data: [
                'password' => generateRandomPassword(14),
            ]
        ));
    }

    /**
     * Get all available status from enums
     */
    public function getAllStatus(): JsonResponse
    {
        return apiResponse($this->employeeService->getAllStatus());
    }

    public function submitImport(Request $request)
    {
        return apiResponse($this->employeeService->submitImport($request->toArray()));
    }

    public function import(Request $request)
    {
        return apiResponse($this->employeeService->import($request->file('excel')));
        // return apiResponse($this->employeeService->import('static_file/employee.xlsx'));
    }

    public function getVJ(string $projectUid)
    {
        return apiResponse($this->employeeService->getVJ($projectUid));
    }

    public function downloadTemplate()
    {
        return $this->employeeService->downloadTemplate();
    }

    /**
     * Function to generate new Employee ID (For new user only)
     *
     * @return JsonResponse
     */
    public function generateEmployeeID()
    {
        return apiResponse($this->employeeService->generateEmployeeID());
    }

    /**
     * Validate employee ID
     */
    public function validateEmployeeID(Request $request): JsonResponse
    {
        return apiResponse($this->employeeService->validateEmployeeID($request->toArray()));
    }

    /**
     * Function to get all employees data
     *
     * @return JsonResponse
     */
    public function getAll()
    {
        return apiResponse($this->employeeService->getAll());
    }

    /**
     * Function to check email
     *
     * @return JsonResponse
     */
    public function checkEmail()
    {
        return apiResponse($this->employeeService->checkFieldsUnique('email', request('email')));
    }

    /**
     * Function to check id number
     *
     * @return JsonResponse
     */
    public function checkIdNumber()
    {
        return apiResponse($this->employeeService->checkFieldsUnique('id_number', request('id_number')));
    }

    /**
     * Get specific data by uid
     *
     * @return JsonResponse
     */
    public function show(string $uid)
    {
        return apiResponse($this->employeeService->show($uid));
    }

    /**
     * Function to assign employee to webapp user
     *
     * @return JsonResponse
     */
    public function addAsUser(AddAsUser $request)
    {
        return apiResponse($this->employeeService->addAsUser($request->validated()));
    }

    /**
     * Get project manaagers only
     *
     * @return JsonResponse
     */
    public function getProjectManagers()
    {
        return apiResponse($this->employeeService->getProjectManagers());
    }

    public function activateAccount(string $key)
    {
        return apiResponse($this->employeeService->activateAccount($key));
    }

    /**
     * Create new data
     *
     * @return void
     */
    public function store(Create $request)
    {
        $data = $request->validated();

        return apiResponse($this->employeeService->store($data));
    }

    /**
     * Update selected data
     *
     * @return JsonResponse
     */
    public function update(Update $request, string $uid)
    {
        $data = $request->validated();

        return apiResponse($this->employeeService->update($data, $uid));
    }

    /**
     * Update selected data
     *
     * @param  Update  $request
     * @return JsonResponse
     */
    public function updateBasicInfo(UpdateBasicInfo $request, string $uid)
    {
        return apiResponse($this->employeeService->updateBasicInfo($request->validated(), $uid));
    }

    /**
     * Update selected data
     *
     * @param  Update  $request
     * @return JsonResponse
     */
    public function updateIdentity(UpdateIdentity $request, string $uid)
    {
        return apiResponse($this->employeeService->updateIdentity($request->validated(), $uid));
    }

    /**
     * Delete specific data
     *
     * @return JsonResponse
     */
    public function delete($uid)
    {
        return apiResponse($this->employeeService->delete($uid));
    }

    /**
     * Delete multiple data
     *
     * @return JsonResponse
     */
    public function bulkDelete(Request $request)
    {
        return apiResponse($this->employeeService->bulkDelete(
            $request->uids
        ));
    }

    /**
     * Store employee family member
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function storeFamily(Family $request, string $employeeUid)
    {
        return apiResponse($this->employeeService->storeFamily($request->validated(), $employeeUid));
    }

    /**
     * Update employee family member
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function updateFamily(Family $request, string $familyUid)
    {
        return apiResponse($this->employeeService->updateFamily($request->validated(), $familyUid));
    }

    /**
     * Get family of each employee
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function initFamily(string $employeeUid)
    {
        return apiResponse($this->employeeService->initFamily($employeeUid));
    }

    /**
     * Export employees with some conditions
     *
     * @return JsonResponse
     */
    public function export(Request $request)
    {
        return apiResponse($this->employeeService->export($request->all()));
    }

    /**
     * Get family of each employee
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function deleteFamily(string $familyUid)
    {
        return apiResponse($this->employeeService->deleteFamily($familyUid));
    }

    /**
     * Get emergency contact of each employee
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function initEmergency(string $employeeUid)
    {
        return apiResponse($this->employeeService->initEmergency($employeeUid));
    }

    /**
     * Store employee family member
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function storeEmergency(EmergencyContact $request, string $employeeUid)
    {
        return apiResponse($this->employeeService->storeEmergency($request->validated(), $employeeUid));
    }

    /**
     * Update employee emergency contact
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function updateEmergency(EmergencyContact $request, string $familyUid)
    {
        return apiResponse($this->employeeService->updateEmergency($request->validated(), $familyUid));
    }

    /**
     * delete emergency contact
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function deleteEmergency(string $emergencyUid)
    {
        return apiResponse($this->employeeService->deleteEmergency($emergencyUid));
    }

    /**
     * update employment data
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function updateEmployment(UpdateEmployment $request, string $employeeUid)
    {
        return apiResponse($this->employeeService->updateEmployment($request->validated(), $employeeUid));
    }

    /**
     * Update employee data from the V2 form, optionally mirroring the change to Greatday.
     */
    public function updateEmployeeV2(UpdateEmployeeV2 $request, string $employeeUid): JsonResponse
    {
        return apiResponse($this->employeeService->updateEmployeeV2($request->validated(), $employeeUid));
    }

    /**
     * Complete the employee's ongoing tasks (shortcut taken before resigning them).
     */
    public function completeOngoingTasks(string $employeeUid): JsonResponse
    {
        return apiResponse($this->employeeService->completeOngoingTasksBeforeResign($employeeUid));
    }

    public function getEmployeeActiveTask(string $employeeUid): JsonResponse
    {
        return apiResponse($this->employeeService->getEmployeeActiveTask($employeeUid));
    }

    /**
     * Mark selected employee as resign employee
     */
    public function resign(ResignData $request, string $employeeUid): JsonResponse
    {
        return apiResponse($this->employeeService->resign($request, $employeeUid));
    }

    /**
     * Cancel resign of selected employee
     */
    public function cancelResign(string $employeeUid): JsonResponse
    {
        return apiResponse($this->employeeService->cancelResign($employeeUid));
    }

    /**
     * Get employment chart options for frontend
     */
    public function getEmploymentChart(): JsonResponse
    {
        $employees = $this->repo->list(
            select: 'id,name,nickname,status,join_date',
            where: 'deleted_at IS NULL'
        );

        return apiResponse($this->employeeService->getEmploymentChart($employees));
    }

    /**
     * Get all element for dashboard chart
     */
    public function getDashboardElement(): JsonResponse
    {
        // $map = config('cache-dependencies');

        // $class = get_class(new Employee());
        // if (isset($map[$class])) {
        //     foreach ($map[$class] as $cacheKey) {
        //         Cache::forget($cacheKey);
        //     }
        // }

        $employees = Cache::get(CacheKey::HrDashboardEmoloyeeList->value);
        if (! $employees) {
            $employees = Cache::rememberForever(CacheKey::HrDashboardEmoloyeeList->value, function () {
                return $this->repo->list(
                    select: 'id,name,nickname,status,join_date,gender,job_level_id,date_of_birth',
                    where: 'deleted_at IS NULL AND status NOT IN (' . Status::Deleted->value . ',' . Status::Inactive->value . ') AND end_date IS NULL'
                );
            });
        }

        return apiResponse(
            generalResponse(
                message: 'Success',
                data: [
                    'employmentStatus' => $this->employeeService->getEmploymentChart($employees)['data'],
                    'lengthOfService' => $this->employeeService->getLengthOfServiceChart(employees: $employees)['data'],
                    'activeStaff' => $this->employeeService->getActiveStaffChart()['data'],
                    'genderDiversity' => $this->employeeService->getGenderDiversityChart(employees: $employees)['data'],
                    'jobLevel' => $this->employeeService->getJobLevelChart(employees: $employees)['data'],
                    'ageAverage' => $this->employeeService->getAgeAverageChart(employees: $employees)['data'],
                ]
            )
        );
    }

    public function getTheHighestEventNumberInPic(): JsonResponse
    {
        return apiResponse($this->employeeService->getTheHighestEventNumberInPic());
    }

    public function getGreatdayTimezones(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayTimezones());
    }

    public function getGreatdayResignType(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayResignType());
    }

    public function getOutOfSyncEmployees(): JsonResponse
    {
        return apiResponse($this->employeeService->getOutOfSyncEmployees());
    }

    public function listOutOfSyncEmployees(): JsonResponse
    {
        return apiResponse($this->employeeService->listOutOfSyncEmployees());
    }

    public function syncEmployeesFromGreatday(BulkSyncEmployeeData $data): JsonResponse
    {
        return apiResponse($this->employeeService->syncEmployeesFromGreatday($data));
    }

    public function previewEmployeeChanges(): JsonResponse
    {
        return apiResponse($this->employeeService->previewEmployeeChanges());
    }

    public function applyEmployeeChanges(EmployeeChangeSyncData $data): JsonResponse
    {
        return apiResponse($this->employeeService->applyEmployeeChanges($data));
    }

    public function checkEmployeeGreatdayLink(string $employeeUid): JsonResponse
    {
        return apiResponse($this->employeeService->checkEmployeeGreatdayLink($employeeUid));
    }

    public function linkEmployeeToGreatday(LinkEmployeeData $data, string $employeeUid): JsonResponse
    {
        return apiResponse($this->employeeService->linkEmployeeToGreatday($employeeUid, $data));
    }

    public function getGreatdayResignReason(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayResignReason());
    }

    public function getGreatdayCostCenter(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayCostCenter());
    }

    public function getGreatdayReligion(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayReligion());
    }

    public function getGreatdayJobGrade(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayJobGrade());
    }

    public function getGreatdayEmploymentStatus(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayEmploymentStatus());
    }

    public function getGreatdayWorkLocation(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayWorkLocation());
    }

    public function getGreatdayShiftPattern(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayShiftPattern());
    }

    public function getGreatdayJobStatus(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayJobStatus());
    }

    public function getGreatdayNationality(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayNationality());
    }

    public function getGreatdayCompanies(): JsonResponse
    {
        return apiResponse($this->employeeService->getGreatdayCompanies());
    }

    public function listTimezones(): JsonResponse
    {
        return apiResponse($this->employeeService->listTimezones());
    }

    public function listResignTypes(): JsonResponse
    {
        return apiResponse($this->employeeService->listResignTypes());
    }

    public function listResignReasons(): JsonResponse
    {
        return apiResponse($this->employeeService->listResignReasons());
    }

    public function listCostCenter(): JsonResponse
    {
        return apiResponse($this->employeeService->listCostCenter());
    }

    public function listReligions(): JsonResponse
    {
        return apiResponse($this->employeeService->listReligions());
    }

    public function listJobGrades(): JsonResponse
    {
        return apiResponse($this->employeeService->listJobGrades());
    }

    public function listEmploymentStatuses(): JsonResponse
    {
        return apiResponse($this->employeeService->listEmploymentStatuses());
    }

    public function listWorkLocations(): JsonResponse
    {
        return apiResponse($this->employeeService->listWorkLocations());
    }

    public function listShiftPatterns(): JsonResponse
    {
        return apiResponse($this->employeeService->listShiftPatterns());
    }

    /**
     * List job statuses from Greatday
     */
    public function listJobStatuses(): JsonResponse
    {
        return apiResponse($this->employeeService->listJobStatuses());
    }

    /**
     * List nationalities from Greatday
     */
    public function listNationalities(): JsonResponse
    {
        return apiResponse($this->employeeService->listNationalities());
    }

    /**
     * List companies from Greatday
     */
    public function listCompanies(): JsonResponse
    {
        return apiResponse($this->employeeService->listCompanies());
    }

    /**
     * Resend verification email to employee's email
     */
    public function resendVerificationEmail(ResendVerification $request, string $employeeId): JsonResponse
    {
        return apiResponse($this->employeeService->resendVerification(payload: $request->validated(), employeeId: $employeeId));
    }

    public function testingData()
    {
        $service = new WhatsappService;

        return $service->sendWhatsappMessage([
            'to' => '120363427017574669',
            'message' => 'Halo team, ada task baru *<TaskName>* yang sudah bisa di ambil (board compositing) di event - Josssss',
            'isGroup' => true,
            'mentions' => [],
            'actionType' => 'assign-new-task',
        ]);
    }

    public function totalActiveEmployee(): JsonResponse
    {
        return apiResponse($this->employeeService->totalActiveEmployee());
    }

    public function getTransferHistory(string $employeeUid): JsonResponse
    {
        return apiResponse($this->employeeService->getTransferHistory($employeeUid));
    }
}
