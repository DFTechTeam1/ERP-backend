<?php

namespace Modules\Production\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Finance\Http\Requests\Refund\CreateRefund;
use Modules\Finance\Http\Requests\Refund\CreateTransaction;
use Modules\Production\Http\Requests\CalculateProratePoint;
use Modules\Production\Http\Requests\Deals\CancelProjectDeal;
use Modules\Production\Http\Requests\Deals\MoreQuotation;
use Modules\Production\Http\Requests\Deals\NewQuotation;
use Modules\Production\Http\Requests\Deals\Store;
use Modules\Production\Http\Requests\Deals\Update;
use Modules\Production\Http\Requests\Incharge\AssignEntertainmentRequest;
use Modules\Production\Http\Requests\Incharge\AssignMarcommRequest;
use Modules\Production\Http\Requests\Incharge\AssignMarcommWidget;
use Modules\Production\Http\Requests\Project\AssignPic;
use Modules\Production\Http\Requests\Project\AssignVj;
use Modules\Production\Http\Requests\Project\BasicUpdate;
use Modules\Production\Http\Requests\Project\BulkAssignSong;
use Modules\Production\Http\Requests\Project\CancelProject;
use Modules\Production\Http\Requests\Project\ChangeAfpatStatus;
use Modules\Production\Http\Requests\Project\ChangeStatus;
use Modules\Production\Http\Requests\Project\ChangeTaskBoard;
use Modules\Production\Http\Requests\Project\CompleteProject;
use Modules\Production\Http\Requests\Project\Create;
use Modules\Production\Http\Requests\Project\CreateDescription;
use Modules\Production\Http\Requests\Project\CreatePoolTask;
use Modules\Production\Http\Requests\Project\CreateTask;
use Modules\Production\Http\Requests\Project\Deals\Customer\StoreCustomer;
use Modules\Production\Http\Requests\Project\DistributeModelerTask;
use Modules\Production\Http\Requests\Project\DistributeSong;
use Modules\Production\Http\Requests\Project\HoldTask;
use Modules\Production\Http\Requests\Project\LoanTeamMember;
use Modules\Production\Http\Requests\Project\ManualChangeTaskBoard;
use Modules\Production\Http\Requests\Project\MoreDetailUpdate;
use Modules\Production\Http\Requests\Project\RejectEditSong;
use Modules\Production\Http\Requests\Project\RequestEntertainment;
use Modules\Production\Http\Requests\Project\RequestEquipment;
use Modules\Production\Http\Requests\Project\RequestSong;
use Modules\Production\Http\Requests\Project\ReturnEquipment;
use Modules\Production\Http\Requests\Project\ReviseTask;
use Modules\Production\Http\Requests\Project\SetLeadPic;
use Modules\Production\Http\Requests\Project\SongReportAsDone;
use Modules\Production\Http\Requests\Project\SongRevise;
use Modules\Production\Http\Requests\Project\StoreReferences;
use Modules\Production\Http\Requests\Project\SubtitutePic;
use Modules\Production\Http\Requests\Project\SubtituteWorkerSong;
use Modules\Production\Http\Requests\Project\TaskAttachment;
use Modules\Production\Http\Requests\Project\UpdateDeadline;
use Modules\Production\Http\Requests\Project\UpdateEquipment;
use Modules\Production\Http\Requests\Project\UpdateSong;
use Modules\Production\Http\Requests\Project\UploadProofOfWork;
use Modules\Production\Http\Requests\Project\UploadShowreels;
use Modules\Production\Services\CustomerService;
use Modules\Production\Services\InchargeService;
use Modules\Production\Services\ProjectDealService;
use Modules\Production\Services\ProjectService;
use Modules\Production\Services\TestingService;
use STS\ZipStream\Facades\Zip;

class ProjectController extends Controller
{
    private $service;

    private $testingService;

    private $customerService;

    private $projectDealService;

    public function __construct(
        ProjectService $projectService,
        TestingService $testingService,
        CustomerService $customerService,
        ProjectDealService $projectDealService,
        private readonly InchargeService $inchargeService
    ) {
        $this->service = $projectService;

        $this->testingService = $testingService;

        $this->customerService = $customerService;

        $this->projectDealService = $projectDealService;
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return apiResponse($this->testingService->list(
            'id,uid,name,project_date,venue,event_type,collaboration,note,marketing_id,status,classification,led_area,led_detail,project_class_id,project_deal_id',
            ' 1 = 1',
            [
                'marketing:id,name,employee_id',
                'personInCharges:id,pic_id,project_id',
                'personInCharges.employee:id,name,employee_id',
                'marketings.marketing:id,name,employee_id',
                'projectClass:id,name,color',
                'vjs.employee:id,nickname',
                'projectDeal:id',
                'projectDeal.projectLead:id,project_deal_id'
            ]
        ));
    }

