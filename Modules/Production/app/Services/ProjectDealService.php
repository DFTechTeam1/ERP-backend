<?php

namespace Modules\Production\Services;

use App\Actions\CopyDealToProject;
use App\Actions\CreateInteractiveProject;
use App\Actions\CreateQuotation;
use App\Actions\Finance\CreateMasterInvoice;
use App\Data\Production\Deal\Logs\ListLogData;
use App\Data\Production\Deal\Logs\LogActorData;
use App\Data\Production\Lead\DealChange\ListDealChangesData;
use App\Data\Production\Lead\PriceChanges\ListPriceChangesData;
use App\Enums\Cache\CacheKey;
use App\Enums\Finance\RefundStatus;
use App\Enums\Interactive\InteractiveRequestStatus;
use App\Enums\Production\ProjectDealChangePriceStatus;
use App\Enums\Production\ProjectDealChangeStatus;
use App\Enums\Production\ProjectDealStatus;
use App\Enums\Production\ProjectLeadStatus;
use App\Enums\Production\ProjectStatus;
use App\Enums\System\BaseRole;
use App\Enums\Transaction\InvoiceStatus;
use App\Enums\Transaction\TransactionType;
use App\Exceptions\DataNotFound;
use App\Repository\UserRepository;
use App\Services\EncryptionService;
use App\Services\GeneralService;
use App\Services\Geocoding;
use App\Services\NasFolderCreationService;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\Finance\Jobs\NotifyRequestPriceChangesHasBeenApproved;
use Modules\Finance\Jobs\NotifyRequestPriceChangesJob;
use Modules\Finance\Jobs\ProjectHasBeenFinal;
use Modules\Finance\Models\ProjectDealPriceChange;
use Modules\Finance\Models\ProjectDealRefund;
use Modules\Finance\Repository\InvoiceRepository;
use Modules\Finance\Repository\PriceChangeReasonRepository;
use Modules\Finance\Repository\ProjectDealPriceChangeRepository;
use Modules\Finance\Repository\ProjectDealRefundRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Hrd\Models\Employee;
use Modules\Hrd\Repository\EmployeeRepository;
use Modules\Production\Jobs\NotifyApprovalProjectDealChangeJob;
use Modules\Production\Jobs\NotifyApprovalRecipientWhenInteractiveHasBeenDelete;
use Modules\Production\Jobs\NotifyProjectDealChangesJob;
use Modules\Production\Jobs\ProjectDealCanceledJob;
use Modules\Production\Models\InteractiveProject;
use Modules\Production\Models\ProjectDealChange;
use Modules\Production\Repository\InteractiveProjectPicRepository;
use Modules\Production\Repository\InteractiveProjectRepository;
use Modules\Production\Repository\InteractiveRequestRepository;
use Modules\Production\Repository\ProjectDealChangeRepository;
use Modules\Production\Repository\ProjectDealMarketingRepository;
use Modules\Production\Repository\ProjectDealRepository;
use Modules\Production\Repository\ProjectLeadRepository;
use Modules\Production\Repository\ProjectQuotationRepository;
use Modules\Production\Repository\ProjectRepository;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\Models\Activity as ModelsActivity;

class ProjectDealService
{
    private $repo;

    private $marketingRepo;

    private $generalService;

    private $projectQuotationRepo;

    private $projectRepo;

    private $geocoding;

    private ProjectDealChangeRepository $projectDealChangeRepo;

    private ProjectDealPriceChangeRepository $projectDealPriceChangeRepo;

    private InvoiceRepository $invoiceRepo;

    private PriceChangeReasonRepository $priceChangeReasonRepo;

    private EmployeeRepository $employeeRepo;

    private InteractiveRequestRepository $interactiveRequestRepo;

    private InteractiveProjectRepository $interactiveProjectRepo;

    private NasFolderCreationService $nasFolderCreationService;

    private ProjectDealRefundRepository $projectDealRefundRepo;

    private TransactionRepository $transactionRepo;

    private InteractiveProjectPicRepository $interactiveProjectPicRepo;

    private ProjectLeadRepository $projectLeadRepo;

    /**
     * Construction Data
     *
     * @param  ProjectDealRepository  $repo  Primary repository for project_deals
     * @param  ProjectDealMarketingRepository  $marketingRepo  Marketing staff attached to a deal
     * @param  GeneralService  $generalService  Shared helpers: settings, cache, interactive, summaries
     * @param  ProjectQuotationRepository  $projectQuotationRepo  Quotations belonging to a deal
     * @param  ProjectRepository  $projectRepo  Production projects created from a deal
     * @param  Geocoding  $geocoding  Resolves venue coordinates
     * @param  ProjectDealChangeRepository  $projectDealChangeRepo  Requested edits to a final deal
     * @param  ProjectDealPriceChangeRepository  $projectDealPriceChangeRepo  Requested fix-price edits
     * @param  InvoiceRepository  $invoiceRepo  Invoices raised against a deal
     * @param  PriceChangeReasonRepository  $priceChangeReasonRepo  Master list of price-change reasons
     * @param  EmployeeRepository  $employeeRepo  Employee lookups (PIC, marketing, approvers)
     * @param  InteractiveRequestRepository  $interactiveRequestRepo  Interactive add-on requests
     * @param  InteractiveProjectRepository  $interactiveProjectRepo  Interactive projects spawned on approval
     * @param  NasFolderCreationService  $nasFolderCreationService  Creates/renames/deletes the NAS folder
     * @param  ProjectDealRefundRepository  $projectDealRefundRepo  Refund requests and their payments
     * @param  TransactionRepository  $transactionRepo  Financial transactions on a deal
     * @param  InteractiveProjectPicRepository  $interactiveProjectPicRepo  PICs on an interactive project
     * @param  ProjectLeadRepository  $projectLeadRepo  Leads a deal may have originated from
     */
    public function __construct(
        ProjectDealRepository $repo,
        ProjectDealMarketingRepository $marketingRepo,
        GeneralService $generalService,
        ProjectQuotationRepository $projectQuotationRepo,
        ProjectRepository $projectRepo,
        Geocoding $geocoding,
        ProjectDealChangeRepository $projectDealChangeRepo,
        ProjectDealPriceChangeRepository $projectDealPriceChangeRepo,
        InvoiceRepository $invoiceRepo,
        PriceChangeReasonRepository $priceChangeReasonRepo,
        EmployeeRepository $employeeRepo,
        InteractiveRequestRepository $interactiveRequestRepo,
        InteractiveProjectRepository $interactiveProjectRepo,
        NasFolderCreationService $nasFolderCreationService,
        ProjectDealRefundRepository $projectDealRefundRepo,
        TransactionRepository $transactionRepo,
        InteractiveProjectPicRepository $interactiveProjectPicRepo,
        ProjectLeadRepository $projectLeadRepo
    ) {
        $this->interactiveProjectPicRepo = $interactiveProjectPicRepo;

        $this->projectLeadRepo = $projectLeadRepo;

        $this->projectDealChangeRepo = $projectDealChangeRepo;

        $this->projectDealPriceChangeRepo = $projectDealPriceChangeRepo;

        $this->priceChangeReasonRepo = $priceChangeReasonRepo;

        $this->repo = $repo;

        $this->marketingRepo = $marketingRepo;

        $this->generalService = $generalService;

        $this->projectQuotationRepo = $projectQuotationRepo;

        $this->projectRepo = $projectRepo;

        $this->geocoding = $geocoding;

        $this->invoiceRepo = $invoiceRepo;

        $this->employeeRepo = $employeeRepo;

        $this->interactiveRequestRepo = $interactiveRequestRepo;

        $this->interactiveProjectRepo = $interactiveProjectRepo;

        $this->nasFolderCreationService = $nasFolderCreationService;

        $this->projectDealRefundRepo = $projectDealRefundRepo;

        $this->transactionRepo = $transactionRepo;
    }

