<?php

namespace Modules\Finance\Services;

use App\Actions\Finance\GenerateInvoiceContent;
use App\Enums\Finance\InvoiceRequestUpdateStatus;
use App\Enums\Transaction\InvoiceStatus;
use App\Exceptions\DataNotFound;
use App\Exports\SummaryFinanceExport;
use App\Models\User;
use App\Services\GeneralService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Modules\Finance\Exceptions\InvoiceNotFound;
use Modules\Finance\Jobs\ApproveInvoiceChangesJob;
use Modules\Finance\Jobs\InvoiceHasBeenCreatedJob;
use Modules\Finance\Jobs\InvoiceHasBeenDeletedJob;
use Modules\Finance\Jobs\RejectInvoiceChangesJob;
use Modules\Finance\Jobs\RequestInvoiceChangeJob;
use Modules\Finance\Models\Invoice;
use Modules\Finance\Repository\InvoiceRepository;
use Modules\Finance\Repository\InvoiceRequestUpdateRepository;
use Modules\Finance\Repository\TransactionRepository;
use Modules\Production\Repository\ProjectDealRepository;

class InvoiceService
{
    private $repo;

    private $projectDealRepo;

    private $generalService;

    private $transactionRepo;

    private $invoiceRequestUpdateRepo;

    /**
     * Construction Data
     */
    public function __construct(
        InvoiceRepository $repo,
        ProjectDealRepository $projectDealRepo,
        GeneralService $generalService,
        TransactionRepository $transactionRepo,
        InvoiceRequestUpdateRepository $invoiceRequestUpdateRepo
    ) {
        $this->repo = $repo;

        $this->projectDealRepo = $projectDealRepo;

        $this->generalService = $generalService;

        $this->transactionRepo = $transactionRepo;

        $this->invoiceRequestUpdateRepo = $invoiceRequestUpdateRepo;
    }