    /**
     * Get all project based on user role
     *
     * @return JsonResponse
     */
    public function getAllProjects()
    {
        return apiResponse($this->service->getAllProjects());
    }

    /**
     * Get Event Types
     *
     * @return JsonResponse
     */
    public function getEventTypes()
    {
        return apiResponse($this->service->getEventTypes());
    }

    /**
     * Get available project status
     *
     * @return JsonResponse
     */
    public function getProjectStatus()
    {
        return apiResponse($this->service->getProjectStatus());
    }

    /**
     * Get Classification List
     *
     * @return JsonResponse
     */
    public function getClassList()
    {
        return apiResponse($this->service->getClassList());
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Create $request)
    {
        return apiResponse($this->service->store($request->validated()));
    }

    /**
     * Check all project tasks before user complete the project
     */
    public function precheck(string $projectUid): JsonResponse
    {
        return apiResponse($this->service->precheck(projectUid: $projectUid));
    }

    /**
     * Show the specified resource.
     */
    public function show($id)
    {
        return apiResponse($this->service->show($id));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        //

        return response()->json([]);
    }

    /**
     * Update basic project information
     *
     * @param  string  $uid
     * @return JsonResponse
     */
    public function updateBasic(BasicUpdate $request, string $projectId)
    {
        return apiResponse($this->service->updateBasic($request->validated(), $projectId));
    }

    /**
     * Update more detail
     *
     * @return JsonResponse
     */
    public function updateMoreDetail(MoreDetailUpdate $request, string $uid)
    {
        return apiResponse($this->service->updateMoreDetail($request->validated(), $uid));
    }

    /**
     * Store project references
     *
     * @return JsonResponse
     */
    public function storeReferences(StoreReferences $request, string $id)
    {
        return apiResponse($this->service->storeReferences($request->validated(), $id));
    }

    /**
     * Create new task on selected board
     *
     * @param  int  $boardId
     * @return JsonResponse
     */
    public function storeTask(CreateTask $request, $boardId)
    {
        return apiResponse($this->service->storeTask($request->validated(), (int) $boardId));
    }

    /**
     * Create a new pool task on the selected board.
     */
    public function storePoolTask(CreatePoolTask $request, int $boardId): JsonResponse
    {
        return apiResponse($this->service->storePoolTask($request->validated(), $boardId));
    }

    /**
     * Employee picks a pool task, becoming the PIC and starting work immediately.
     */
    public function pickPoolTask(string $projectUid, string $taskUid): JsonResponse
    {
        return apiResponse($this->service->pickPoolTask($projectUid, $taskUid));
    }

    /**
     * Distribute task to modeler teams
     */
    public function distributeModellerTask(DistributeModelerTask $request, string $projectUid, string $taskUid): JsonResponse
    {
        return apiResponse($this->service->distributeModellerTask($request->validated(), $projectUid, $taskUid));
    }

    /**
     * Delete selected task
     *
     * @return JsonResponse
     */
    public function deleteTask(string $taskUid)
    {
        return apiResponse($this->service->deleteTask($taskUid));
    }

    /**
     * Get all task types
     *
     * @return JsonResponse
     */
    public function getTaskTypes()
    {
        return apiResponse($this->service->getTaskTypes());
    }

    /**
     * Add task description
     *
     * @param  string  $taskId
     * @return JsonResponse
     */
    public function storeDescription(CreateDescription $request, $taskId)
    {
        return apiResponse($this->service->storeDescription($request->validated(), (string) $taskId));
    }

    /**
     * Get teams of selected project
     *
     * @param  string  $projectId
     * @return JsonResponse
     */
    public function getProjectMembers($projectId, string $taskId)
    {
        return apiResponse($this->service->getProjectMembers((int) $projectId, $taskId));
    }

    /**
     * Assign members / employees to selected task
     *
     * @param  string  $taskId
     * @return JsonResponse
     */
    public function assignMemberToTask(Request $request, $taskId)
    {
        return apiResponse(
            $this->service->assignMemberToTask($request->all(), (string) $taskId)
        );
    }