    /**
     * Get list of data
     *
     * Filter can be:
     * - multiple name
     * - muliple customer name
     * - project date (start date, end date)
     * - multiple status
     * - range price
     * - multiple marketing
     *
     * Filters, paging and sorting are read from the current request, not from the
     * arguments: itemsPerPage, page, search, sortBy, and the filter keys above.
     *
     * @param  string  $select  Raw column list passed straight to the repository
     * @param  string  $where  Extra raw WHERE clause ANDed onto the request filters
     * @param  array<int, string>  $relation  Relations to eager-load
     * @return array<string, mixed> Response envelope; data holds `paginated` and `totalData`
     */
    public function list(
        string $select = '*',
        string $where = '',
        array $relation = []
    ): array {
        try {
            $user = Auth::user();
            $user = (new UserRepository)->detail(id: $user->id, select: 'id,employee_id,email');

            $itemsPerPage = request('itemsPerPage') ?? 10;
            $itemsPerPage = $itemsPerPage == -1 ? 999999 : $itemsPerPage;
            $page = request('page') ?? 1;
            $page = $page == 1 ? 0 : $page;
            $page = $page > 0 ? $page * $itemsPerPage - $itemsPerPage : 0;

            $where = 'deleted_at is null';
            $whereHas = [];

            if (request('name')) {
                $name = request('name');
                $where .= " AND name like '%{$name}%'";
            }

            if (request('customer')) {
                $customer = request('customer');
                $customerIds = implode(',', $customer);
                $whereHas[] = [
                    'relation' => 'customer',
                    'query' => "id IN ({$customerIds})",
                ];
            }

            if (request('status')) {
                $status = request('status');
                $statusIds = collect($status)->implode(',');
                $where .= " AND status IN ({$statusIds})";
            } else {
                $where .= ' AND status != ' . ProjectDealStatus::Canceled->value;
            }

            if (request('date')) {
                $dateSplit = explode(' - ', request('date'));
                if (isset($dateSplit[1])) {
                    $where .= " AND project_date BETWEEN '" . $dateSplit[0] . "' AND '" . $dateSplit[1] . "'";
                } elseif (! isset($dateSplite[1]) && isset($dateSplit[0])) {
                    $where .= " AND project_date = '" . $dateSplit[0] . "'";
                }
            }

            if (request('price')) {
                $price = request('price');
                $whereHas[] = [
                    'relation' => 'latestQuotation',
                    'query' => 'fix_price BETWEEN ' . $price[0] . ' AND ' . $price[1],
                ];
            }

            if (request('marketing')) {
                $marketing = request('marketing') ?? [];

                $marketingIds = collect($marketing)->map(function ($itemMarketing) {
                    $id = $this->generalService->getIdFromUid($itemMarketing, new Employee);

                    return $id;
                })->toArray();
                $marketingIds = implode(',', $marketingIds);

                $whereHas[] = [
                    'relation' => 'marketings',
                    'query' => "employee_id IN ({$marketingIds})",
                ];
            }

            $sorts = '';
            if (! empty(request('sortBy'))) {
                foreach (request('sortBy') as $sort) {
                    if ($sort['key'] == 'task_name') {
                        $sort['key'] = 'name';
                    }
                    if ($sort['key'] != 'pic' && $sort['key'] != 'uid') {
                        $sorts .= $sort['key'] . ' ' . $sort['order'] . ',';
                    }
                }

                $sorts = rtrim($sorts, ',');
            } else {
                $sorts .= 'project_date desc';
            }

            $paginated = $this->repo->pagination(
                $select,
                $where,
                $relation,
                $itemsPerPage,
                $page,
                $whereHas,
                $sorts
            );
            $totalData = $this->repo->list(select: 'id', where: $where, whereHas: $whereHas)->count();

            $paginated = $paginated->map(function ($item) use ($user) {

                $marketing = implode(',', $item->marketings->pluck('employee.nickname')->toArray());

                $isCancel = $item->status == ProjectDealStatus::Canceled ? true : false;
                $isHaveActiveRequestChanges = $item->activeProjectDealChange ? true : false;

                // define status. If project deal have a request price changes, wee need to make status as 'Waiting for approval', otherwise show the real status
                $isHaveRequestPriceChanges = $item->activeProjectDealPriceChange ? true : false;
                $canRequestPriceChanges = ! $isHaveRequestPriceChanges && $item->status == ProjectDealStatus::Final ? true : false;
                if ($isHaveRequestPriceChanges) {
                    $status = __('notification.waitingForApproval');
                    $statusColor = 'grey-darken-2';
                    $statusIcon = '';
                } else {
                    $status = $item->status->label();
                    $statusColor = $item->status->color();
                    $statusIcon = $item->status->icon();
                }

                $finalPrice = $item->getFinalPrice(formatPrice: true);
                $newPrice = $isHaveRequestPriceChanges ? $item->activeProjectDealPriceChange->new_price : 0;
                if ($newPrice > 0) {
                    $newPrice = 'Rp' . number_format(num: $newPrice, decimal_separator: ',');
                }

                // define refund permission
                $canAddRefund = ! $item->refund && $user->hasPermissionTo('create_refund') ? true : false;

                // interactive status
                $interactiveStatus = __('global.notAvailable');
                $canEditInteractive = false;
                $canAddInteractive = true;
                $interactiveStatusColor = 'light';
                if ($item->lastInteractiveRequest) {
                    if ($item->lastInteractiveRequest->status == InteractiveRequestStatus::Approved) {
                        $interactiveStatus = __('global.available');
                        $interactiveStatusColor = 'blue-accent-2';
                        $canEditInteractive = true;
                        $canAddInteractive = false;
                    } elseif ($item->lastInteractiveRequest->status == InteractiveRequestStatus::Pending) {
                        $interactiveStatus = __('global.waitingApproval');
                        $interactiveStatusColor = 'blue-grey-lighten-1';
                        $canAddInteractive = false;
                    } elseif ($item->lastInteractiveRequest->status == InteractiveRequestStatus::Rejected) {
                        $interactiveStatus = __('global.rejected');
                        $interactiveStatusColor = 'deep-orange-lighten-2';
                    }
                }

                $canEditProjectDeal = (bool) ! $isCancel && ! $isHaveActiveRequestChanges ? true : false;

                // if project already complete / ready to go or if project_date already passed, cannot edit or add interactive
                $projectDate = Carbon::parse($item->project_date);
                if (
                    ($item->project) &&
                    (in_array($item->project->status, [ProjectStatus::ReadyToGo->value, ProjectStatus::Completed->value])) ||
                    ($item->project && $projectDate->isPast())
                ) {
                    $canEditInteractive = false;
                    $canAddInteractive = false;

                    $canEditProjectDeal = false;
                    $canRequestPriceChanges = false;
                }
                if ($user->hasRole([BaseRole::Root->value, BaseRole::Director->value])) {
                    $canRequestPriceChanges = true;
                }

                return [
                    'uid' => Crypt::encryptString($item->id), // stand for encrypted of latest quotation id
                    'latest_quotation_id' => Crypt::encryptString($item->latestQuotation->quotation_id),
                    'name' => $item->name,
                    'venue' => $item->venue,
                    'project_date' => $item->formatted_project_date,
                    'city' => $item->city ? $item->city->name : '-',
                    'collaboration' => $item->collboration ?? '-',
                    'status' => $item->status->value,
                    'status_color' => $item->status->color(),
                    'status_icon' => $item->status->icon(),
                    'is_have_project_lead' => $item->projectLead && $user->can('assign_deal_to_lead') ? true : false,
                    'marketing' => $marketing,
                    'down_payment' => $item->getDownPaymentAmount(formatPrice: true),
                    'remaining_payment' => $item->getRemainingPayment(formatPrice: true),
                    'remaining_payment_raw' => $item->getRemainingPayment(),
                    'status' => true,
                    'status_project' => $status,
                    'status_project_color' => $statusColor,
                    'status_project_icon' => $statusIcon,
                    'fix_price' => $finalPrice,
                    'new_price' => $newPrice,
                    'customer_name' => $item->customer ? $item->customer->name : '-',
                    'latest_price' => $item->getLatestPrice(formatPrice: true),
                    'latest_price_raw' => $item->getLatestPrice(),
                    'is_fully_paid' => (bool) $item->is_fully_paid,
                    'status_payment' => $item->getStatusPayment(),
                    'status_payment_color' => $item->getStatusPaymentColor(),
                    'status_payment_icon' => $item->getStatusPaymentIcon(),
                    'can_make_payment' => $item->canMakePayment() && ! $isCancel,
                    'can_publish_project' => $item->canPublishProject() && ! $isCancel,
                    'can_make_final' => $item->canMakeFinal() && ! $isCancel,
                    'can_edit' => $canEditProjectDeal,
                    'can_delete' => (bool) ! $item->isFinal() && ! $isCancel,
                    'can_cancel' => $item->status == ProjectDealStatus::Temporary ? true : false,
                    'can_approve_event_changes' => $isHaveActiveRequestChanges && $user->hasPermissionTo('approve_project_deal_change') ? true : false,
                    'can_reject_event_changes' => $isHaveActiveRequestChanges && $user->hasPermissionTo('reject_project_deal_change') ? true : false,
                    'is_final' => $item->status == ProjectDealStatus::Final ? true : false,
                    'quotation' => [
                        'id' => $item->latestQuotation->quotation_id,
                        'fix_price' => 'Rp' . number_format(num: $item->latestQuotation->fix_price, decimal_separator: ','),
                        'main_ballroom' => 'Rp' . number_format(num: $item->latestQuotation->main_ballroom, decimal_separator: ','),
                        'prefunction' => 'Rp' . number_format(num: $item->latestQuotation->prefunction, decimal_separator: ','),
                        'high_season_fee' => 'Rp' . number_format(num: $item->latestQuotation->high_season_fee, decimal_separator: ','),
                        'equipment_fee' => 'Rp' . number_format(num: $item->latestQuotation->equipment_fee, decimal_separator: ','),
                        'sub_total' => 'Rp' . number_format(num: $item->latestQuotation->sub_total, decimal_separator: ','),
                        'sub_total_raw' => $item->latestQuotation->sub_total,
                        'fix_price_raw' => $item->latestQuotation->fix_price,
                    ],
                    'unpaidInvoices' => $item->unpaidInvoices->map(function ($invoice) {
                        return [
                            'id' => Crypt::encryptString($invoice->id),
                            'uid' => $invoice->uid,
                            'number' => $invoice->number,
                            'amount' => $invoice->amount,
                        ];
                    }),
                    'can_request_price_changes' => $canRequestPriceChanges,
                    'have_request_changes' => $isHaveActiveRequestChanges,
                    'changes_id' => $isHaveActiveRequestChanges ? Crypt::encryptString($item->activeProjectDealChange->id) : null,
                    'have_price_changes' => $isHaveRequestPriceChanges,
                    'can_approve_price_changes' => $isHaveRequestPriceChanges ? true : false,
                    'can_reject_price_changes' => $isHaveRequestPriceChanges ? true : false,
                    'changes_id' => $isHaveActiveRequestChanges ? Crypt::encryptString($item->activeProjectDealChange->id) : null,
                    'price_changes_id' => $isHaveRequestPriceChanges ? Crypt::encryptString($item->activeProjectDealPriceChange->id) : null,
                    'interactive_status' => $interactiveStatus,
                    'interactive_status_color' => $interactiveStatusColor,
                    'interactive_area' => $item->lastInteractiveRequest && ! $canAddInteractive ? $item->lastInteractiveRequest->interactive_area : null,
                    'interactive_fee' => $item->lastInteractiveRequest && ! $canAddInteractive ? $item->lastInteractiveRequest->interactive_fee : null,
                    'interactive_fix_price' => $item->lastInteractiveRequest && ! $canAddInteractive ? (string) number_format($item->lastInteractiveRequest->fix_price, 0, '', '') : null,
                    'interactive_detail' => $item->lastInteractiveRequest && ! $canAddInteractive ? $item->lastInteractiveRequest->interactive_detail : null,
                    'interactive_note' => $item->lastInteractiveRequest && ! $canAddInteractive ? $item->lastInteractiveRequest->interactive_note : null,
                    'can_edit_interactive' => $canEditInteractive,
                    'can_add_interactive' => $canAddInteractive,
                    'can_add_refund' => $canAddRefund,
                ];
            });

            return generalResponse(
                'Success',
                false,
                [
                    'paginated' => $paginated,
                    'totalData' => $totalData,
                ],
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Unimplemented datatable endpoint.
     *
     * Kept as a stub for parity with the other services; nothing calls it and it
     * has no body.
     */
    public function datatable()
    {
        //
    }

    /**
     * Get detail data
     *
     * @param  string  $uid  Plain project deal id (not encrypted)
     * @return array<string, mixed> Response envelope; data holds the deal name, uid and id
     */
    public function show(string $uid): array
    {
        try {
            $data = $this->repo->show($uid, 'name,uid,id');

            return generalResponse(
                'success',
                false,
                $data->toArray(),
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Store data
     *
     * @param  array<string, mixed>  $data  Column => value pairs for the new project deal
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function store(array $data): array
    {
        try {
            $this->repo->store($data);

            return generalResponse(
                'success',
                false,
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Update selected data
     *
     * @param  array<string, mixed>  $data  Column => value pairs to write
     * @param  string  $id  Project deal id to update
     * @param  string  $where  Raw WHERE clause used instead of $id when given
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function update(
        array $data,
        string $id,
        string $where = ''
    ): array {
        try {
            $this->repo->update($data, $id);

            return generalResponse(
                'success',
                false,
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Delete selected data
     *
     * A finalized deal can never be deleted. Deleting a draft also removes its
     * quotations and marketing rows, cancels the originating lead, drops the NAS
     * folder and tears down any non-rejected interactive request.
     *
     * @param  string  $id  Crypt-encrypted project deal id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function delete(string $id): array
    {
        DB::beginTransaction();
        try {
            $detail = $this->repo->show(uid: (string) Crypt::decryptString($id), select: 'id,name,status', relation: [
                'marketings',
                'quotations',
                'quotations.items',
                'project:id,project_deal_id',
                'lastInteractiveRequest',
                'projectLead:id,project_deal_id',
            ]);

            // only not finalized project that can be deleted
            if ($detail->isFinal()) {
                return errorResponse('Cannot delete finalized project');
            }

            foreach ($detail->quotations as $quotation) {
                $quotation->items()->delete();
            }

            $detail->quotations()->delete();
            $detail->marketings()->delete();

            // if this deal was generated from a lead, cancel the lead instead of leaving it orphaned
            if ($detail->projectLead) {
                $this->projectLeadRepo->update(
                    data: [
                        'status' => ProjectLeadStatus::CANCELLED,
                        'cancel_reason' => __('notification.leadCancelledByDealDeletion'),
                        'cancel_by' => Auth::id(),
                        'cancel_at' => Carbon::now(),
                    ],
                    where: "project_deal_id = {$detail->id}"
                );
            }

            if ($detail->project && config('app.env') !== 'testing') {
                // create nas delete request
                $this->nasFolderCreationService->sendRequest(
                    payload: [
                        'project_id' => $detail->project->id,
                    ],
                    type: 'delete'
                );
            }

            // if last inteactive request status is NOT rejected, remove the request, remove the interactive project also if exists
            if ($detail->lastInteractiveRequest && $detail->lastInteractiveRequest->status != InteractiveRequestStatus::Rejected) {
                // remove interactive project pics
                $interactiveProject = $this->interactiveProjectRepo->show(
                    uid: 'id,name,project_date',
                    select: 'id',
                    relation: [
                        'pics',
                    ],
                    where: "project_deal_id = {$detail->id}"
                );

                $interactiveName = $interactiveProject->name;
                $interactiveDate = $interactiveProject->project_date;

                if ($interactiveProject) {
                    foreach ($interactiveProject->pics as $pic) {
                        // delete from db
                        $this->interactiveProjectPicRepo->delete(id: $pic->id);
                    }

                    // delete interactive project
                    $this->interactiveProjectRepo->delete(id: 0, where: "project_deal_id = {$detail->id}");
                }

                // delete interactive request
                $this->interactiveRequestRepo->delete(id: 0, where: "project_deal_id = {$detail->id}");

                NotifyApprovalRecipientWhenInteractiveHasBeenDelete::dispatch([
                    'name' => $interactiveName,
                    'date' => $interactiveDate,
                ])->afterCommit();
            }

            $this->repo->delete(id: $detail->id);

            DB::commit();

            return generalResponse(
                __('notification.successDeleteProjectDeal'),
                false,
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Delete bulk data
     *
     * @param  array<int, string>  $ids  Project deal uids to delete
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function bulkDelete(array $ids): array
    {
        try {
            $this->repo->bulkDelete($ids, 'uid');

            return generalResponse(
                'success',
                false,
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Unfinished price formula reader.
     *
     * Reads the `area_guide_price` setting and builds an $output array that is
     * never returned, so the method always yields null. Nothing calls it.
     */
    public function getPriceFormula()
    {
        $setting = $this->generalService->getSettingByKey(param: 'area_guide_price');

        $output = [];

        if ($setting) {
            $master = json_decode($setting, true);

            $mainBallroom = [];
            $keys = [
                'Main Ballroom Fee',
                'Prefunction Fee',
                'Max Discount',
            ];
            foreach ($master['area'] as $area) {
                if (in_array($area['area'], $keys)) {
                }
            }

            $output = [
                'main_ballroom' => '',
                'prefunction' => '',
                'equipment' => '',
                'discount' => '',
                'price_up' => '',
            ];
        }
    }

    /**
     * Create new quotation data in existing deal
     *
     * Refused once the deal already has a final quotation.
     *
     * @param  array<string, mixed>  $payload  With these following structure
     *                                         - array $quotation                                  Quotation columns, plus `items`
     * @param  string  $projectDealId  Plain project deal id
     * @return array<string, mixed> Response envelope; data holds the quotation download `url`
     */
    public function createNewQuotation(array $payload, string $projectDealId): array
    {
        DB::beginTransaction();

        try {
            $projectDeal = $this->repo->show(
                uid: $projectDealId,
                select: 'id,is_fully_paid',
                relation: [
                    'finalQuotation:id,project_deal_id',
                ]
            );

            if ($projectDeal->finalQuotation) {
                return errorResponse(message: __('notification.quotationAlreadyFinal'));
            }

            $payload['quotation']['project_deal_id'] = $projectDeal->id;
            $url = CreateQuotation::run($payload, $this->projectQuotationRepo);

            DB::commit();

            return generalResponse(
                message: 'Success',
                data: [
                    'url' => $url,
                ]
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Publish project deal
     *
     * @param  string  $projectDealId  Crypt-encrypted project deal id
     * @param  string  $type  `publish` for a temporary deal, anything else finalizes it
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function publishProjectDeal(string $projectDealId, string $type): array
    {
        DB::beginTransaction();
        try {
            $projectDealId = Crypt::decryptString($projectDealId);
            $projectDeal = $this->repo->show(uid: '', where: "id = '{$projectDealId}'", select: 'id,name,project_date,status');
            $currentStatus = $projectDeal->status;

            $payload = [
                'status' => $type === 'publish' ? ProjectDealStatus::Temporary->value : ProjectDealStatus::Final->value,
                'published_at' => Carbon::now(),
                'published_by' => Auth::user()->id,
                // 'identifier_number' => $this->generalService->setProjectIdentifier()
            ];

            $this->repo->update(
                data: $payload,
                id: $projectDealId,
            );

            activity()->performedOn($projectDeal)
                ->useLog('Status Changed')
                ->causedBy(Auth::user())
                ->log("Project {$projectDeal->name} status changed from {$currentStatus->label()} to " . ProjectDealStatus::from($payload['status'])->label());

            if ($type === 'publish_final') {
                // update quotation to final
                $detail = $this->repo->show(
                    uid: $projectDealId,
                    select: 'id,name,project_date,customer_id,event_type,venue,collaboration,note,led_area,led_detail,country_id,state_id,city_id,project_class_id,longitude,latitude,status,interactive_area,interactive_detail,interactive_note',
                    relation: [
                        'latestQuotation',
                        'city:id,name',
                        'state:id,name',
                        'class:id,name',
                        'marketings:id,project_deal_id,employee_id',
                        'projectLead:id,project_deal_id,pic_id'
                    ]
                );

                $this->projectQuotationRepo->update(
                    data: [
                        'is_final' => 1,
                    ],
                    id: $detail->latestQuotation->id
                );

                $project = CopyDealToProject::run($detail, $this->generalService, $detail->is_have_interactive_element);

                activity()->performedOn($projectDeal)
                    ->useLog('Production Project Created')
                    ->causedBy(Auth::user())
                    ->log('Project has been created after ' . $projectDeal->name . ' has been publish to final');

                // create interactive project if needed
                if ($detail->interactive_area) {
                    CreateInteractiveProject::run($project->id, [
                        'interactive_area' => $detail->interactive_area,
                        'interactive_detail' => $detail->interactive_detail,
                        'interactive_note' => $detail->interactive_note,
                    ]);
                }

                // generate master invoice
                CreateMasterInvoice::run(projectDealId: $projectDealId);

                ProjectHasBeenFinal::dispatch($projectDealId)->afterCommit();
            }

            DB::commit();

            // call NAS service
            if (config('app.env') !== 'testing' && $project) {
                $this->nasFolderCreationService->sendRequest(
                    payload: [
                        'project_id' => $project->id,
                        'project_name' => $project->name,
                        'project_date' => $project->project_date,
                    ]
                );
            }

            return generalResponse(
                message: __('notification.successPublishProjectDeal'),
                data: [
                    'project' => $project ?? null,
                ]
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Get a project deal shaped for the edit form.
     *
     * Adds `quotation_items` (the latest quotation items as value/title options)
     * and an `is_final` flag on top of the deal columns.
     *
     * @param  string  $quotationId  Crypt-encrypted project deal id
     * @return array<string, mixed> Response envelope; data holds the deal for editing
     */
    public function detailProjectDealForEdit(string $quotationId): array
    {
        $data = $this->repo->show(
            uid: Crypt::decryptString($quotationId),
            select: 'id,name,project_date,customer_id,event_type,venue,collaboration,note,led_area,led_detail,country_id,state_id,city_id,project_class_id,is_high_season,equipment_type,status,include_tax',
            relation: [
                'marketings:id,project_deal_id,employee_id',
                'marketings.employee:id,uid',
                'latestQuotation',
                'latestQuotation.items:id,quotation_id,item_id',
                'latestQuotation.items.item:id,name',
                'lastInteractiveRequest',
            ]
        );

        $items = $data->latestQuotation->items->map(function ($item) {
            return [
                'value' => $item->item->id,
                'title' => $item->item->name,
            ];
        });
        $data['quotation_items'] = $items;
        $data['is_final'] = $data->status == ProjectDealStatus::Final ? true : false;

        return generalResponse(
            message: 'Success',
            data: $data->toArray()
        );
    }

    /**
     * Build the quotation PDF download link for a quotation_id.
     *
     * Mirrors the URL produced in {@see CreateQuotation}.
     *
     * @param  string  $quotationId  Human-readable quotation id; a leading `#` is stripped
     * @return string Absolute download URL carrying the encrypted quotation id
     */
    protected function buildQuotationDownloadUrl(string $quotationId): string
    {
        $encrypted = Crypt::encryptString(str_replace('#', '', $quotationId));

        return url("quotations/download/{$encrypted}/download");
    }

    /**
     * Get the quotation PDF download links of a project deal.
     *
     * Returns the latest quotation link (always present when a quotation exists)
     * and the final quotation link (null until the deal is published as final).
     *
     * @param  string  $projectDealUid  Crypt-encrypted project deal id
     * @return array{error: bool, message: string, data: array{latest_quotation: ?array{quotation_id: string, download_url: string}, final_quotation: ?array{quotation_id: string, download_url: string}}}
     */
    public function getQuotationDownloadLink(string $projectDealUid): array
    {
        try {
            $projectDealId = Crypt::decryptString($projectDealUid);

            $deal = $this->repo->show(
                uid: $projectDealId,
                select: 'id,name',
                relation: [
                    'latestQuotation:project_quotations.id,project_quotations.project_deal_id,project_quotations.quotation_id',
                    'finalQuotation:id,project_deal_id,quotation_id',
                ]
            );

            if (! $deal) {
                return errorResponse(__('notification.dataNotFound'));
            }

            if (! $deal->latestQuotation) {
                return errorResponse(__('notification.quotationNotFound'));
            }

            return generalResponse(
                message: 'Success',
                data: [
                    'latest_quotation' => [
                        'quotation_id' => $deal->latestQuotation->quotation_id,
                        'download_url' => $this->buildQuotationDownloadUrl($deal->latestQuotation->quotation_id),
                    ],
                    'final_quotation' => $deal->finalQuotation ? [
                        'quotation_id' => $deal->finalQuotation->quotation_id,
                        'download_url' => $this->buildQuotationDownloadUrl($deal->finalQuotation->quotation_id),
                    ] : null,
                ]
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    public function getProjectDealLogs(string $projectDealUid): array
    {
        try {
            $projectDealUidRaw = Crypt::decryptString($projectDealUid);
            $projectDeal = $this->repo->show(uid: $projectDealUidRaw, select: 'id');

            $activities = ModelsActivity::forSubject($projectDeal)->get()->map(function ($item) {
                return new ListLogData(
                    id: $item->id,
                    action: $item->event,
                    title: $item->log_name,
                    description: $item->description,
                    actor: $item->causer ? new LogActorData(
                        id: $item->causer->id,
                        name: $item->causer->email,
                        role: ''
                    ) : null,
                    created_at: $item->created_at,
                    change: null
                );
            })->toArray();

            return generalResponse(
                message: "Success",
                data: $activities
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Get detail of project deal
     *
     * Assembles the full deal view: quotations and their items, marketing staff,
     * invoices and transactions, interactive state, refunds and the permission
     * flags the frontend uses to decide which actions to offer.
     *
     * @param  string  $projectDealUid  Crypt-encrypted project deal id
     * @return array<string, mixed> Response envelope; data holds the assembled deal detail
     */
    public function detailProjectDeal(string $projectDealUid): array
    {
        try {
            $user = (new UserRepository)->detail(id: Auth::id());
            $projectDealUidRaw = Crypt::decryptString($projectDealUid);
            $isEdit = request('edit');

            // get detail of project deal without the transactions
            if ($isEdit) {
                return $this->detailProjectDealForEdit(quotationId: $projectDealUid);
            }

            $data = $this->repo->show(
                uid: $projectDealUidRaw,
                select: 'id,name,project_date,customer_id,event_type,venue,collaboration,project_class_id,city_id,note,led_detail,is_fully_paid,status,cancel_reason,cancel_at',
                relation: [
                    'transactions',
                    'transactions.invoice:id,number,parent_number,paid_amount,payment_date,uid',
                    'transactions.attachments:id,transaction_id,image',
                    'quotations',
                    'quotations.items:id,quotation_id,item_id',
                    'quotations.items.item:id,name',
                    'latestQuotation',
                    'activeInteractiveRequest',
                    'activeProjectDealPriceChange',
                    'finalQuotation',
                    'interactiveRequests',
                    'customer:id,name,phone,email',
                    'refund:id,project_deal_id,refund_amount,refund_type,status,refund_percentage,refund_reason,created_by,created_at',
                    'refund.createdBy:id,employee_id',
                    'refund.createdBy.employee:id,uid,name',
                    'refund.transaction',
                    'city:id,name',
                    'class:id,name',
                    'invoices' => function ($queryInvoice) {
                        $queryInvoice->where('is_main', 0)
                            ->with([
                                'transaction:id,invoice_id,created_at,transaction_date',
                                'pendingUpdate:id,invoice_id',
                            ]);
                    },
                ]
            );

            $led = collect($data->led_detail)->groupBy('name');
            $main = [];
            $prefunction = [];

            if (isset($led['main'])) {
                foreach ($led['main'] as $ledMain) {
                    foreach ($ledMain['led'] as $ledDetail) {
                        $main[] = [
                            'width' => $ledDetail['width'],
                            'height' => $ledDetail['height'],
                        ];
                    }
                }
            }

            if (isset($led['prefunction'])) {
                foreach ($led['prefunction'] as $ledPrefunction) {
                    foreach ($ledPrefunction['led'] as $ledDetailPrefunction) {
                        $prefunction[] = [
                            'width' => $ledDetailPrefunction['width'],
                            'height' => $ledDetailPrefunction['height'],
                        ];
                    }
                }
            }

            $quotations = collect($data->quotations)->map(function ($item) use ($data, $main, $prefunction) {
                return [
                    'id' => Crypt::encryptString($item->id),
                    'quotation_id' => Crypt::encryptString($item->quotation_id),
                    'quotation_number' => $item->quotation_id,
                    'name' => $data->name,
                    'venue' => $data->venue,
                    'price' => $item->fix_price,
                    'is_final' => (bool) $item->is_final,
                    'design_job' => $item->design_job,
                    'detail' => [
                        'office' => [
                            'logo' => asset('storage/settings/' . $this->generalService->getSettingByKey('company_logo')),
                            'address' => $this->generalService->getSettingByKey('company_address'),
                            'phone' => $this->generalService->getSettingByKey('company_phone'),
                            'email' => $this->generalService->getSettingByKey('company_email'),
                            'name' => $this->generalService->getSettingByKey('company_name'),
                        ],
                        'customer' => [
                            'name' => $data->customer->name,
                            'place' => $data->city->name,
                        ],
                        'quotation_number' => $item->quotation_id,
                        'event' => [
                            'project_date' => date('d F Y', strtotime($data->project_date)),
                            'event_class' => $data->class->name,
                            'venue' => $data->venue,
                            'led' => [
                                'main' => $main,
                                'prefunction' => $prefunction,
                            ],
                            'itemPreviews' => collect($item->items)->pluck('item.name')->toArray(),
                            'price' => $item->fix_price,
                            'name' => $data->name,
                        ],
                        'note' => $item->description,
                        'rules' => '
                            <ul style="list-style: circle; padding-left: 10px; padding-top: 0; font-size: 12px;">
                                <li>Minimum Down Payment sebesar 50% dari total biaya yang ditagihkan, biaya tersebut tidak dapat dikembalikan.</li>
                                <li>Pembayaran melalui rekening BCA 188 060 1225 a/n Wesley Wiyadi / Edwin Chandra Wijaya</li>
                                <li>Biaya diatas tidak termasuk pajak.</li>
                                <li>Biaya layanan diatas hanya termasuk perlengkapan multimedia DFACTORY dan tidak termasuk persewaan unit LED dan sistem multimedia lainnya bila diperlukan.</li>
                                <li>Biaya diatas termasuk Akomodasi untuk Crew bertugas di hari-H event.</li>
                            </ul>
                        ',
                        'activeInteractiveRequest' => $data->activeInteractiveRequest ? [
                            'interactive_area' => $data->activeInteractiveRequest->interactive_area,
                            'interactive_fee' => $data->activeInteractiveRequest->interactive_fee,
                            'interactive_detail' => $data->activeInteractiveRequest->interactive_detail,
                            'interactive_note' => $data->activeInteractiveRequest->interactive_note,
                        ] : null,
                    ],
                ];
            })->toArray();

            // get the final quotation
            $finalQuotation = collect([]);
            $products = [];
            $main = [];
            $prefunction = [];
            if ($data->finalQuotation) {
                $finalQuotation = $data->quotations->filter(fn($value) => $value->is_final)->values()[0];

                $finalQuotation['quotation_id'] = Crypt::encryptString($finalQuotation->quotation_id);

                $finalQuotation['remaining'] = $data->getRemainingPayment();
            }

            // define products
            $outputLed = collect($data->led_detail)->groupBy('name');
            if (isset($outputLed['main'])) {
                $main = [
                    'product' => 'Main Stage',
                    'description' => collect($outputLed['main'])->sum('totalRaw') . ' m<sup>2</sup>',
                    'amount' => $data->latestQuotation->main_ballroom,
                ];

                $products[] = $main;
            }

            if (isset($outputLed['prefunction'])) {
                $prefunction = [
                    'product' => 'Prefunction',
                    'description' => collect($outputLed['prefunction'])->sum('totalRaw') . ' m<sup>2</sup>',
                    'amount' => $data->latestQuotation->prefunction,
                ];

                $products[] = $prefunction;
            }

            if ($data->latestQuotation->equipment_fee > 0) {
                $products[] = [
                    'product' => 'Equipment',
                    'description' => '',
                    'amount' => $data->latestQuotation->equipment_fee,
                ];
            }

            if ($data->activeInteractiveRequest) {
                $products[] = [
                    'product' => 'Interactive',
                    'description' => $data->activeInteractiveRequest->interactive_area . ' m<sup>2</sup>',
                    'amount' => $data->activeInteractiveRequest->interactive_fee,
                ];
            }

            $refunds = [];
            if ($data->refund) {
                // uid: '123',
                // status: 'paid',
                // status_text: 'Paid',
                // status_color: 'green',
                // refund_amount: 1000000,
                // refund_type: 'percentage', // or 'fixed'
                // refund_percentage: 10,
                // refund_reason: 'Client cancellation',
                // created_at: '2025-10-20',
                // creator: 'John Doe',
                // payment_date: '2025-10-22',
                // paid_by: 'Finance Admin'
                $refunds[] = [
                    'uid' => Crypt::encryptString($data->refund->id),
                    'status' => $data->refund->status->value,
                    'status_text' => $data->refund->status->label(),
                    'status_color' => $data->refund->status->color(),
                    'refund_amount' => $data->refund->refund_amount,
                    'refund_type' => $data->refund->refund_type,
                    'refund_percentage' => $data->refund->refund_percentage,
                    'refund_reason' => $data->refund->refund_reason,
                    'created_at' => date('d F Y', strtotime($data->refund->created_at)),
                    'creator' => $data->refund->createdBy?->employee?->name ?? '-',
                    'payment_date' => $data->refund->transaction ? date('d F Y', strtotime($data->refund->transaction->transaction_date)) : '-',
                ];
            }

            $transactions = $data->transactions->where('transaction_type', '!=', TransactionType::Refund)->map(function ($trx) use ($data) {
                $trx['description'] = 'Receiving invoice payment';
                $trx['images'] = collect($trx->attachments)->pluck('real_path')->toArray();
                $trx['customer'] = [
                    'name' => $data->customer->name,
                ];
                $trx['invoice_date'] = $trx->invoice && $trx->invoice->payment_date
                    ? date('d F Y', strtotime($trx->invoice->payment_date))
                    : '-';
                $trx['payment_date'] = date('d F Y', strtotime($trx->created_at));

                return $trx;
            })->values();

            // we need to encrypt this data to keep it safe
            $invoiceList = $data->invoices->map(function ($invoice, $key) use ($projectDealUid, $user) {
                $invoiceUrl = URL::signedRoute(
                    name: 'invoice.download.type',
                    parameters: [
                        'type' => $invoice->status == InvoiceStatus::Unpaid ? 'collection' : 'proof_of_payment',
                        'projectDealUid' => $projectDealUid,
                        'invoiceUid' => $invoice->uid,
                        'amount' => $invoice->amount,
                        'paymentDate' => $invoice->payment_date,
                    ],
                    expiration: now()->addHours(5)
                );

                // define action in each invoice
                $canEditInvoice = true;
                $canDeleteInvoice = true;
                $canApproveChanges = (bool) $user->hasPermissionTo('approve_invoice_changes') && $invoice->status == InvoiceStatus::WaitingChangesApproval;
                $canRejectChanges = (bool) $user->hasPermissionTo('reject_invoice_changes') && $invoice->status == InvoiceStatus::WaitingChangesApproval;

                if ($invoice->status == InvoiceStatus::WaitingChangesApproval || $invoice->status == InvoiceStatus::Paid) {
                    $canEditInvoice = false;
                    $canDeleteInvoice = false;
                }

                return [
                    'type_invoice' => $key == 0 ? 'down_payment' : 'invoice',
                    'id' => Crypt::encryptString($invoice->id),
                    'uid' => $invoice->uid,
                    'amount' => $invoice->amount,
                    'paid_amount' => $invoice->paid_amount,
                    'status' => $invoice->status->label(),
                    'status_color' => $invoice->status->color(),
                    'payment_due' => date('d F Y', strtotime($invoice->payment_due)),
                    'billing_date' => date('d F Y', strtotime($invoice->payment_date)),
                    'number' => $invoice->number,
                    'can_edit_invoice' => $canEditInvoice,
                    'can_delete_invoice' => $canDeleteInvoice,
                    'can_approve_invoice' => $canApproveChanges,
                    'can_reject_invoice' => $canRejectChanges,
                    'need_to_pay' => $invoice->status == \App\ENums\Transaction\InvoiceStatus::Unpaid ? true : false,
                    'paid_at' => $invoice->transaction ? date('d F Y', strtotime($invoice->transaction->transaction_date)) : '-',
                    'invoice_url' => $invoiceUrl,
                    'pending_update_id' => $invoice->pendingUpdate ? $invoice->pendingUpdate->id : null,
                    'is_down_payment' => $invoice->is_down_payment,
                ];
            });

            $encryptionService = new EncryptionService;
            $invoiceList = $encryptionService->encrypt(string: json_encode($invoiceList), key: config('app.salt_key_encryption'));

            // generate general invoice download url
            $generalInvoiceUrl = URL::signedRoute(
                name: 'invoice.general.download',
                parameters: [
                    'i' => Crypt::encryptString($projectDealUidRaw),
                ],
                expiration: now()->addHours(6)
            );
            // encrypt the url
            $generalInvoiceUrl = $encryptionService->encrypt(
                string: json_encode(['url' => $generalInvoiceUrl]),
                key: config('app.salt_key_encryption'),
            );

            $isFinal = $data->isFinal();

            $isHaveRequestPriceChanges = $data->activeProjectDealPriceChange ? true : false;
            if ($isHaveRequestPriceChanges) {
                $status = __('notification.waitingForApproval');
                $statusColor = 'grey-darken-2';
                $statusIcon = '';
            } else {
                $status = $data->status->label();
                $statusColor = $data->status->color();
                $statusIcon = $data->status->icon();
            }
            $output = [
                'customer' => [
                    'name' => $data->customer->name,
                    'phone' => $data->customer->phone,
                    'email' => $data->customer->email,
                ],
                'uid' => $projectDealUid,
                'products' => $products,
                'name' => $data->name,
                'final_quotation' => $finalQuotation,
                'transactions' => $transactions,
                'refunds' => $refunds,
                'quotations' => $quotations,
                'remaining_payment_raw' => $data->getRemainingPayment(),
                'latest_quotation_id' => $finalQuotation->count() > 0 ? $finalQuotation['quotation_id'] : Crypt::encryptString($data->latestQuotation->quotation_id),
                'is_final' => $isFinal,
                'status_project' => $status,
                'status_project_color' => $statusColor,
                'status_project_icon' => $statusIcon,
                'can_add_more_quotation' => ! $isFinal && $data->status != ProjectDealStatus::Canceled,
                'is_cancel' => $data->status == ProjectDealStatus::Canceled ? true : false,
                'cancel_reason' => __('notification.eventHasBeenCancelBecause', ['reason' => $data->cancel_reason]),
                'cancel_at' => $data->cancel_at ? date('d F Y H:i', strtotime($data->cancel_at)) : null,
                'event_date' => date('d F Y', strtotime($data->project_date)),
                'status_payment' => $data->getStatusPayment(),
                'status_payment_color' => $data->getStatusPaymentColor(),
                'is_paid' => $data->isPaid(),
                'fix_price' => $finalQuotation->count() > 0 ? $finalQuotation->fix_price : $data->latestQuotation->fix_price,
                'remaining_price' => $data->getRemainingPayment(),
                'invoices' => $invoiceList,
                'paid_amount' => $data->getPaidAmount(),
                'general_invoice_url' => $generalInvoiceUrl,
                'can_access_log' => $user->can('access_project_deal_log')
            ];

            return generalResponse(
                message: 'Success',
                data: $output
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Adding more quotation in the selected project deal
     *
     * @param  array<string, mixed>  $payload  With these following structure
     *                                         - array $quotation                                  Quotation columns, plus `items` (item ids)
     * @param  string  $projectDealUid  Crypt-encrypted project deal id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function addMoreQuotation(array $payload, string $projectDealUid): array
    {
        DB::beginTransaction();

        try {
            $payload['quotation']['project_deal_id'] = Crypt::decryptString($projectDealUid);
            $quotation = $this->projectQuotationRepo->store(
                data: collect($payload['quotation'])->except('items')->toArray()
            );

            $quotation->items()->createMany(
                collect($payload['quotation']['items'])->map(function ($item) {
                    return [
                        'item_id' => $item,
                    ];
                })->toArray()
            );

            DB::commit();

            return generalResponse(
                message: __('notification.successAddQuotation')
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Get design job number
     *
     * The next number is simply the current project count plus one.
     *
     * @return array<string, mixed> Response envelope; data holds `designJob`
     */
    public function getDesignJob(): array
    {
        try {
            // get latest number of project
            $data = $this->projectRepo->list(
                select: 'id'
            )->count();

            $designJobNumber = $data + 1;

            return generalResponse(
                message: 'Success',
                data: [
                    'designJob' => $designJobNumber,
                ]
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Get the project deal summary for the dashboard.
     *
     * Delegates to GeneralService with a hard-coded year of 2025.
     *
     * @return array<string, mixed> Response envelope holding the summary figures
     */
    public function getProjectDealSummary(): array
    {
        return $this->generalService->getProjectDealSummary(2025);
    }

    /**
     * Cancel a project deal.
     *
     * A deal cannot be cancelled once it is final. When the deal is linked to a
     * project lead, the lead is cancelled as well and keeps the same cancellation
     * trail (reason, who and when).
     *
     * @param  array  $payload  With this following structure
     *                          - string $reason
     * @param  string  $projectDealUid  Crypt-encrypted project deal id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function cancelProjectDeal(array $payload, string $projectDealUid): array
    {
        DB::beginTransaction();
        try {
            $projectDealId = Crypt::decryptString($projectDealUid);
            $projectDeal = $this->repo->show(uid: 'id', select: 'id,status', where: "id = {$projectDealId}", relation: ['projectLead:id,project_deal_id']);

            if (! $projectDeal) {
                return errorResponse(message: __('notification.eventCannotBeCancel'));
            }

            if ($projectDeal->status === ProjectDealStatus::Final) {
                return errorResponse(message: __('notification.finalEventCannotBeCancel'));
            }

            $user = Auth::user();
            $userId = $user->id;
            $cancelAt = Carbon::now();

            $this->repo->update(data: [
                'status' => ProjectDealStatus::Canceled,
                'cancel_reason' => $payload['reason'],
                'cancel_by' => $userId,
                'cancel_at' => $cancelAt,
            ], id: $projectDealId);

            $this->projectLeadRepo->update(
                data: [
                    'status' => ProjectLeadStatus::CANCELLED,
                    'cancel_reason' => $payload['reason'],
                    'cancel_by' => $userId,
                    'cancel_at' => $cancelAt,
                ],
                where: "project_deal_id = {$projectDealId}"
            );

            ProjectDealCanceledJob::dispatch($projectDealId)->afterCommit();

            // activity log
            activity()->performedOn($projectDeal)
                ->useLog('Project Cancelled')
                ->causedBy($user)
                ->log("Project has been cancel because of '" . $payload['reason'] . "'");

            if ($projectDeal->projectLead) {
                activity()->performedOn($projectDeal->projectLead)
                    ->useLog('Project Cancelled')
                    ->causedBy($user)
                    ->log('Project lead was invalid because project deal has been cancelled');
            }

            DB::commit();

            return generalResponse(
                message: __('notification.projectDealHasBeenCanceled')
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Here we request changes on final project deal
     *
     * Nothing is applied here - the request is recorded as pending and the
     * approvers are notified.
     *
     * @param  array  $payload  With these following structure
     *                          - array $detail_changes                              With these following structure
     *                          - string $old_value
     *                          - string $new_value
     *                          - string $label
     * @param  string  $projectDealUid  Crypt-encrypted project deal id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function updateFinalDeal(array $payload, string $projectDealUid): array
    {
        DB::beginTransaction();
        try {
            $user = Auth::user();
            $projectDealId = Crypt::decryptString($projectDealUid);

            $changes = $this->projectDealChangeRepo->store([
                'requested_by' => $user->id,
                'requested_at' => Carbon::now(),
                'detail_changes' => $payload['detail_changes'],
                'project_deal_id' => $projectDealId,
                'status' => ProjectDealChangeStatus::Pending,
            ]);

            NotifyProjectDealChangesJob::dispatch(changesId: $changes->id)->afterCommit();

            DB::commit();

            return generalResponse(
                message: 'Success request changes on final event'
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Approve project deal changes
     *
     * Only a pending change may be approved. On approval the recorded edits are
     * written onto the deal, its quotation and its project, the project cache is
     * cleared and the requester is notified.
     *
     * @param  string  $projectDetailChangesUid  Crypt-encrypted project_deal_changes id
     * @param  array  $payload  Empty for an ERP request (the actor comes from the session and
     *                          must hold `approve_project_deal_change`); from the emailed link
     *                          it carries
     *                          - int $approval_id                                   Approving user id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function approveChangesProjectDeal(string $projectDetailChangesUid, array $payload = []): array
    {
        DB::beginTransaction();
        try {
            $projectDetailChangesId = Crypt::decryptString($projectDetailChangesUid);

            // get detail project deal
            $change = $this->projectDealChangeRepo->show([
                'where' => ['id' => $projectDetailChangesId],
                'with' => [
                    'projectDeal:id,name,project_date,status',
                    'projectDeal.project:id,uid,project_deal_id',
                    'requester:id,email,employee_id',
                    'requester.employee:id,name',
                ],
            ]);

            if (! $change) {
                DB::rollBack();

                return errorResponse(message: __('notification.dataNotFound'));
            }

            // only a pending change may be decided. Re-approving would apply the
            // edit to the deal a second time and re-notify the requester
            if (! $this->canApprovalDealChanges($change)) {
                DB::rollBack();

                return errorResponse(message: $change->status == ProjectDealChangeStatus::Approved
                    ? 'Changes has already approved'
                    : 'Changes has already rejected');
            }

            if (! empty($payload)) { // this request came from email
                $userId = $payload['approval_id'];
            } else { // this request came from website
                $user = (new UserRepository)->detail(id: Auth::id());
                $userId = $user->id;

                // validate permission
                if (! $user->hasPermissionTo('approve_project_deal_change')) {
                    DB::rollBack();

                    return errorResponse(message: "You don't have permission to take this action", code: 403);
                }
            }

            // update project deal table
            $this->projectDealChangeRepo->update($change, [
                'approval_at' => Carbon::now(),
                'approval_by' => $userId,
                'status' => ProjectDealChangeStatus::Approved,
            ]);

            $changes = $change->detail_changes;
            // build payload to update the main data
            $payloadUpdate = [];
            $mainPayload = [];
            $needUpdateQuotationNote = false;
            $payloadQuotation = [];
            $haveNameChanges = false;
            foreach ($changes as $key => $changeData) {
                switch ($changeData['label']) {
                    case 'Name':
                        $field = 'name';
                        break;

                    case 'Event Type':
                        $field = 'event_type';
                        break;

                    case 'Event Note':
                        $field = 'note';
                        break;

                    case 'Led Detail':
                        $field = 'led_detail';
                        break;

                    case 'Led Area':
                        $field = 'led_area';
                        break;

                    case 'Quotation Note':
                        $field = 'quotation_note';
                        break;

                    case 'Include Tax':
                        $field = 'include_tax';
                        break;

                    case 'With Accommodation':
                        $field = 'with_accommodation';
                        break;

                    default:
                        $field = null;
                        break;
                }

                if ($field) {
                    if ($field == 'quotation_note') {
                        $needUpdateQuotationNote = true;
                        $payloadQuotation['description'] = $changeData['new_value'];
                    } elseif ($field == 'with_accommodation') {
                        $needUpdateQuotationNote = true;
                        $payloadQuotation['is_include_accomodation'] = $changeData['new_value'];
                    } else {
                        $payloadUpdate[$field] = $changeData['new_value'];
                        $mainPayload[$field] = $changeData['new_value'];

                        if ($field === 'name') {
                            $haveNameChanges = true;
                        }
                    }
                }
            }

            // change the real data
            $this->repo->update(data: $payloadUpdate, id: $change->project_deal_id);

            // update quotation if needed
            if ($needUpdateQuotationNote) {
                $this->projectQuotationRepo->update(
                    data: $payloadQuotation,
                    id: 'id',
                    where: "project_deal_id = {$change->project_deal_id}"
                );
            }

            // update projects
            $this->projectRepo->update(
                data: collect($payloadUpdate)->except('include_tax')->toArray(),
                id: 'id',
                where: "project_deal_id = {$change->project_deal_id}"
            );

            // delete project cache
            if ($change->projectDeal->project) {
                (new GeneralService)->clearCache('detailProject' . $change->projectDeal->project->id);
            }

            NotifyApprovalProjectDealChangeJob::dispatch(changeId: $projectDetailChangesId, type: 'approved')->afterCommit();

            DB::commit();

            // only if changes contain name, and environment is on local, staging or production and current project deal have final status
            if ($haveNameChanges && config('app.env') != 'testing' && $change->projectDeal->status == ProjectDealStatus::Final) {
                // create nas delete request
                $currentProject = $this->projectRepo->show(uid: 'uid', select: 'id,uid,name,project_date', where: "project_deal_id = {$change->project_deal_id}");
                $this->nasFolderCreationService->sendRequest(
                    payload: [
                        'project_id' => $currentProject->id,
                        'changed_project_name_to' => $currentProject->name,
                        'changed_project_date_to' => $currentProject->project_date,
                    ],
                    type: 'update'
                );
            }

            return generalResponse(
                message: 'Success'
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Here we reject the the changes
     *
     * Only a pending change may be rejected; the deal itself is never touched.
     *
     * @param  string  $projectDetailChangesUid  Crypt-encrypted project_deal_changes id
     * @param  array  $payload  Empty for an ERP request (the actor comes from the session);
     *                          from the emailed link it carries
     *                          - int $approval_id                                   Rejecting user id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function rejectChangesProjectDeal(string $projectDetailChangesUid, array $payload = []): array
    {
        DB::beginTransaction();
        try {
            $projectDetailChangesId = Crypt::decryptString($projectDetailChangesUid);

            $change = $this->projectDealChangeRepo->show([
                'where' => ['id' => $projectDetailChangesId],
            ]);

            if (! $change) {
                DB::rollBack();

                return errorResponse(message: __('notification.dataNotFound'));
            }

            // rejecting an already-approved change would flip the status after the
            // deal has been edited, leaving the two permanently out of sync
            if (! $this->canApprovalDealChanges($change)) {
                DB::rollBack();

                return errorResponse(message: $change->status == ProjectDealChangeStatus::Approved
                    ? 'Changes has already approved'
                    : 'Changes has already rejected');
            }

            if (empty($payload)) {
                $user = Auth::user();
                $userId = $user->id;
            } else {
                $userId = $payload['approval_id'];
            }

            $this->projectDealChangeRepo->update($change, [
                'status' => ProjectDealChangeStatus::Rejected,
                'rejected_at' => Carbon::now(),
                'rejected_by' => $userId,
            ]);

            DB::commit();

            NotifyApprovalProjectDealChangeJob::dispatch(changeId: $projectDetailChangesId, type: 'rejected')->afterCommit();

            return generalResponse(message: 'Success reject changes');
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Here we will define function to request changes in project deal fix price.
     * This changes requires approval from the management.
     *
     * @param  array  $payload  With these following structure
     *                          - string $price
     *                          - string $reason
     * @param  string  $projectDealUid  Crypt-encrypted project deal id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function requestPriceChanges(array $payload, string $projectDealUid): array
    {
        DB::beginTransaction();
        try {
            $projectDealId = Crypt::decryptString($projectDealUid);

            // validation
            // return error if current project deal already have child invoice and transactions
            $projectDeal = $this->repo->show(
                uid: $projectDealId,
                select: 'id,is_fully_paid',
                relation: [
                    'finalQuotation',
                    'invoices',
                    'transactions',
                ]
            );

            // if ($projectDeal->invoices->count() > 1 || $projectDeal->transactions->isNotEmpty()) {
            //     return errorResponse(message: __('notification.projectDealHasChildInvoicesOrTransactions'));
            // }

            // record price changes. old price came from finalQuotation->fix_price
            $changes = $this->projectDealPriceChangeRepo->store([
                'project_deal_id' => $projectDealId,
                'requested_by' => Auth::id(),
                'requested_at' => Carbon::now(),
                'old_price' => $projectDeal->finalQuotation->fix_price,
                'new_price' => $payload['price'],
                'reason_id' => $payload['reason_id'],
                'custom_reason' => $payload['custom_reason'] ?? null,
                'status' => ProjectDealChangePriceStatus::Pending,
            ]);

            // notify the director to approve this changes. Send job
            NotifyRequestPriceChangesJob::dispatch(
                projectDealChangeId: $changes->id,
                newPrice: $payload['price'],
                reason: $changes->real_reason
            )->afterCommit();

            DB::commit();

            return generalResponse(message: __('notification.requestPriceChangesSuccess'));
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Approve price changes
     * Change price on quotation and raw data on invoice
     *
     * Only a pending request may be approved. The actor is taken from the
     * `approvalId` query parameter when the emailed link is used, otherwise from
     * the session.
     *
     * @param  string  $priceChangeId  Price change id, plain or Crypt-encrypted
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function approvePriceChanges(string $priceChangeId): array
    {
        DB::beginTransaction();
        try {
            $priceChangeId = $this->resolvePriceChangeId($priceChangeId);

            $changes = $this->projectDealPriceChangeRepo->show([
                'where' => ['id' => $priceChangeId],
            ]);

            if (! $changes) {
                DB::rollBack();

                return errorResponse(message: __('notification.dataNotFound'));
            }

            // only a pending request may be approved. Approving twice would push the
            // price onto the quotation and invoice again and re-notify the requester
            if (! $this->canApprovalPriceChanges($changes)) {
                DB::rollBack();

                return errorResponse(message: __('notification.priceChangesAlreadyDecided'));
            }

            // here we will change quotation fix price and raw_data on parent invoice
            $this->projectQuotationRepo->update(
                data: [
                    'fix_price' => $changes->new_price,
                ],
                where: 'project_deal_id = ' . $changes->project_deal_id,
            );

            // change raw data on invoices
            $currentInvoice = $this->invoiceRepo->show(
                uid: 'id',
                select: 'id,raw_data,uid',
                where: "project_deal_id = {$changes->project_deal_id} and is_main = 1"
            );

            if (! $currentInvoice) {
                DB::rollBack();

                return errorResponse(message: __('notification.mainInvoiceNotFound'));
            }

            $raw = $currentInvoice->raw_data;
            $raw['fixPrice'] = 'Rp' . number_format($changes->new_price, 0, ',', '.');
            $raw['remainingPayment'] = 'Rp' . number_format($changes->new_price, 0, ',', '.');

            $this->invoiceRepo->update(
                data: [
                    'raw_data' => $raw,
                ],
                id: $currentInvoice->uid
            );

            // updatte price changes status
            // this action can take by user on the erp or from email
            // if this action came from email, we will use payload to get the user id
            if (request()->has('approvalId')) {
                $userId = request('approvalId');
            } else {
                $user = Auth::user();
                $userId = $user->id;
            }

            $this->projectDealPriceChangeRepo->update($changes, [
                'status' => ProjectDealChangePriceStatus::Approved,
                'approved_at' => Carbon::now(),
                'approved_by' => $userId,
            ]);

            NotifyRequestPriceChangesHasBeenApproved::dispatch(changeId: $priceChangeId)->afterCommit();

            DB::commit();

            return generalResponse(
                message: __('notification.successApprovePriceChanges'),
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Reject price changes
     *
     * Only a pending request may be rejected; the quotation and invoice keep the
     * current price.
     *
     * @param  string  $priceChangeId  Price change id, plain or Crypt-encrypted
     * @param  string|null  $reason  Rejection note; falls back to "No reason provided"
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function rejectPriceChanges(string $priceChangeId, ?string $reason = null): array
    {
        DB::beginTransaction();
        try {
            $priceChangeId = $this->resolvePriceChangeId($priceChangeId);

            $changes = $this->projectDealPriceChangeRepo->show([
                'where' => ['id' => $priceChangeId],
            ]);

            if (! $changes) {
                DB::rollBack();

                return errorResponse(message: __('notification.dataNotFound'));
            }

            // only a pending request may be rejected, otherwise an approved price
            // change would be flipped to rejected after the price was already applied
            if (! $this->canApprovalPriceChanges($changes)) {
                DB::rollBack();

                return errorResponse(message: __('notification.priceChangesAlreadyDecided'));
            }

            // this action can take by user on the erp or from email
            // if this action came from email, we will use payload to get the user id
            if (request()->has('approvalId')) {
                $userId = request('approvalId');
            } else {
                $user = Auth::user();
                $userId = $user->id;
            }

            $this->projectDealPriceChangeRepo->update($changes, [
                'status' => ProjectDealChangePriceStatus::Rejected->value,
                'rejected_at' => Carbon::now(),
                'rejected_by' => $userId,
                'rejected_reason' => $reason ?? 'No reason provided',
            ]);

            NotifyRequestPriceChangesHasBeenApproved::dispatch(changeId: $priceChangeId, type: 'rejected')->afterCommit();

            DB::commit();

            return generalResponse(
                message: __('notification.successRejectPriceChanges'),
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Delete a price change request.
     *
     * @param  string  $changeId  Plain price change id
     * @return array<string, mixed> Response envelope with a success/error message
     *
     * @throws DataNotFound Caught internally and returned as an error response
     */
    public function deletePriceChangesRequest(string $changeId)
    {
        try {
            $changes = $this->projectDealPriceChangeRepo->show([
                'where' => [
                    'id' => $changeId,
                ],
                'select' => ['id'],
            ]);

            if (! $changes) {
                throw new DataNotFound('Request is not found');
            }

            $changes->delete();

            return generalResponse(
                message: 'Success delete price changes request'
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Get price change reasons
     *
     * Cached for seven days under CacheKey::PriceChangeReasons.
     *
     * @return array<string, mixed> Response envelope; data holds value/title options
     */
    public function getPriceChangeReasons(): array
    {
        $data = Cache::get(CacheKey::PriceChangeReasons->value);

        if (! $data) {
            $data = Cache::remember(
                key: CacheKey::PriceChangeReasons->value,
                ttl: now()->addDays(7),
                callback: function () {
                    return $this->priceChangeReasonRepo->list(
                        select: 'id,name'
                    )->map(function ($item) {
                        return [
                            'value' => $item->id,
                            'title' => $item->name,
                        ];
                    })->toArray();
                }
            );
        }

        return generalResponse(
            message: 'Success',
            data: $data
        );
    }

    /**
     * A price change request may only be withdrawn while it is still pending.
     *
     * @param  ProjectDealPriceChange  $deal  The price change request to test
     * @return bool True when the request can still be deleted
     */
    protected function canDeletePriceChanges(ProjectDealPriceChange $deal): bool
    {
        if ($deal->status === ProjectDealChangePriceStatus::Pending) {
            return true;
        }

        return false;
    }

    /**
     * A price change request is only actionable while it is still pending.
     *
     * Approving or rejecting a decided request would push the price onto the
     * quotation and invoice a second time, so the API and the list flags both
     * gate on this.
     *
     * @param  ProjectDealPriceChange  $deal  The price change request to test
     * @return bool True when the request can still be approved or rejected
     */
    protected function canApprovalPriceChanges(ProjectDealPriceChange $deal): bool
    {
        if ($deal->status === ProjectDealChangePriceStatus::Pending) {
            return true;
        }

        return false;
    }

    /**
     * A deal change is only actionable while it is still pending. Approving or
     * rejecting an already-decided change would re-apply the edit to the deal
     * and re-notify the requester, so both the API and the list flags gate on
     * this.
     *
     * @param  ProjectDealChange  $deal  The deal change to test
     * @return bool True when the change can still be approved or rejected
     */
    protected function canApprovalDealChanges(ProjectDealChange $deal): bool
    {
        return $deal->status === ProjectDealChangeStatus::Pending;
    }

    /**
     * The price change id reaches this service in two shapes: the approve and
     * reject links mailed to the directors carry the Crypt-encrypted id, while
     * the ERP calls the API routes with the plain id. Accept both rather than
     * making one of the two callers fail to resolve the record.
     *
     * @param  string  $priceChangeId  Price change id, plain or Crypt-encrypted
     * @return string The plain price change id
     */
    protected function resolvePriceChangeId(string $priceChangeId): string
    {
        try {
            return Crypt::decryptString($priceChangeId);
        } catch (DecryptException) {
            return $priceChangeId;
        }
    }

    /**
     * Get list of requested changes on project deal details.
     *
     * Paging comes from the request (`itemsPerPage`, `page`) and an optional
     * `status` of pending/approved/rejected narrows the list. Rows carry the
     * can_approve/can_reject/can_delete flags derived from their status.
     *
     * @return array<string, mixed> Response envelope; data holds `paginated`
     *                              (ListDealChangesData) and `totalData`
     */
    public function listProjectDealChanges(): array
    {
        try {
            /** @var array<int, ListDealChangesData> */
            $output = [];

            $itemsPerPage = (int) (request('itemsPerPage') ?? 10);

            $params = [
                'select' => [
                    'id',
                    'project_deal_id',
                    'detail_changes',
                    'requested_by',
                    'requested_at',
                    'approval_by',
                    'approval_at',
                    'rejected_by',
                    'rejected_at',
                    'status',
                ],
                'with' => [
                    'projectDeal:id,name,project_date',
                    'requester:id,employee_id',
                    'requester.employee:id,name',
                    'approval:id,employee_id',
                    'approval.employee:id,name',
                ],
                'whereHas' => ['projectDeal'],
            ];

            $statusValue = match (request('status')) {
                'pending' => ProjectDealChangeStatus::Pending->value,
                'approved' => ProjectDealChangeStatus::Approved->value,
                'rejected' => ProjectDealChangeStatus::Rejected->value,
                default => null,
            };

            if ($statusValue !== null) {
                $params['where'] = ['status' => $statusValue];
            }

            $data = $this->projectDealChangeRepo->paginate($params, $itemsPerPage);

            $output = $data->getCollection()->map(function ($item) {
                return new ListDealChangesData(
                    uid: Crypt::encryptString($item->id),
                    project_deal_id: $item->projectDeal->id,
                    project_deal_uid: Crypt::encryptString($item->projectDeal->id),
                    event_name: $item->projectDeal->name,
                    project_date: $item->projectDeal->project_date,
                    request_by: $item->requester?->employee?->name ?? '-',
                    requested_at: $item->requested_at,
                    status: $item->status->label(),
                    detail_changes: $item->detail_changes,
                    approved_at: $item->approval_at,
                    rejected_at: $item->rejected_at,
                    can_approve: $this->canApprovalDealChanges($item),
                    can_reject: $this->canApprovalDealChanges($item),
                    can_delete: $this->canApprovalDealChanges($item),
                );
            });
            $totalData = $data->total();

            return generalResponse(
                message: 'Success',
                data: [
                    'paginated' => $output,
                    'totalData' => $totalData,
                ]
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Get list of request changes on project deal price
     *
     * Paging comes from the request (`itemsPerPage`, `page`) and an optional
     * `status` of pending/approved/rejected narrows the list.
     *
     * @return array<string, mixed> Response envelope; data holds `paginated`
     *                              (ListPriceChangesData) and `totalData`
     */
    public function requestChangesList(): array
    {
        try {
            $itemsPerPage = (int) (request('itemsPerPage') ?? 10);

            $params = [
                'select' => [
                    'id',
                    'project_deal_id',
                    'old_price',
                    'new_price',
                    'status',
                    'requested_by',
                    'requested_at',
                    'reason_id',
                    'custom_reason',
                    'rejected_at',
                    'approved_at',
                ],
                'with' => [
                    'projectDeal:id,name,project_date',
                    'requesterBy:id,employee_id',
                    'requesterBy.employee:id,name',
                    'reason:id,name',
                ],
                'whereHas' => ['projectDeal'],
            ];

            $statusValue = match (request('status')) {
                'pending' => ProjectDealChangePriceStatus::Pending->value,
                'approved' => ProjectDealChangePriceStatus::Approved->value,
                'rejected' => ProjectDealChangePriceStatus::Rejected->value,
                default => null,
            };

            if ($statusValue !== null) {
                $params['where'] = ['status' => $statusValue];
            }

            $data = $this->projectDealPriceChangeRepo->paginate($params, $itemsPerPage);
            $totalData = $data->total();

            $output = $data->getCollection()->map(function ($item) {
                return new ListPriceChangesData(
                    uid: $item->id,
                    project_deal_id: $item->projectDeal->id,
                    project_deal_uid: Crypt::encryptString($item->projectDeal->id),
                    event_name: $item->projectDeal->name,
                    project_date: $item->projectDeal->project_date,
                    request_by: $item->requesterBy->employee->name,
                    old_price: $item->old_price,
                    new_price: $item->new_price,
                    difference: $item->new_price - $item->old_price,
                    reason: $item->real_reason,
                    status: $item->status->label(),
                    approved_at: null,
                    rejected_at: null,
                    can_approve: $this->canApprovalPriceChanges($item),
                    can_reject: $this->canApprovalPriceChanges($item),
                    can_delete: $this->canDeletePriceChanges($item),
                );
            });

            return generalResponse(
                message: 'Success',
                data: [
                    'paginated' => $output,
                    'totalData' => $totalData,
                ]
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Adding interactive to project deal
     * Here we just create interactive request, and wait for approval from director
     *
     * @param  string  $projectDealUid  Crypt-encrypted project deal id
     * @param  array  $payload  With these following structure
     *                          - string|int $interactive_area
     *                          - array $interactive_detail
     *                          - string $interactive_note
     *                          - string $interactive_fee
     *                          - string $fix_price
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function addInteractive(string $projectDealUid, array $payload): array
    {
        return $this->generalService->addInteractive(
            projectDealUid: $projectDealUid,
            payload: $payload,
            withDatabaseTransaction: true
        );
    }

    /**
     * Adding interactive to project deal
     * Here we update interactive detail in the project_deals table and price in the project_quotations table
     *
     * Only a pending request may be approved. The actor is taken from the `actorId`
     * request parameter when present, otherwise from the session.
     *
     * @param  string  $requestId  Crypt-encrypted interactive request id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function approveInteractiveRequest(string $requestId): array
    {
        DB::beginTransaction();
        try {
            $requestId = Crypt::decryptString($requestId);

            $currentRequest = $this->interactiveRequestRepo->show(uid: $requestId, select: 'id,status');
            if ($currentRequest->status != InteractiveRequestStatus::Pending) {
                return errorResponse(message: __('notification.interactiveRequestAlreadyProcessed'), code: 500);
            }

            if (request('actorId')) {
                $actorId = request('actorId');
            } else {
                $actorId = Auth::id();
            }

            $request = $this->interactiveRequestRepo->show(
                uid: $requestId,
                select: 'id,project_deal_id,interactive_detail,interactive_area,interactive_note,interactive_fee,fix_price,status',
                relation: [
                    'projectDeal:id,name,project_date,status',
                    'projectDeal.latestQuotation',
                    'projectDeal.invoices',
                    'projectDeal.project:id,project_deal_id',
                    'requester:id,email,employee_id',
                    'requester.employee:id,name',
                ]
            );

            // update project deal table
            $this->repo->update(
                data: [
                    'interactive_detail' => $request->interactive_detail,
                    'interactive_area' => $request->interactive_area,
                    'interactive_note' => $request->interactive_note,
                ],
                id: $request->project_deal_id
            );

            // update project_quotations table
            $subTotal = $request->projectDeal->latestQuotation->sub_total + $request->interactive_fee;
            $total = $subTotal - $request->projectDeal->latestQuotation->maximum_discount;
            $fixPrice = $request->fix_price > 0 ? $request->fix_price : $request->projectDeal->latestQuotation->fix_price;
            $this->projectQuotationRepo->update(
                data: [
                    'fix_price' => $fixPrice,
                    'interactive_fee' => $request->interactive_fee,
                    'sub_total' => $subTotal,
                    'total' => $total,
                ],
                where: "project_deal_id = {$request->project_deal_id} and is_final = 1"
            );

            // update raw data in all invoices
            foreach ($request->projectDeal->invoices as $invoice) {
                $rawData = $invoice->raw_data;

                $currentTransactions = collect($rawData['transactions'])->map(function ($trx) {
                    return str_replace(['Rp', '.', ',00', ','], '', $trx['payment']);
                });

                $remainingPayment = $fixPrice - (! empty($currentTransactions) ? $currentTransactions->sum() : 0);

                $fixPriceFormatted = 'Rp' . number_format($fixPrice, 0, '.', ',');
                $remainingPayment = 'Rp' . number_format($remainingPayment, 0, '.', ',');
                $rawData['remainingPayment'] = $remainingPayment;
                $rawData['fixPrice'] = $fixPriceFormatted;

                // inject led interactive
                $currentLed = $rawData['led'];
                $newLed = array_merge($currentLed, $request->interactive_detail);
                $rawData['led'] = $newLed;

                // update invoice
                $this->invoiceRepo->update(
                    data: [
                        'raw_data' => $rawData,
                    ],
                    id: $invoice->uid
                );
            }

            // update request
            $this->interactiveRequestRepo->update(
                data: [
                    'status' => InteractiveRequestStatus::Approved,
                    'approved_at' => Carbon::now(),
                    'approved_by' => $actorId,
                ],
                id: $requestId
            );

            // create interactive project
            $currentInteractive = $this->interactiveProjectRepo->show(
                uid: 'uid',
                select: 'id,uid',
                where: "name = '{$request->projectDeal->name}' and project_date = '{$request->projectDeal->project_date}'"
            );
            if ($request->projectDeal->status == ProjectDealStatus::Final && ($request->projectDeal) && ($request->projectDeal->project) && ! $currentInteractive) {
                CreateInteractiveProject::run(projectId: $request->projectDeal->project->id, payload: [
                    'interactive_detail' => $request->interactive_detail,
                    'interactive_area' => $request->interactive_area,
                    'interactive_note' => $request->interactive_note,
                ]);
            }
            if ($currentInteractive) {
                $this->interactiveProjectRepo->update(
                    data: [
                        'led_detail' => $request->interactive_detail,
                        'led_area' => $request->interactive_area,
                        'note' => $request->interactive_note,
                    ],
                    id: $currentInteractive->uid
                );
            }

            DB::commit();

            return generalResponse(
                message: __('notification.successApproveInteractiveRequest')
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse(message: $th, code: 400);
        }
    }

    /**
     * Reject interactive request
     *
     * @param  string  $requestId  Crypt-encrypted interactive request id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function rejectInteractiveRequest(string $requestId): array
    {
        DB::beginTransaction();
        try {
            // check status first
            $requestId = Crypt::decryptString($requestId);

            $currentRequest = $this->interactiveRequestRepo->show(uid: $requestId, select: 'id,status,project_deal_id', relation: ['projectDeal:id,name,project_date,status']);
            if ($currentRequest->status != InteractiveRequestStatus::Pending) {
                return errorResponse(message: __('notification.interactiveRequestAlreadyProcessed'), code: 500);
            }

            $currentInteractive = $this->interactiveProjectRepo->show(
                uid: 'uid',
                select: 'id',
                where: "name = '{$currentRequest->projectDeal->name}' and project_date = '{$currentRequest->projectDeal->project_date}'"
            );

            $payloadUpdateRequest = [];

            if ($currentInteractive) {
                $payloadUpdateRequest['status'] = InteractiveRequestStatus::Approved;
            } else {
                $payloadUpdateRequest['status'] = InteractiveRequestStatus::Rejected;
                $payloadUpdateRequest['rejected_at'] = Carbon::now();
                $payloadUpdateRequest['rejected_by'] = Auth::id();
            }

            $this->interactiveRequestRepo->update(
                data: $payloadUpdateRequest,
                id: $requestId
            );

            DB::commit();

            return generalResponse(
                message: __('notification.successRejectInteractiveRequest')
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse(message: $th, code: 400);
        }
    }

    /**
     * Get list of interactive requests
     *
     * Paging and filters are read from the current request.
     *
     * @return array<string, mixed> Response envelope; data holds `paginated` and `totalData`
     */
    public function listInteractiveRequests(): array
    {
        try {
            $user = Auth::user();

            $itemsPerPage = request('itemsPerPage') ?? 10;
            $page = request('page') ?? 1;
            $page = $page == 1 ? 0 : $page;
            $page = $page > 0 ? $page * $itemsPerPage - $itemsPerPage : 0;

            $where = 'status = ' . InteractiveRequestStatus::Pending->value;

            if (request('status')) {
                $where = 'status = ' . request('status');
            }

            $orderBy = 'id desc';

            $data = $this->interactiveRequestRepo->list(
                select: 'id,project_deal_id,requester_id,status,interactive_detail,interactive_area,interactive_note,interactive_fee,fix_price,approved_at,rejected_at',
                where: $where,
                relation: [
                    'requester:id,employee_id',
                    'requester.employee:id,user_id,name',
                    'projectDeal' => function ($queryDeal) {
                        $queryDeal->selectRaw('id,name,project_date')
                            ->where('deleted_at', null);
                    },
                ],
                whereHas: [
                    [
                        'relation' => 'projectDeal',
                        'query' => 'deleted_at IS NULL',
                    ],
                ],
                limit: $itemsPerPage,
                page: $page,
                orderBy: $orderBy
            );
            $totalData = $this->interactiveRequestRepo->list(select: 'id', where: $where)->count();

            $paginated = $data->map(function ($item) {
                return [
                    'id' => Crypt::encryptString($item->id),
                    'project_deal_uid' => Crypt::encryptString($item->project_deal_id),
                    'project_name' => $item?->projectDeal?->name,
                    'project_date' => $item?->projectDeal ? date('d F Y', strtotime($item->projectDeal->project_date)) : null,
                    'requester' => $item->requester->employee->name,
                    'status' => $item->status->label(),
                    'status_color' => $item->status->color(),
                    'interactive_area' => $item->interactive_area . 'm<sup>2</sup>',
                    'interactive_fee' => 'Rp' . number_format($item->interactive_fee, 0, ',', '.'),
                    'fix_price' => 'Rp' . number_format($item->fix_price, 0, ',', '.'),
                    'interactive_detail' => $item->interactive_detail,
                    'approved_at' => $item->approved_at ? date('d F Y', strtotime($item->approved_at)) : null,
                    'rejected_at' => $item->rejected_at ? date('d F Y', strtotime($item->rejected_at)) : null,
                ];
            });

            return generalResponse(
                message: 'Success',
                data: [
                    'paginated' => $paginated,
                    'totalData' => $totalData,
                ],
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Request project deal selection list
     * This function is used to get project deal list for selection purpose
     *
     * @return array<mixed> Response envelope; data holds value/title options
     */
    public function requestProjectDealSelectionList(): array
    {
        $search = request('search');
        $where = '1 = 1';
        $itemsPerPage = request('per_page') ?? 10;
        $itemsPerPage = $itemsPerPage == -1 ? 999999 : $itemsPerPage;
        $page = request('page') ?? 1;
        $page = $page == 1 ? 0 : $page;
        $page = $page > 0 ? $page * $itemsPerPage - $itemsPerPage : 0;

        if ($search) {
            $where .= " and name like '%{$search}%'";
        }

        $paginated = $this->repo->pagination(
            select: 'id,name,project_date,status,customer_id',
            where: $where,
            relation: [
                'latestQuotation',
                'customer:id,name',
                'refund:id,project_deal_id',
            ],
            itemsPerPage: $itemsPerPage,
            page: $page
        );

        $paginated = $paginated->map(function ($item) {
            $item['uid'] = Crypt::encryptString($item->id);
            $item['latest_price_raw'] = $item->latestQuotation ? $item->latestQuotation->fix_price : 'Rp0';
            $item['customer_name'] = $item->customer ? $item->customer->name : '-';
            $item['disabled'] = $item->refund ? true : false;

            return $item;
        });

        return generalResponse(
            message: 'Success',
            data: $paginated->toArray()
        );
    }

    /**
     * Store project deal refund request
     *
     * @param  array  $payload  With these following structure
     *                          - string|int $refund_amount
     *                          - string|int $refund_percentage
     *                          - string $refund_type
     *                          - string $refund_reason
     * @param  string  $projectDealUid  Crypt-encrypted project deal id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function storeRefund(array $payload, string $projectDealUid): array
    {
        DB::beginTransaction();
        try {
            $projectDealId = Crypt::decryptString($projectDealUid);

            // return error if project deal has already have refund data
            $check = $this->projectDealRefundRepo->show(uid: 'id', select: 'id', where: "project_deal_id = {$projectDealId}");

            if ($check) {
                return errorResponse(__('notification.eventHasBeenAlreadyHaveRefund'));
            }

            $this->projectDealRefundRepo->store(data: [
                'project_deal_id' => $projectDealId,
                'refund_amount' => $payload['refund_amount'],
                'refund_percentage' => $payload['refund_percentage'] ?? 0,
                'refund_type' => $payload['refund_type'] ?? null,
                'refund_reason' => $payload['refund_reason'] ?? null,
                'status' => RefundStatus::Pending->value, // pending
            ]);

            DB::commit();

            return generalResponse(
                message: __('notification.successCreateProjectDealRefundRequest')
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * List project deal refunds
     *
     * Paging and filters are read from the current request.
     *
     * @return array<string, mixed> Response envelope; data holds `paginated` and `totalData`
     */
    public function listRefunds(): array
    {
        $itemsPerPage = request('itemsPerPage') ?? 10;
        $itemsPerPage = $itemsPerPage == -1 ? 999999 : $itemsPerPage;
        $page = request('page') ?? 1;
        $page = $page == 1 ? 0 : $page;
        $page = $page > 0 ? $page * $itemsPerPage - $itemsPerPage : 0;

        $where = '1 = 1';
        $whereHas = [];

        if (request('name')) {
            $whereHas[] = [
                'relation' => 'projectDeal',
                'query' => "name like '%" . request('name') . "%'",
            ];
        }

        if (request('status')) {
            $status = collect(request('status'))->implode(',');
            $where .= " and status in ({$status})";
        }

        $sorts = '';
        if (! empty(request('sortBy'))) {
            foreach (request('sortBy') as $sort) {
                if ($sort['key'] == 'task_name') {
                    $sort['key'] = 'name';
                }
                if ($sort['key'] != 'pic' && $sort['key'] != 'uid') {
                    $sorts .= $sort['key'] . ' ' . $sort['order'] . ',';
                }
            }

            $sorts = rtrim($sorts, ',');
        } else {
            $sorts .= 'created_at desc';
        }

        $paginated = $this->projectDealRefundRepo->pagination(
            select: 'id,project_deal_id,refund_amount,status,refund_type,refund_percentage,created_by',
            where: $where,
            relation: [
                'projectDeal:id,name,project_date',
                'projectDeal.latestQuotation',
                'createdBy:id,employee_id',
                'createdBy.employee:id,nickname',
            ],
            itemsPerPage: $itemsPerPage,
            page: $page,
            whereHas: $whereHas,
            orderBy: $sorts
        );
        $paginated = $paginated->map(function ($item) {
            $item['uid'] = Crypt::encryptString($item->id);
            $item['event_name'] = $item->projectDeal->name;
            $item['project_deal_uid'] = Crypt::encryptString($item->project_deal_id);
            $item['project_date'] = date('d F Y', strtotime($item->projectDeal->project_date));
            $item['status_text'] = $item->status->label();
            $item['status_color'] = $item->status->color();
            $item['deal_price'] = $item->projectDeal->latestQuotation->fix_price ?? 0;
            $item['creator'] = $item->createdBy->employee->nickname ?? '-';

            return $item;
        });

        $totalData = $this->projectDealRefundRepo->list(select: 'id', where: $where, whereHas: $whereHas)->count();

        return generalResponse(
            'Success',
            false,
            [
                'paginated' => $paginated,
                'totalData' => $totalData,
            ],
        );
    }

    /**
     * Detail project deal refund
     *
     * @param  string  $refundUid  Crypt-encrypted refund id
     * @return array<string, mixed> Response envelope; data holds the refund with its payments
     */
    public function detailRefund(string $refundUid): array
    {
        try {
            $refundId = Crypt::decryptString($refundUid);
            $detail = $this->projectDealRefundRepo->show(
                uid: $refundId,
                select: 'id,project_deal_id,refund_amount,refund_percentage,refund_type,refund_reason,status,created_at',
                relation: [
                    'projectDeal:id,name,project_date',
                    'projectDeal.latestQuotation',
                    'createdBy:id,employee_id',
                    'createdBy.employee:id,name',
                    'transaction',
                    'transaction.attachments',
                ]
            );

            $imageProof = null;
            if (($detail->transaction) && ($detail->transaction->attachments->count() > 0)) {
                $imageProof = asset('storage/transactions/refunds/' . $detail->transaction->attachments[0]->image);
            }

            $output = [
                'uid' => $refundUid,
                'event_name' => $detail->projectDeal->name,
                'project_date' => date('d F Y', strtotime($detail->projectDeal->project_date)),
                'deal_price' => $detail->projectDeal->latestQuotation->fix_price ?? 0,
                'status' => $detail->status->value,
                'status_text' => $detail->status->label(),
                'status_color' => $detail->status->color(),
                'refund_type' => $detail->refund_type,
                'refund_percentage' => $detail->refund_percentage,
                'refund_amount' => $detail->refund_amount,
                'refund_reason' => $detail->refund_reason,
                'creator' => $detail->createdBy->employee->name ?? '-',
                'created_at' => date('d F Y, H:i', strtotime($detail->created_at)),

                // 'payment_date' => null,
                // 'paid_amount' => null,
                // 'payment_method' => null,
                // 'paid_by' => null,
                // 'payment_proof' => null,
                // 'payment_notes' => null,
                'payment_date' => $detail->transaction ? date('d F Y, H:i', strtotime($detail->transaction->transaction_date)) : null,
                'paid_amount' => $detail->transaction ? $detail->transaction->payment_amount : null,
                'payment_method' => $detail->transaction ? $detail->transaction->payment_method : null,
                'payment_proof' => $imageProof,
                'payment_notes' => $detail->transaction ? $detail->transaction->note : '-',
            ];

            return generalResponse(
                message: 'Success',
                data: $output
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Make refund payment
     *
     * @param  array  $payload  With these following structure
     *                          - string|int $payment_amount
     *                          - string $payment_date
     *                          - string $payment_method
     *                          - string|null $payment_notes
     *                          - file|null $payment_proof
     * @param  string  $refundUid  Crypt-encrypted refund id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function makeRefundPayment(array $payload, string $refundUid): array
    {
        $tmpImage = [];
        DB::beginTransaction();
        try {
            $refundId = Crypt::decryptString($refundUid);
            $refund = $this->projectDealRefundRepo->show(
                uid: $refundId,
                select: 'id,project_deal_id,refund_amount,status',
                relation: [
                    'projectDeal:id,customer_id,identifier_number',
                ]
            );

            // validate payment_amount with refund_amount
            if ($refund->refund_amount != $payload['payment_amount']) {
                return errorResponse(__('notification.paymentAmountNotMatchWithRefundAmount'));
            }

            // update status
            $this->projectDealRefundRepo->update(
                data: [
                    'status' => RefundStatus::Paid->value, // paid
                ],
                id: $refundId
            );

            $trx = $this->transactionRepo->store(data: [
                'debit_credit' => 'credit',
                'project_deal_id' => $refund->project_deal_id,
                'customer_id' => $refund->projectDeal->customer_id,
                'payment_amount' => $payload['payment_amount'],
                'note' => $payload['payment_notes'] ?? null,
                'trx_id' => "TRX - {$refund->projectDeal->identifier_number} - RFN -" . now()->format('Y'),
                'transaction_date' => date('Y-m-d H:i:s', strtotime($payload['payment_date'])),
                'transaction_type' => TransactionType::Refund->value,
                'sourceable_type' => ProjectDealRefund::class,
                'sourceable_id' => $refund->id,
            ]);

            if ((isset($payload['payment_proof'])) && $payload['payment_proof'] != null) {
                $imageName = $this->generalService->uploadImageandCompress(
                    path: 'transactions/refunds',
                    image: $payload['payment_proof'],
                    compressValue: 1
                );

                if (! $imageName) {
                    DB::rollBack();

                    return errorResponse(message: 'Failed to process transaction');
                }

                $tmpImage[] = $imageName;

                $trx->attachments()->create([
                    'image' => $imageName,
                ]);
            }

            DB::commit();

            return generalResponse(
                message: __('notification.successMakeRefundPayment')
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            // delete image
            if (count($tmpImage) > 0) {
                foreach ($tmpImage as $tmpFile) {
                    if (Storage::exists('transactions/refunds/' . $tmpFile)) {
                        Storage::delete('transactions/refunds/' . $tmpFile);
                    }
                }
            }

            return errorResponse($th);
        }
    }

    /**
     * Delete project deal refund
     *
     * @param  string  $refundUid  Crypt-encrypted refund id
     * @return array<string, mixed> Response envelope with a success/error message
     */
    public function deleteRefund(string $refundUid): array
    {
        try {
            $refundId = Crypt::decryptString($refundUid);

            // cannot delete refund with status paid
            $check = $this->projectDealRefundRepo->show(uid: $refundId, select: 'id,status');

            if ($check && $check->status === RefundStatus::Paid) {
                return errorResponse(__('notification.cannotDeletePaidRefund'));
            }

            if (! $check) {
                return errorResponse(__('notification.refundDataNotFound'));
            }

            $this->projectDealRefundRepo->delete(id: $refundId);

            return generalResponse(
                message: __('notification.successDeleteProjectDealRefundRequest')
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Get all available PIC and current PIC to show in dialog Subtitute PIC
     *
     * @param  string  $interactiveUid  Crypt-encrypted interactive project id
     * @return array<string, mixed> Response envelope; data holds the current and available PICs
     */
    public function getPicForSubtitute(string $interactiveUid): array
    {
        try {
            $projectId = getIdFromUid($interactiveUid, new InteractiveProject);

            $project = $this->interactiveProjectRepo->show($interactiveUid, 'id,name,project_date');
            $startDate = date('Y-m-d', strtotime('-7 days', strtotime($project->project_date)));
            $endDate = date('Y-m-d', strtotime('+7 days', strtotime($project->project_date)));

            $pics = $this->generalService->mainProcessToGetPicScheduler($interactiveUid, $startDate, $endDate);

            $selectedPic = $this->interactiveProjectPicRepo->list(
                'id,intr_project_id,employee_id',
                "intr_project_id = {$projectId}",
                ['employee:id,uid,name,email,employee_id,avatar'],
            );

            $pics = collect($pics)->filter(function ($filter) use ($selectedPic) {
                return ! in_array(
                    $filter['id'],
                    collect($selectedPic)->pluck('employee.uid')->toArray()
                );
            })->values();

            // make selected pic format same as available pic
            $selectedPic = collect((object) $selectedPic)->map(function ($item) use ($interactiveUid, $startDate, $endDate) {
                return [
                    'id' => $item->employee->uid,
                    'current_id' => $item->id, // additional key for frontend use
                    'name' => $item->employee->name,
                    'email' => $item->employee->email,
                    'avatar' => $item->employee->avatar,
                    'employee_id' => $item->employee->employee_id,
                    'projects' => getPicWorkload($item->employee, $interactiveUid, $startDate, $endDate),
                    'is_recommended' => false,
                ];
            })->toArray();

            return generalResponse(
                'success',
                false,
                [
                    'current_pic' => $selectedPic,
                    'available_pic' => $pics,
                ],
            );
        } catch (\Throwable $e) {
            return errorResponse($e);
        }
    }

    public function registerOnLead(string $projectDealUid): array
    {
        try {
            $uid = Crypt::decryptString($projectDealUid);

            $deals = $this->repo->show(uid: $uid, relation: ['customer:id,name,phone']);

            if (! $deals) {
                throw new DataNotFound('Project deal is not found');
            }

            $token = request()->bearerToken();
            $payloadLead = [
                'name' => $deals->name,
                'customerPhone' => $deals->customer ? ($deals->customer?->phone ?? null) : null,
                'projectDate' => $deals->project_date,
                'eventType' => $deals->event_type->value,
                'venue' => $deals->venue,
                'cityId' => $deals->city_id,
                'collaboration' => $deals->collaboration,
                'note' => $deals->note,
                'totalLed' => $deals->led_area,
                'projectClassId' => $deals->project_class_id,
                'createdBy' => $deals->marketings->count() > 0 ? $deals->marketings->first()->employee_id : Auth::user()->employee_id,
                'is_final' => 1,
                'ledDetail' => $deals->led_detail ? json_encode($deals->led_detail) : null,
                'projectDealId' => $deals->id,
            ];

            try {
                $responseExpress = Http::withToken($token)->post(config('app.express_endpoint') . '/production/project-leads', $payloadLead);
                logging('response create leads', [
                    'status' => $responseExpress->status(),
                    'response' => $responseExpress->json(),
                    'payload' => $payloadLead
                ]);

                if ($responseExpress->status() >= 400) {
                    throw new DataNotFound('Failed to create project leads');
                }
            } catch (\Throwable $th) {
                throw new DataNotFound('Cannot create project leads');
            }

            return generalResponse(
                message: 'Success create leads',
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }
}