    /**
     * Get list of data
     */
    public function list(
        string $select = '*',
        string $where = '',
        array $relation = []
    ): array {
        try {
            $itemsPerPage = request('itemsPerPage') ?? 2;
            $page = request('page') ?? 1;
            $page = $page == 1 ? 0 : $page;
            $page = $page > 0 ? $page * $itemsPerPage - $itemsPerPage : 0;
            $search = request('search');

            if (! empty($search)) {
                $where = "lower(name) LIKE '%{$search}%'";
            }

            $paginated = $this->repo->pagination(
                $select,
                $where,
                $relation,
                $itemsPerPage,
                $page
            );
            $totalData = $this->repo->list('id', $where)->count();

            // format response
            $paginated = collect((object) $paginated)->map(function ($item) {
                $uid = Crypt::encryptString($item->id);

                return [
                    'uid' => $uid,
                    'number' => $item->parent_number,
                    'sequence' => $item->sequence,
                    'amount' => 'Rp' . number_format(num: $item->amount, decimal_separator: ','),
                    'paid_amount' => 'Rp' . number_format(num: $item->paid_amount, decimal_separator: ','),
                    'status' => $item->status->label(),
                    'status_color' => $item->status->color(),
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

    public function datatable()
    {
        //
    }

    /**
     * Get detail data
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
     * Generate new invoice
     *
     * If current project deal have unpaid invoice, return error
     *
     * @param  array  $data  With this following structure
     *                       - string $transaction_date
     *                       - string|int $amount
     * @param  string  $type  Type will be 'bill', 'current' or 'general'
     */
    public function store(array $data, string $projectDealUid): array
    {
        try {
            $user = Auth::user();

            // generate invoice to bill to customer
            $paymentDate = $data['transaction_date'];
            $paymentDue = now()->parse($paymentDate)->addDays(7)->format('Y-m-d');
            $projectDealId = Crypt::decryptString($projectDealUid);

            // get project deal data
            $projectDeal = $this->projectDealRepo->show(uid: $projectDealId, select: 'id,customer_id,identifier_number,led_detail,country_id,state_id,city_id,name,venue,project_date,is_fully_paid', relation: [
                'transactions',
                'finalQuotation',
                'unpaidInvoice:id,project_deal_id',
                'invoices:id,project_deal_id',
            ]);
            $currentInvoiceCount = $projectDeal->invoices->count();

            if ($projectDeal->unpaidInvoice) {
                return errorResponse(message: __('notification.cannotCreateInvoiceIfYouHaveAnotherUnpaidInovice'));
            }

            // get invoice parent
            $invoiceParent = $this->repo->show(uid: 'uid', select: 'id,number,project_deal_id', where: "project_deal_id = {$projectDeal->id} AND is_main = 1");
            $lastInvoice = $invoiceParent->getLastInvoice();

            $nextSequence = $lastInvoice->sequence + 1;

            // define next suffix invoice
            $suffix = chr(64 + $nextSequence);
            $invoiceNumber = "{$invoiceParent->number} {$suffix}";

            // generate invoice content
            $invoiceContent = GenerateInvoiceContent::run(deal: $projectDeal, amount: $data['amount'], invoiceNumber: $invoiceNumber, requestDate: $paymentDate);

            $payload = [
                'amount' => $data['amount'],
                'paid_amount' => 0,
                'payment_due' => $paymentDue,
                'payment_date' => $paymentDate,
                'project_deal_id' => $projectDealId,
                'customer_id' => $projectDeal->customer_id,
                'status' => InvoiceStatus::Unpaid,
                'raw_data' => $invoiceContent,
                'parent_number' => $invoiceParent->number,
                'number' => $invoiceNumber,
                'is_main' => false,
                'sequence' => $nextSequence,
                'is_down_payment' => $data['is_down_payment'] ?? false,
            ];

            $invoice = $this->repo->store($payload);

            // generate url with expired time
            $paramSignedRoute = [
                'i' => $projectDealUid,
                'n' => Crypt::encryptString($invoice->id),
                'additional' => 1,
                'am' => $data['amount'],
                'rd' => $paymentDate,
            ];
            if ($currentInvoiceCount == 0) {
                $paramSignedRoute['t'] = 'downPayment';
            }

            $url = URL::signedRoute(
                name: 'invoice.download.type',
                parameters: [
                    'type' => 'collection',
                    'projectDealUid' => $projectDealUid,
                    'invoiceUid' => $invoice->uid,
                    'amount' => $data['amount'],
                    'paymentDate' => $paymentDate,
                    'isDownPayment' => $data['is_down_payment'] ? 1 : 0,
                ],
                expiration: now()->addMinutes(5)
            );

            // running notifications
            InvoiceHasBeenCreatedJob::dispatch($invoice->uid, $user);

            activity()->performedOn($projectDeal)
                ->causedBy($user)
                ->useLog('Invoice issued')
                ->log('Invoice for Rp. ' . number_format($data['amount']) . ' has been issued');

            return generalResponse(
                message: 'success',
                data: [
                    'url' => $url,
                ]
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Here we save temporary data for invoice update.
     * Need Director approval to change the invoice.
     *
     * @param  int  $invoiceId
     */
    public function updateTemporaryData(array $payload): array
    {
        DB::beginTransaction();
        try {
            $invoiceId = $this->generalService->getIdFromUid($payload['invoice_uid'], new Invoice);
            $payload['invoice_id'] = $invoiceId;
            $payload['status'] = InvoiceRequestUpdateStatus::Pending->value;
            $updateData = $this->invoiceRequestUpdateRepo->store(data: $payload);

            // update invoice status
            $this->repo->update(data: [
                'status' => InvoiceStatus::WaitingChangesApproval,
            ], id: $payload['invoice_uid']);

            // send notification to director
            RequestInvoiceChangeJob::dispatch($updateData);

            // Realtime bell notification to configured approvers so the new
            // Request → Invoice Changes menu lights up without a refresh.
            try {
                app(InvoiceChangeRequestService::class)
                    ->notifyApproversOfNewRequest($updateData->loadMissing([
                        'invoice:id,uid,number,project_deal_id',
                        'invoice.projectDeal:id,name,identifier_number',
                        'user:id,employee_id',
                        'user.employee:id,name',
                    ]));
            } catch (\Throwable $notifError) {
                logging('realtime notify failed on invoice change request create', [$notifError]);
            }

            DB::commit();

            return generalResponse(
                message: __('notification.successRequestInvoiceChanges')
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Reject changes for invoice
     *
     * @param  array  $payload  With these following structure
     *                          * - string $reason
     */
    public function rejectChanges(array $payload, string $invoiceUid, bool $fromExternalUrl = false, string|int|null $pendingUpdateId = null): array
    {
        DB::beginTransaction();
        try {
            $invoiceId = $this->generalService->getIdFromUid($invoiceUid, new Invoice);

            // validate current data, return error if current changes already approved or rejected
            $currentChanges = $this->invoiceRequestUpdateRepo->show(
                uid: $pendingUpdateId,
                select: 'status'
            );
            if ($currentChanges->status == InvoiceRequestUpdateStatus::Approved || $currentChanges->status == InvoiceRequestUpdateStatus::Rejected) {
                DB::rollBack();

                return errorResponse(message: __('notification.noChangesToApprove'));
            }

            $actorId = Auth::id();
            if ($fromExternalUrl) {
                $actorUid = request('dir');
                $actorId = $this->generalService->getIdFromUid($actorUid, new User);
                $pendingUpdateId = request('cid');
            }

            // update invoice request update status to rejected
            $this->invoiceRequestUpdateRepo->update(
                data: [
                    'status' => InvoiceRequestUpdateStatus::Rejected->value,
                    'rejected_at' => Carbon::now(),
                    'rejected_by' => $actorId,
                    'reason' => $payload['reason'] ?? null,
                ],
                where: "invoice_id = {$invoiceId} AND id = {$pendingUpdateId}"
            );

            // update invoice status to unpaid
            $this->repo->update(data: [
                'status' => InvoiceStatus::Unpaid->value,
            ], id: $invoiceUid);

            // call job to send notification just like in approveChanges method
            RejectInvoiceChangesJob::dispatch($pendingUpdateId)->afterCommit();

            DB::commit();

            return generalResponse(
                message: __('notification.successRejectInvoiceChanges')
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Approve changes for invoice
     */
    public function approveChanges(string $invoiceUid, bool $fromExternalUrl = false, string|int|null $pendingUpdateId = null): array
    {
        DB::beginTransaction();
        try {
            $invoiceId = $this->generalService->getIdFromUid($invoiceUid, new Invoice);

            $actorId = Auth::id();
            if ($fromExternalUrl) {
                $actorUid = request('dir');
                $actorId = $this->generalService->getIdFromUid($actorUid, new User);
                $pendingUpdateId = request('cid');
            }

            $currentChanges = $this->invoiceRequestUpdateRepo->show(
                uid: $pendingUpdateId,
                select: 'amount,payment_date,id,status',
                relation: [
                    'invoice:id,parent_number,number,sequence,raw_data',
                    'user:id,email,employee_id',
                    'user.employee:id,name',
                ]
            );

            // validate if current changes already approved
            if ($currentChanges->status == InvoiceRequestUpdateStatus::Approved || $currentChanges->status == InvoiceRequestUpdateStatus::Rejected) {
                DB::rollBack();

                return errorResponse(message: __('notification.noChangesToApprove'));
            }

            $this->invoiceRequestUpdateRepo->update(
                data: [
                    'status' => InvoiceRequestUpdateStatus::Approved->value,
                    'approved_at' => Carbon::now(),
                    'approved_by' => $actorId,
                ],
                where: "invoice_id = {$invoiceId}"
            );

            // update the real invoice, we also update the raw_data column
            $invoice = $this->repo->show(uid: $invoiceUid, select: 'id,raw_data');
            $rawData = $invoice->raw_data;
            $rawDataFixPrice = str_replace(['Rp', ','], '', $rawData['fixPrice']);
            $transactions = $rawData['transactions'] ?? [];

            $payloadUpdate = [
                'status' => InvoiceStatus::Unpaid->value,
            ];

            if ($currentChanges->amount) {
                $payloadUpdate['amount'] = $currentChanges->amount;

                // set remaining payment
                $remainingPayment = $rawDataFixPrice - $currentChanges->amount;
                $rawData['remainingPayment'] = 'Rp' . number_format(num: $remainingPayment, decimal_separator: ',');

                // update latest transaction item if transactions exists
                if (count($transactions) > 0) {
                    $lastTransaction = end($transactions);
                    $lastTransaction['payment'] = 'Rp' . number_format(num: $currentChanges->amount, decimal_separator: ',');

                    // replace old latest transaction with new one
                    $transactions[count($transactions) - 1] = $lastTransaction;
                }
            }
            if ($currentChanges->payment_date) {
                $paymentDate = date('Y-m-d', strtotime($currentChanges->payment_date));
                // set payment due for the next 7 days
                $payloadUpdate['payment_due'] = now()->parse($paymentDate)->addDays(7)->format('Y-m-d');
                $payloadUpdate['payment_date'] = $paymentDate;

                $rawData['paymentDue'] = date('d F Y', strtotime($payloadUpdate['payment_due']));
                $rawData['trxDate'] = date('d F Y', strtotime($paymentDate));

                // update transaction_date in latest transaction if transactions exists
                if (count($transactions) > 0) {
                    $lastTransaction = end($transactions);
                    $lastTransaction['transaction_date'] = date('d F Y', strtotime($paymentDate));
                    $transactions[count($transactions) - 1] = $lastTransaction;
                }
            }
            $rawData['transactions'] = $transactions;

            $payloadUpdate['raw_data'] = $rawData;

            $this->repo->update(data: $payloadUpdate, id: $invoiceUid);

            ApproveInvoiceChangesJob::dispatch($currentChanges->id)->afterCommit();

            DB::commit();

            return generalResponse(
                message: __('notification.successApproveInvoiceChanges')
            );
        } catch (\Throwable $th) {
            DB::rollBack();

            return errorResponse($th);
        }
    }

    /**
     * Update selected data
     *
     * Here we will update in main table which is invoices table, then update invoice content in the raw_date column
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
     */
    public function delete(string $invoiceUid): array
    {
        try {
            $invoice = $this->repo->show(
                uid: $invoiceUid,
                select: 'id,uid,parent_number,project_deal_id,status,number',
                relation: [
                    'projectDeal:id,name',
                ]
            );

            if ($invoice->status == InvoiceStatus::Paid) {
                return errorResponse(message: __('notification.cannotDeletePaidInvoice'));
            }

            $parentNumber = $invoice->parent_number;
            $projectName = $invoice->projectDeal->name;

            $user = Auth::user();

            $this->repo->delete(invoiceUid: $invoiceUid);

            InvoiceHasBeenDeletedJob::dispatch($parentNumber, $projectName, $user);

            activity()->performedOn($invoice->projectDeal)
                ->causedBy($user)
                ->useLog('Invoice Deleted')
                ->log('Invoice ' . $invoice->number . ' has been deleted');

            return generalResponse(
                __('notification.successDeleteInvoice'),
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Delete bulk data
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
     * Download the invoice based on invoice id
     */
    public function downloadInvoice(bool $isSaveLocally = false, string|null $invoiceUid = null): string|\Illuminate\Http\Response
    {
        $invoiceId = request('n');
        if ($invoiceUid) {
            $invoiceId = $invoiceUid;
        }
        $invoice = $this->repo->show(uid: $invoiceId, select: 'id,raw_data,parent_number,number,sequence,project_deal_id', relation: [
            'projectDeal:id,name,project_date,customer_id',
            'projectDeal.customer:id,name',
            'projectDeal.finalQuotation:id,project_deal_id,description',
            'projectDeal.transactions:id,payment_amount,transaction_date,project_deal_id',
        ]);

        $description = $invoice->projectDeal->finalQuotation->description;

        // only get the parent number
        $invoiceNumber = $invoice->sequence == 0 ? $invoice->number : $invoice->parent_number;

        // replace '\' or '/' to avoid error in the file name
        $invoiceNumber = str_replace(['/', '\/'], ' ', $invoiceNumber);
        $rawData = $invoice->raw_data;
        $rawData['description'] = $description;

        // set the amount and transaction date based on user input when invoice type is downpayment
        // if ($invoiceType == 'downPayment') {
        //     $rawData['amountRequest'] = 'Rp'.number_format(num: $invoice->amount, decimal_separator: ',');
        //     $rawData['transactionDateRequest'] = date('d F Y', strtotime($invoice->payment_date));
        //     $rawData['transactions'] = [];
        //     $remaining = (float) $rawData['fixPrice'] - (float) $invoice->amount;
        //     $rawData['remainingPayment'] = 'Rp'.number_format(num: $remaining, decimal_separator: ',');
        // }

        $pdf = Pdf::loadView('invoices.invoice', $rawData)
            ->setPaper('A4')
            ->setOption([
                'isPhpEnabled' => true,
                'isHtml5ParserEnabled' => true,
                'debugPng' => false,
                'debugLayout' => false,
                'debugCss' => false,
            ]);

        $filename = "Inv {$invoiceNumber} - {$invoice->projectDeal->customer->name} - {$invoice->projectDeal->project_date}.pdf";

        if ($isSaveLocally) {
            $invoicePath = "invoices/{$invoice->projectDeal->customer->name}/" . $filename;
            $pdf->save(filename: $invoicePath, disk: 'public');

            return $invoicePath;
        }

        return $pdf->download(filename: $filename);
    }

    /**
     * Download general invoice based on invoice id
     *
     * @param  $payload  Will have these following structure
     *                  - string $projectDealUid
     */
    public function downloadGeneralInvoice(array $payload): Response
    {
        $projectDealId = Crypt::decryptString($payload['projectDealUid']);
        $projectDeal = $this->projectDealRepo->show(
            uid: $projectDealId,
            select: 'id',
            relation: [
                'mainInvoice',
                'finalQuotation:id,project_deal_id,description',
            ]
        );

        // only get the parent number
        $invoiceNumber = $projectDeal->mainInvoice->sequence == 0 ? $projectDeal->mainInvoice->number : $projectDeal->mainInvoice->parent_number;

        // reformat transaction and remaining payment
        $rawData = $projectDeal->mainInvoice->raw_data;
        $rawData['transactions'] = [];
        $rawData['remainingPayment'] = $rawData['fixPrice'];

        // insert quotation note
        $rawData['description'] = $projectDeal->finalQuotation->description;

        // replace '\' or '/' to avoid error in the file name
        $invoiceNumber = str_replace(['/', '\/'], ' ', $invoiceNumber);

        if (empty($rawData['invoiceNumber'])) {
            $rawData['invoiceNumber'] = $invoiceNumber;
        }

        $pdf = Pdf::loadView('invoices.invoice', $rawData)
            ->setPaper('A4')
            ->setOption([
                'isPhpEnabled' => true,
                'isHtml5ParserEnabled' => true,
                'debugPng' => false,
                'debugLayout' => false,
                'debugCss' => false,
            ]);

        $filename = "Inv {$invoiceNumber} - {$projectDeal->mainInvoice->projectDeal->customer->name} - {$projectDeal->mainInvoice->projectDeal->project_date}.pdf";

        activity()->performedOn($projectDeal)
            ->useLog('General Invoice Downloaded')
            ->log('General invoice has been downloaded');

        return $pdf->download(filename: $filename);
    }

    /**
     * Download invoice based on type.
     * Type will be:
     * - general invoice
     * - collection invoice
     * - proof of payment invoice
     * - history invoice
     *
     * Here we we will call another method based on type, for example
     * if type is 'general', we will call downloadGeneralInvoice method.
     */
    public function downloadInvoiceBasedOnType(string $type, array $payload): Response
    {
        switch ($type) {
            case 'general':
                return $this->downloadGeneralInvoice($payload);
            case 'collection':
                return $this->downloadCollectionInvoice($payload);
            case 'proof_of_payment':
                return $this->downloadProofOfPaymentInvoice($payload);
            case 'history':
                return $this->downloadHistoryInvoice($payload);
            default:
                abort(404);
        }

        abort(404);
    }

    /**
     * Build the invoice PDF download URL based on type.
     *
     * Instead of streaming the PDF (as {@see downloadInvoiceBasedOnType} does), this returns
     * the URL of the {@see invoice.download.type} route so it can be consumed by MCP clients.
     *
     * @param  array{projectDealUid: ?string, amount: ?string, paymentDate: ?string, invoiceUid: ?string}  $payload
     * @return array{error: bool, message: string, data: array{type: string, download_url: string}}
     */
    public function getInvoiceDownloadUrlBasedOnType(string $type, array $payload): array
    {
        try {
            $allowedTypes = ['general', 'collection', 'proof_of_payment', 'history'];
            if (! in_array($type, $allowedTypes, true)) {
                return errorResponse(__('notification.invalidInvoiceType'));
            }

            if (empty($payload['projectDealUid'])) {
                return errorResponse(__('notification.dataNotFound'));
            }

            $projectDealId = Crypt::decryptString($payload['projectDealUid']);
            $projectDeal = $this->projectDealRepo->show(
                uid: $projectDealId,
                select: 'id',
                relation: [
                    'mainInvoice:id,project_deal_id',
                ]
            );

            if (! $projectDeal || ! $projectDeal->mainInvoice) {
                return errorResponse(__('notification.dataNotFound'));
            }

            if (in_array($type, ['collection', 'proof_of_payment'], true)) {
                if (empty($payload['invoiceUid']) || ! $projectDeal->getInvoice(invoiceUid: $payload['invoiceUid'])) {
                    return errorResponse(__('notification.dataNotFound'));
                }
            }

            $query = collect([
                'projectDealUid' => $payload['projectDealUid'],
                'amount' => $payload['amount'] ?? null,
                'paymentDate' => $payload['paymentDate'] ?? null,
                'invoiceUid' => $payload['invoiceUid'] ?? null,
            ])->filter(fn($value) => ! is_null($value))->toArray();

            $url = route('invoice.download.type', array_merge(['type' => $type], $query));

            return generalResponse(
                message: 'Success',
                data: [
                    'type' => $type,
                    'download_url' => $url,
                ]
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Here invoice will only have amount that need to be paid, no remaining payment, no total invoice amount.
     *
     * @param  array  $payload  Will have these following structure
     *                          - string $amount
     *                          - string $projectDealUid
     *                          - string $paymentDate
     *                          - bool $isDownPayment
     */
    public function downloadCollectionInvoice(array $payload): Response
    {
        // here we only need to get raw_data column from invoice table by request / query from project_deals table
        $projectDealId = Crypt::decryptString($payload['projectDealUid']);
        $projectDeal = $this->projectDealRepo->show(
            uid: $projectDealId,
            select: 'id,customer_id,identifier_number,led_detail,country_id,state_id,city_id,name,venue,project_date,is_fully_paid',
            relation: [
                'mainInvoice:id,parent_number,number,sequence,raw_data,project_deal_id',
            ]
        );

        $currentInvoice = $projectDeal->getInvoice(invoiceUid: $payload['invoiceUid']);

        $amount = $payload['amount'] ?? 0;

        $rawData = $projectDeal->mainInvoice->raw_data;
        $invoiceNumber = $projectDeal->mainInvoice->number;

        $rawData['transactions'] = [];
        $rawData['remainingPayment'] = $rawData['fixPrice'];

        // insert quotation note
        $rawData['description'] = $projectDeal->finalQuotation->description;

        // replace '\' or '/' to avoid error in the file name
        $invoiceNumber = str_replace(['/', '\/'], ' ', $invoiceNumber);

        if (empty($rawData['invoiceNumber'])) {
            $rawData['invoiceNumber'] = $invoiceNumber;
        }

        $rawData['payment'] = 'Rp' . number_format(num: $amount, decimal_separator: ',');

        // override date
        $rawData['paymentDate'] = date('d F Y', strtotime($payload['paymentDate']));
        $rawData['paymentDue'] = date('d F Y', strtotime($payload['paymentDate'] . ' +7 days'));

        // define down payment status
        $rawData['isDownPayment'] = $currentInvoice->is_down_payment;

        $pdf = Pdf::loadView('invoices.collectionInvoice', $rawData)
            ->setPaper('A4')
            ->setOption([
                'isPhpEnabled' => true,
                'isHtml5ParserEnabled' => true,
                'debugPng' => false,
                'debugLayout' => false,
                'debugCss' => false,
            ]);

        $filename = "Inv {$invoiceNumber} - {$projectDeal->mainInvoice->projectDeal->customer->name} - {$projectDeal->mainInvoice->projectDeal->project_date}.pdf";

        activity()->performedOn($projectDeal)
            ->useLog('Collection Invoice Downloaded')
            ->log('Collection invoice has been downloaded');

        return $pdf->download(filename: $filename);
    }

    /**
     * Here invoice will only have amount that need to be paid, with 0 remaining payment, no total invoice amount.
     *
     * @param  array  $payload  Will have these following structure
     *                          - string $projectDealUid
     *                          - string $invoiceUid
     */
    public function downloadProofOfPaymentInvoice(array $payload): Response
    {
        // here we only need to get raw_data column from invoice table by request / query from project_deals table
        $projectDealId = Crypt::decryptString($payload['projectDealUid']);
        $projectDeal = $this->projectDealRepo->show(
            uid: $projectDealId,
            select: 'id,customer_id,identifier_number,led_detail,country_id,state_id,city_id,name,venue,project_date,is_fully_paid',
            relation: [
                'mainInvoice:id,parent_number,number,sequence,raw_data,project_deal_id',
            ]
        );

        $currentInvoice = $projectDeal->getInvoice(invoiceUid: $payload['invoiceUid']);

        $rawData = $currentInvoice->raw_data;

        $invoiceNumber = $currentInvoice->parent_number;

        $rawData['transactions'] = [];
        $rawData['remainingPayment'] = $rawData['fixPrice'];

        // insert quotation note
        $rawData['description'] = $projectDeal->finalQuotation->description;

        // replace '\' or '/' to avoid error in the file name
        $invoiceNumber = str_replace(['/', '\/'], ' ', $invoiceNumber);

        if (empty($rawData['invoiceNumber'])) {
            $rawData['invoiceNumber'] = $invoiceNumber;
        }

        // set payment date, payment due and invoice date
        $rawData['currentInvoice'] = $currentInvoice;
        // set the real payment date
        $rawData['invoiceDate'] = date('d F Y', strtotime($currentInvoice->payment_date));
        $rawData['paymentDue'] = date('d F Y', strtotime($currentInvoice->payment_date . ' +7 days'));
        $rawData['paymentDate'] = date('d F Y', strtotime($currentInvoice->transaction->transaction_date));

        $rawData['payment'] = 'Rp' . number_format(num: $currentInvoice->paid_amount, decimal_separator: ',');

        $pdf = Pdf::loadView('invoices.proofOfPaymentInvoice', $rawData)
            ->setPaper('A4')
            ->setOption([
                'isPhpEnabled' => true,
                'isHtml5ParserEnabled' => true,
                'debugPng' => false,
                'debugLayout' => false,
                'debugCss' => false,
            ]);

        $filename = "Inv {$invoiceNumber} - {$projectDeal->mainInvoice->projectDeal->customer->name} - {$projectDeal->mainInvoice->projectDeal->project_date}.pdf";

        activity()->performedOn($projectDeal)
            ->useLog('Proof of Payment Downloaded')
            ->log('Proof of payment has been downloaded');

        return $pdf->download(filename: $filename);
    }

    /**
     * Here we get transactions history based on project_deals table
     *
     * @param  array  $payload  Will have these following structure
     *                          - string $projectDealUid
     */
    public function downloadHistoryInvoice(array $payload)
    {
        // here we only need to get raw_data column from invoice table by request / query from project_deals table
        $projectDealId = Crypt::decryptString($payload['projectDealUid']);
        $projectDeal = $this->projectDealRepo->show(
            uid: $projectDealId,
            select: 'id,customer_id,identifier_number,led_detail,country_id,state_id,city_id,name,venue,project_date,is_fully_paid',
            relation: [
                'finalQuotation',
                'transactions',
            ]
        );

        $rawData = $projectDeal->mainInvoice->raw_data;
        $invoiceNumber = $projectDeal->mainInvoice->number;

        $rawData['transactions'] = $projectDeal->transactions->map(function ($transaction) {
            return [
                'transaction_date' => date('d F Y', strtotime($transaction->transaction_date)),
                'payment' => 'Rp' . number_format(num: $transaction->payment_amount, decimal_separator: ','),
            ];
        })->toArray();

        $rawData['remainingPayment'] = $rawData['fixPrice'];

        // insert quotation note
        $rawData['description'] = $projectDeal->finalQuotation->description;

        // replace '\' or '/' to avoid error in the file name
        $invoiceNumber = str_replace(['/', '\/'], ' ', $invoiceNumber);

        if (empty($rawData['invoiceNumber'])) {
            $rawData['invoiceNumber'] = $invoiceNumber;
        }

        $rawData['remainingPaymentAmount'] = $projectDeal->getRemainingPayment(formatPrice: true);

        // define invoiceDate and payment due, payment due is the same with project deal date
        $rawData['invoiceDate'] = date('d F Y', strtotime($projectDeal->project_date));
        $rawData['paymentDue'] = date('d F Y', strtotime($projectDeal->project_date));

        // define fix price, amount is take from finalQuotation relation
        $rawData['fixPrice'] = 'Rp' . number_format(num: $projectDeal->finalQuotation->fix_price, decimal_separator: ',');

        $pdf = Pdf::loadView('invoices.historyInvoice', $rawData)
            ->setPaper('A4')
            ->setOption([
                'isPhpEnabled' => true,
                'isHtml5ParserEnabled' => true,
                'debugPng' => false,
                'debugLayout' => false,
                'debugCss' => false,
            ]);

        $filename = "Inv {$invoiceNumber} - {$projectDeal->mainInvoice->projectDeal->customer->name} - {$projectDeal->mainInvoice->projectDeal->project_date}.pdf";

        activity()->performedOn($projectDeal)
            ->useLog('History Invoice Downloaded')
            ->log('History invoice has been downloaded');

        return $pdf->download(filename: $filename);
    }

    /**
     * Here we'll export project deals summary based on user selection
     *
     * @param  array  $payload  With these following structure:
     *                          - string $date_range
     *                          - array $marketings
     *                          - array $status
     *                          - array $price
     */
    public function exportFinanceData(array $payload): array
    {
        try {
            $user = Auth::user();

            $path = 'finance/report/';
            $filename = 'finance_report_' . now() . '.xlsx';
            $filepath = $path . $filename;
            $downloadPath = URL::signedRoute(
                name: 'finance.download.export.financeReport',
                parameters: [
                    'fp' => $filepath,
                ],
                expiration: now()->addHours(5)
            );

            (new SummaryFinanceExport(payload: $payload, userId: $user->id, filepath: $downloadPath))->queue($filepath, 'public');

            $data = $this->generalService->getFinanceExportData(payload: $payload);

            return generalResponse(
                message: "Your data is being processed. You'll rerceive a notification when the process is complete. You can check your inbox periodically to see the results",
                data: [
                    'report' => $data,
                ]
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    public function getInvoiceDownloadAsByte(string $encryptedUid)
    {
        try {
            $projectDealUid = Crypt::decryptString($encryptedUid);

            $deal = $this->projectDealRepo->show(
                uid: $projectDealUid,
                select: 'id,name',
                relation: [
                    'mainInvoice'
                ]
            );

            if (! $deal) {
                throw new DataNotFound("Project deal not found");
            }

            if (! $deal->mainInvoice) {
                throw new InvoiceNotFound();
            }

            $invoice = $this->downloadInvoice(
                isSaveLocally: true,
                invoiceUid: $deal->mainInvoice->uid
            );

            return generalResponse(
                message: "Success",
                data: [
                    'invoice' => $invoice,
                    'project_name' => $deal->name
                ]
            );
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }
}