    /**
     * Delete selected image reference
     *
     * @return JsonResponse
     */
    public function deleteReference(Request $request, string $id)
    {
        return apiResponse($this->service->deleteReference($request->image_ids, $id));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        //

        return response()->json([]);
    }

    /**
     * Delete multiple data
     *
     * @return JsonResponse
     */
    public function bulkDelete(Request $request)
    {
        return apiResponse($this->service->bulkDelete(
            collect($request->ids)->map(function ($item) {
                return $item['uid'];
            })->toArray()
        ));
    }

    /**
     * Delete multiple data
     *
     * @return JsonResponse
     */
    public function removeAllVJ(string $projectUid)
    {
        return apiResponse($this->service->removeAllVJ($projectUid));
    }

    /**
     * Store new request equipment
     *
     * @return JsonResponse
     */
    public function requestEquipment(RequestEquipment $request, string $projectId)
    {
        return apiResponse($this->service->requestEquipment($request->validated(), $projectId));
    }

    /**
     * List of project equipments
     *
     * @return JsonResponse
     */
    public function listEquipment(string $projectId)
    {
        return apiResponse($this->service->listEquipment($projectId));
    }

    /**
     * Update selected equipment
     *
     * @return JsonResponse
     */
    public function updateEquipment(UpdateEquipment $request, string $projectId)
    {
        return apiResponse($this->service->updateEquipment($request->validated(), $projectId));
    }

    /**
     * Cancel request equipment
     *
     * @return JsonResponse
     */
    public function cancelRequestEquipment(Request $request, string $projectId)
    {
        return apiResponse($this->service->cancelRequestEquipment($request->toArray(), $projectId));
    }

    /**
     * Add project deadline
     *
     * @return JsonResponse
     */
    public function updateDeadline(UpdateDeadline $request, string $projectUid, string $taskUid)
    {
        return apiResponse($this->service->updateDeadline($request->validated(), $projectUid, $taskUid));
    }

    public function uploadTaskAttachment(TaskAttachment $request, string $projectId, string $taskId)
    {
        return apiResponse($this->service->uploadTaskAttachment($request->validated(), $taskId, $projectId));
    }

    public function searchTask(Request $request, string $projectUid, string $taskUid)
    {
        return apiResponse($this->service->searchTask($projectUid, $taskUid, $request->search ?? ''));
    }

    public function getRelatedTask(string $projectUid, string $taskUid)
    {
        return apiResponse($this->service->getRelatedTask($projectUid, $taskUid));
    }

    public function downloadAttachment(string $taskId, int $attachmentId)
    {
        return $this->service->downloadAttachment($taskId, $attachmentId);
    }

    public function deleteAttachment(string $projectUid, string $taskUid, int $attachmentId)
    {
        return apiResponse($this->service->deleteAttachment($projectUid, $taskUid, $attachmentId));
    }

    /**
     * Change board of task (When user move a task)
     *
     * @return JsonResponse
     */
    public function changeTaskBoard(ChangeTaskBoard $request, string $projectId)
    {
        return apiResponse($this->service->changeTaskBoard($request->validated(), $projectId));
    }

    /**
     * Change board of task (When user move a task)
     *
     * @return JsonResponse
     */
    public function manualMoveBoard(ChangeTaskBoard $request, string $projectId)
    {
        return apiResponse($this->service->manualMoveBoard($request->validated(), $projectId));
    }

    /**
     * * Change board of task (When user move a task)
     */
    public function manualChangeTaskBoard(ManualChangeTaskBoard $request, string $projectId)
    {
        return apiResponse($this->service->manualChangeTaskBoard($request->validated(), $projectId));
    }

    public function proofOfWork(UploadProofOfWork $request, string $projectId, string $taskId)
    {
        return apiResponse($this->service->proofOfWork($request->validated(), $projectId, $taskId));
    }

    public function updateTaskName(Request $request, string $projectUid, string $taskId)
    {
        return apiResponse($this->service->updateTaskName($request->all(), $projectUid, $taskId));
    }

    public function moveToBoards(string $projectId, int $boardId)
    {
        return apiResponse($this->service->getMoveToBoards($boardId, $projectId));
    }

    public function autocompleteVenue()
    {
        return apiResponse($this->service->autocompleteVenue());
    }

    public function getAllTasks()
    {
        return apiResponse($this->service->getAllTasks());
    }

    public function detailTask(string $taskUid)
    {
        return apiResponse($this->service->detailTask($taskUid));
    }

    /**
     * Function to get marketing list
     * This is used in project form
     * Result should have marketing position + directors
     *
     * @return JsonResponse
     */
    public function getMarketingListForProject()
    {
        return apiResponse($this->service->getMarketingListForProject());
    }

    public function approveTask(string $projectUid, string $taskUid)
    {
        return apiResponse($this->service->approveTask($projectUid, $taskUid));
    }

    public function markAsCompleted(string $projectUid, string $taskUid)
    {
        return apiResponse($this->service->markAsCompleted($projectUid, $taskUid));
    }

    /**
     * Revise task
     *
     * $request data will be:
     * 1. string reason -> required
     * 2. blob file -> nullable
     *
     * @return JsonResponse
     */
    public function reviseTask(ReviseTask $request, string $projectUid, string $taskUid)
    {
        return apiResponse($this->service->reviseTask($request->validated(), $projectUid, $taskUid));
    }

    public function holdTask(string $projectUid, string $taskUid, HoldTask $request)
    {
        return apiResponse($this->service->holdTask($projectUid, $taskUid, $request->validated()));
    }

    public function startTask(string $projectUid, string $taskUid)
    {
        return apiResponse($this->service->startTask($projectUid, $taskUid));
    }

    public function getProjectCalendars()
    {
        return apiResponse($this->service->getProjectCalendars());
    }

    public function getProjectBoards(string $projectId)
    {
        return apiResponse($this->service->getProjectBoards($projectId));
    }

    public function getProjectTeams(string $projectUid)
    {
        return apiResponse($this->service->getProjectTeamsForTask($projectUid));
    }

    public function getProjectStatusses(string $projectUid)
    {
        return apiResponse($this->service->getProjectStatusses($projectUid));
    }

    public function getTaskStatus()
    {
        return apiResponse($this->service->getTaskStatus());
    }

    /**
     * Function to change status of selected project
     *
     * @return JsonResponse
     */
    public function changeStatus(ChangeStatus $request, string $projectUid)
    {
        return apiResponse($this->service->changeStatus($request->toArray(), $projectUid));
    }

    /**
     * Get PIC for request team member component
     *
     * @return JsonResponse
     */
    public function getTargetPicsAndTaskList(string $projectUid)
    {
        return apiResponse($this->service->getTargetPicsAndTaskList($projectUid));
    }

    /**
     * Function to get pic teams for request team member
     *
     * @return JsonResponse
     */
    public function getPicTeams(string $projectUid, string $picUid)
    {
        return apiResponse($this->service->getPicTeams($projectUid, $picUid));
    }

    public function loadTeamMember(LoanTeamMember $request, string $projectUid)
    {
        return apiResponse($this->service->loanTeamMember($request->validated(), $projectUid));
    }

    public function uploadShowreels(UploadShowreels $request, string $projectUid)
    {
        return apiResponse($this->service->uploadShowreels($request->validated(), $projectUid));
    }

    public function completeProject(CompleteProject $request, string $projectUid)
    {
        return apiResponse($this->service->completeProject($request->validated(), $projectUid));
    }

    public function getTaskTeamForReview(string $projectUid)
    {
        return apiResponse($this->service->getTaskTeamForReview($projectUid));
    }

    public function assignVJ(AssignVj $request, string $projectUid)
    {
        return apiResponse($this->service->assignVJ($request->validated(), $projectUid));
    }

    /**
     * Function to get all item for final check
     *
     * @return JsonResponse
     */
    public function prepareFinalCheck(string $projectUid)
    {
        return apiResponse($this->service->prepareFinalCheck($projectUid));
    }

    public function readyToGo(string $projectUid)
    {
        return apiResponse($this->service->readyToGo($projectUid));
    }

    public function returnEquipment(ReturnEquipment $request, string $projectUid)
    {
        return apiResponse($this->service->returnEquipment($projectUid, $request->validated()));
    }

    public function downloadReferences(string $projectUid)
    {
        $references = $this->service->downloadReferences($projectUid);
        $name = str_replace(' ', '', $references['project']->name);
        $name .= '_references.zip';

        return Zip::create("{$name}", $references['files']);
    }

    public function getAllSchedulerProjects(string $projectUid)
    {
        return apiResponse($this->service->getAllSchedulerProjects($projectUid));
    }

    public function getPicScheduler(string $projectUid)
    {
        return apiResponse($this->service->getPicScheduler($projectUid));
    }

    public function assignPic(AssignPic $request, string $projectUid)
    {
        return $this->service->assignPic($projectUid, $request->validated());
    }

    public function setLeadPic(SetLeadPic $request, string $projectUid)
    {
        return apiResponse($this->service->setLeadPic($projectUid, $request->validated()));
    }

    public function subtitutePic(SubtitutePic $request, string $projectUid)
    {
        return apiResponse($this->service->subtitutePic($projectUid, $request->validated()));
    }

    public function getPicForSubtitute(string $projectUid)
    {
        return apiResponse($this->service->getPicForSubtitute($projectUid));
    }

    public function downloadProofOfWork(string $projectUid, int $proofOfWorkId)
    {
        $references = $this->service->downloadProofOfWork($projectUid, $proofOfWorkId);
        $name = str_replace(' ', '', $references['task']->name);
        $name .= '_proof_of_work.zip';

        return Zip::create("{$name}", $references['files']);
    }

    public function downloadReviseMedia(string $projectUid, int $reviseId)
    {
        $references = $this->service->downloadReviseMedia($projectUid, $reviseId);
        $name = str_replace(' ', '', $references['task']->name);
        $name .= '_revise.zip';

        return Zip::create("{$name}", $references['files']);
    }

    /**
     * Get all projects for file manager
     */
    public function getProjectsFolder()
    {
        return apiResponse($this->service->getProjectsFolder());
    }

    public function getProjectYears()
    {
        return apiResponse($this->service->getprojectyears());
    }

    public function getProjectFolderDetail()
    {
        return apiResponse($this->service->getProjectFolderDetail());
    }

    public function cancelProject(CancelProject $request, string $projectUid)
    {
        return apiResponse($this->service->cancelProject($request->validated(), $projectUid));
    }

    public function initEntertainmentTeam()
    {
        return apiResponse($this->service->initEntertainmentTeam());
    }

    public function requestEntertainment(RequestEntertainment $request, string $projectUid)
    {
        return apiResponse($this->service->requestEntertainment($request->validated(), $projectUid));
    }

    public function getEmployeeTaskList(string $projectUid, int $employeeId)
    {
        return apiResponse($this->service->getEmployeeTaskList($projectUid, $employeeId));
    }

    /**
     * Store song for selected project
     */
    public function storeSongs(RequestSong $request, string $projectUid): JsonResponse
    {
        return apiResponse($this->service->storeSongs($request->validated(), $projectUid));
    }

    /**
     * Change worker song
     */
    public function subtituteSongPic(SubtituteWorkerSong $request, string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->subtituteSongPic($request->validated(), $projectUid, $songUid));
    }

    /**
     * Start work on selected song task
     *
     * @return JsonResponse
     */
    public function startWorkOnSong(string $projectUid, string $songUid)
    {
        return apiResponse($this->service->startWorkOnSong($projectUid, $songUid));
    }

    /**
     * Function to bulk assign
     */
    public function bulkAssignWorkerForSong(BulkAssignSong $request, string $projectUid): JsonResponse
    {
        return apiResponse($this->service->bulkAssignWorkerForSong($request->validated(), $projectUid));
    }

    /**
     * Function to get detail of song
     */
    public function detailSong(string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->detailSong($projectUid, $songUid));
    }

    /**
     * Function to update song
     */
    public function updateSong(UpdateSong $request, string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->updateSong($request->validated(), $projectUid, $songUid));
    }

    /**
     * Store the result of work
     */
    public function songReportAsDone(SongReportAsDone $request, string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->songReportAsDone($request->validated(), $projectUid, $songUid));
    }

    /**
     *  Here we'll remove pic from selected song
     * Step to produce:
     * 1. Delete pic from entertainment_task_song table
     */
    public function removePicSong(string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->removePicSong($projectUid, $songUid));
    }

    /**
     * Approve JB by root, PM or director
     */
    public function songApproveWork(string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->songApproveWork($projectUid, $songUid));
    }

    /**
     * Request changes is being approved
     */
    public function confirmEditSong(string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->confirmEditSong($projectUid, $songUid));
    }

    /**
     * Delete song
     */
    public function confirmDeleteSong(string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->confirmDeleteSong($projectUid, $songUid));
    }

    /**
     * Function to delete single song
     */
    public function deleteSong(string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->deleteSong($projectUid, $songUid));
    }

    /**
     * Function get get all entertainment list with the workload
     */
    public function entertainmentListMember(string $projectUid): JsonResponse
    {
        return apiResponse($this->service->entertainmentListMember($projectUid));
    }

    /**
     * Get entertainment wokrload detail
     */
    public function entertainmentMemberWorkload(string $projectUid): JsonResponse
    {
        return apiResponse($this->service->entertainmentMemberWorkload($projectUid));
    }

    /**
     * Distribute song to selected player
     * One song one player
     */
    public function distributeSong(DistributeSong $request, string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->distributeSong(
            payload: $request->validated(),
            projectUid: $projectUid,
            songUid: $songUid
        ));
    }

    /**
     * Function to reject request edit song
     * Can be done by PM entertainment
     */
    public function rejectEditSong(RejectEditSong $request, string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->rejectEditSong($request->validated(), $projectUid, $songUid));
    }

    /**
     * Revise JB
     */
    public function songRevise(SongRevise $request, string $projectUid, string $songUid): JsonResponse
    {
        return apiResponse($this->service->songRevise($request->validated(), $projectUid, $songUid));
    }

    /**
     * Complete all unfinished task
     */
    public function completeUnfinishedTask(string $projectUid): JsonResponse
    {
        return apiResponse($this->service->completeUnfinishedTask($projectUid));
    }

    public function filterTasks(Request $request, string $projectUid)
    {
        return apiResponse($this->service->filterTasks($request->all(), $projectUid));
    }

    public function getEntertainmentSongWorkload() {}

    /**
     * Store new customer
     *
     * @param  StoreCustomer  $request  This will have structure:
     *                                  - string $name           Required
     *                                  - string $phone          Required
     *                                  - ?string $email         Nullable
     */
    public function storeCustomer(StoreCustomer $request): JsonResponse
    {
        return apiResponse($this->customerService->store($request->validated()));
    }

    /**
     * Get all customer list
     */
    public function getCustomer(): JsonResponse
    {
        return apiResponse($this->customerService->getAll());
    }

    /**
     * Function to check the project is categorized as high_season or not
     */
    public function checkHighSeason(Request $request): JsonResponse
    {
        return apiResponse($this->service->checkHighSeason($request->all()));
    }

    /**
     * Get Calculation formula
     */
    public function getCalculationFormula(): JsonResponse
    {
        return apiResponse($this->service->getCalculationFormula());
    }

    /**
     * Generate the available quotation number for the upcoming project deals
     */
    public function getQuotationNumber(): JsonResponse
    {
        return apiResponse($this->service->getQuotationNumber());
    }

    /**
     * Create and create quotation for project deal
     *
     *
     * @return JsonResponse
     */
    public function storeProjectDeals(Store $request)
    {
        $data = $request->validated();
        $data['quotation']['quotation_id'] = str_replace('#', '', $data['quotation']['quotation_id']);

        return apiResponse($this->service->storeProjectDeals($data));
    }

    /**
     * Create and create quotation for project deal
     *
     *
     * @return JsonResponse
     */
    public function updateProjectDeal(Store $request, string $projectDealUid)
    {
        $data = $request->validated();
        $data['quotation']['quotation_id'] = str_replace('#', '', $data['quotation']['quotation_id']);

        return apiResponse($this->service->updateProjectDeals($data, $projectDealUid));
    }

    /**
     * Return list of project deals
     */
    public function listProjectDeals(): JsonResponse
    {
        return apiResponse($this->projectDealService->list(
            select: 'id,project_date,name,venue,city_id,collaboration,status,is_fully_paid,customer_id',
            relation: [
                'marketings',
                'marketings.employee:id,nickname',
                'refund:id,project_deal_id',
                'city:id,name',
                'customer:id,name',
                'transactions:id,project_deal_id,payment_amount,created_at',
                'refund:id,project_deal_id',
                'latestQuotation',
                'finalQuotation',
                'firstTransaction',
                'unpaidInvoices:id,number,parent_number,project_deal_id,amount,uid',
                'activeProjectDealChange:id,project_deal_id',
                'activeProjectDealPriceChange:id,project_deal_id,new_price',
                'lastInteractiveRequest',
                'project:id,project_deal_id,status',
                'project.interactiveProject:id,parent_project',
                'projectLead:id,project_deal_id',
            ]
        ));
    }

    public function createNewQuotation(NewQuotation $request, string $projectDealId) {}

    /**
     * Publish project deal
     */
    public function publishProjectDeal(string $projectDealId, string $type): JsonResponse
    {
        return apiResponse($this->projectDealService->publishProjectDeal($projectDealId, $type));
    }

    /**
     * Get detail of project deals
     * Get all transactions and quotations
     */
    public function detailProjectDeal(string $projectDealUid): JsonResponse
    {
        return apiResponse($this->projectDealService->detailProjectDeal(projectDealUid: $projectDealUid));
    }

    public function getProjectDealLogs(string $projectDealUid): JsonResponse
    {
        return apiResponse($this->projectDealService->getProjectDealLogs($projectDealUid));
    }

    /**
     * Delete current project deal
     *
     * @return JsonReponse
     */
    public function deleteProjectDeal(string $projectDealUid): JsonResponse
    {
        return apiResponse($this->projectDealService->delete(id: $projectDealUid));
    }

    /**
     * Adding more quotation in the selected project deal
     *
     * @param  array  $payload
     */
    public function addMoreQuotation(MoreQuotation $request, string $projectDealUid): JsonResponse
    {
        return apiResponse($this->projectDealService->addMoreQuotation($request->validated(), $projectDealUid));
    }

    public function initProjectCount(): JsonResponse
    {
        return apiResponse($this->service->initProjectCount());
    }

    /**
     * Get report summary
     */
    public function getReportSummary(): JsonResponse
    {
        return apiResponse($this->projectDealService->getProjectDealSummary());
    }

    public function cancelProjectDeal(CancelProjectDeal $request, string $projectDealUid): JsonResponse
    {
        return apiResponse($this->projectDealService->cancelProjectDeal(payload: $request->validated(), projectDealUid: $projectDealUid));
    }

    public function getQuotationDownloadLink(string $projectDealUid): JsonResponse
    {
        return apiResponse($this->projectDealService->getQuotationDownloadLink(projectDealUid: $projectDealUid));
    }

    public function updateFinalDeal(Update $request, string $projectDealUid): JsonResponse
    {
        return apiResponse($this->projectDealService->updateFinalDeal(payload: $request->validated(), projectDealUid: $projectDealUid));
    }

    /**
     * This request can be from email action or web directly
     *
     * if request came from email, you will get 'aid' value from query parameter
     */
    public function approveChangesProjectDeal(string $projectDetailChangesUid)
    {
        $payload = [];
        if (request('aid')) {
            $payload['approval_id'] = request('aid');
        }

        $response = $this->projectDealService->approveChangesProjectDeal(projectDetailChangesUid: $projectDetailChangesUid, payload: $payload);

        if (! $response['error'] && request('aid')) {
            return redirect(route('invoices.approved') . '?type=deal');
        }

        return apiResponse($response);
    }

    /**
     * This request can be from email action or web directly
     *
     * if request came from email, you will get 'aid' value from query parameter
     */
    public function rejectChangesProjectDeal(string $projectDetailChangesUid)
    {
        $payload = [];
        if (request('aid')) {
            $payload['approval_id'] = request('aid');
        }

        $response = $this->projectDealService->rejectChangesProjectDeal(projectDetailChangesUid: $projectDetailChangesUid, payload: $payload);

        if (! $response['error'] && request('aid')) {
            return redirect(route('invoices.rejected') . '?type=deal');
        }

        return apiResponse($response);
    }

    /**
     * Get request changes list
     */
    public function requestChangesList(): JsonResponse
    {
        return apiResponse($this->projectDealService->requestChangesList());
    }

    /**
     * Get list of interactive requests
     */
    public function listInteractiveRequests(): JsonResponse
    {
        return apiResponse($this->projectDealService->listInteractiveRequests());
    }

    /**
     * Get project deal selection list
     */
    public function requestProjectDealSelectionList(): JsonResponse
    {
        return apiResponse($this->projectDealService->requestProjectDealSelectionList());
    }

    /**
     * Store refund for selected project deal
     */
    public function storeRefund(CreateRefund $request, string $projectDealUid): JsonResponse
    {
        return apiResponse($this->projectDealService->storeRefund($request->validated(), $projectDealUid));
    }

    /**
     * List of refunds
     */
    public function listRefunds(): JsonResponse
    {
        return apiResponse($this->projectDealService->listRefunds());
    }

    /**
     * Detail of refund
     */
    public function detailRefund(string $refundUid): JsonResponse
    {
        return apiResponse($this->projectDealService->detailRefund(refundUid: $refundUid));
    }

    /**
     * Make refund payment
     */
    public function makeRefundPayment(CreateTransaction $request, string $refundUid): JsonResponse
    {
        return apiResponse($this->projectDealService->makeRefundPayment($request->validated(), $refundUid));
    }

    /**
     * Delete refund
     */
    public function deleteRefund(string $refundUid): JsonResponse
    {
        return apiResponse($this->projectDealService->deleteRefund(refundUid: $refundUid));
    }

    public function calculateProratePoint(CalculateProratePoint $request, string $projectUid): JsonResponse
    {
        return apiResponse($this->service->calculateProratePoint($request->validated(), $projectUid));
    }

    /**
     * Update after party status
     */
    public function updateAfterPartyStatus(ChangeAfpatStatus $request, string $projectUid): JsonResponse
    {
        return apiResponse($this->inchargeService->updateAfterPartyStatus($request->validated(), $projectUid));
    }

    /**
     * Get incharge list
     */
    public function inchargeList(): JsonResponse
    {
        return apiResponse($this->inchargeService->list());
    }

    /**
     * Assign on duty entertainment
     */
    public function assignOnDutyEntertainment(AssignEntertainmentRequest $request, string $projectUid): JsonResponse
    {
        return apiResponse($this->inchargeService->assignOnDutyEntertainment($request->validated(), $projectUid));
    }

    /**
     * Assign on duty marcomm
     */
    public function assignOnDutyMarcomm(AssignMarcommRequest $request, string $projectUid): JsonResponse
    {
        return apiResponse($this->inchargeService->assignOnDutyMarcomm($request->validated(), $projectUid));
    }

    /**
     * Get marcomm assignment list
     */
    public function marcommAssignmentList(string $employeeUid, string $type): JsonResponse
    {
        return apiResponse($this->inchargeService->marcommAssignmentList($employeeUid));
    }

    /**
     * Assign on duty from widget
     */
    public function assignOnDutyFromWidget(AssignMarcommWidget $request, string $employeeUid, string $type): JsonResponse
    {
        return apiResponse($this->inchargeService->assignOnDutyFromWidget($request->validated(), $employeeUid, $type));
    }

    public function rejectDeleteSong(string $projectUid, string $songUid)
    {
        return apiResponse($this->service->rejectDeleteSong($projectUid, $songUid));
    }

    public function searchTaskByNameAndIdentifier(Request $request): JsonResponse
    {
        return apiResponse($this->service->searchTaskByNameAndIdentifier($request->search));
    }

    public function searchProjectsByNameAndIdentifier(Request $request): JsonResponse
    {
        return apiResponse($this->service->searchProjectsByNameAndIdentifier($request->search));
    }

    public function searchCustomer(Request $request)
    {
        return apiResponse($this->service->searchCustomer($request));
    }

    public function listProjectDealChanges(): JsonResponse
    {
        return apiResponse($this->projectDealService->listProjectDealChanges());
    }

    public function registerOnLead(string $projectDealUid): JsonResponse
    {
        return apiResponse($this->projectDealService->registerOnLead($projectDealUid));
    }

    public function getProjectCostEstimation(string $projectUid): JsonResponse
    {
        return apiResponse($this->service->getProjectCostEstimation($projectUid));
    }

    /**
     * Revert a project task from WaitingApproval status back to WaitingDistribute.
     *
     * Restricted to the root role via the route middleware.
     *
     * @param  string  $projectUid  Uid of the project that owns the task.
     * @param  string  $taskUid  Uid of the task to revert.
     * @return JsonResponse Wraps the service result (HTTP 201 on success, 400 on failure).
     */
    public function revertToDistribute(string $projectUid, string $taskUid): JsonResponse
    {
        return apiResponse($this->service->revertToDistribute($projectUid, $taskUid));
    }

    /**
     * DFEngine project list (paginated, role-scoped).
     *
     * @return JsonResponse Wraps {@see ProjectService::listProjectDFEngine()}.
     */
    public function listProjectDFEngine(): JsonResponse
    {
        return apiResponse($this->service->listProjectDFEngine());
    }

    /**
     * DFEngine task list for a single project (paginated, role-scoped).
     *
     * @param  string  $projectUid  Uid of the project whose tasks are listed.
     * @return JsonResponse Wraps {@see ProjectService::listTaskDFEngine()}.
     */
    public function listTaskDFEngine(string $projectUid): JsonResponse
    {
        return apiResponse($this->service->listTaskDFEngine($projectUid));
    }
}
