<?php

namespace Modules\Production\Services;

use App\Data\Production\Lead\CancelLeadData;
use App\Data\Production\Lead\UpdateLeadColumnData;
use App\Enums\Production\ProjectLeadStatus;
use App\Exceptions\DataNotFound;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Company\Jobs\SlackNotificationJob;
use Modules\Production\Exceptions\ProjectLeadAlreadyCancel;
use Modules\Production\Exceptions\ProjectLeadAlreadyHaveRelation;
use Modules\Production\Exceptions\ProjectLeadHaveBeenPast;
use Modules\Production\Models\ProjectLead;
use Modules\Production\Repository\ProjectLeadRepository;

class ProjectLeadService
{
    public function __construct(
        private readonly ProjectLeadRepository $projectLeadRepo
    ) {}

    /**
     * Cancel project lead data, then reset the PIC queue
     *
     * @param CancelLeadData $payload
     * @param string $projectLeadUid
     * @return array
     */
    public function cancel(CancelLeadData $payload, string $projectLeadUid): array
    {
        try {
            $lead = $this->projectLeadRepo->show(
                uid: $projectLeadUid,
                select: 'id,name,project_date,project_deal_id,status',
                relation: [
                    'projectDeal:id'
                ]
            );

            if ($lead->status == ProjectLeadStatus::CANCELLED) {
                throw new ProjectLeadAlreadyCancel();
            }

            if (! $lead) {
                throw new DataNotFound(__('notification.projectLeadNotFound'));
            }

            if ($lead->projectLead) {
                throw new ProjectLeadAlreadyHaveRelation();
            }

            if (Carbon::parse($lead->project_date)->timezone(config('app.timezone'))->isPast()) {
                throw new ProjectLeadHaveBeenPast();
            }

            $this->projectLeadRepo->update(
                data: [
                    'status' => ProjectLeadStatus::CANCELLED,
                    'cancel_reason' => $payload->reason,
                    'cancel_at' => now(),
                    'cancel_by' => Auth::id(),
                    'skip_check' => 1
                ],
                id: $projectLeadUid
            );

            $queue = Http::withToken(request()->bearerToken())
                ->get(config('app.python_endpoint') . "/pic-assignment/queue/{$projectLeadUid}");

            $this->cancelNotify($queue, $lead, null);

            return generalResponse(message: __('notification.projectLeadHasBeenCanclled'));
        } catch (\Throwable $th) {
            $this->cancelNotify(
                null,
                null,
                errorMessage($th)
            );
            return errorResponse($th);
        }
    }

    /**
     * Update a single cell/column of a project lead row.
     *
     * Ported from the Node ProjectLeadService.updateColumn. The lead row is locked for the
     * duration of the transaction, the field mapped from `column` is updated (or, when `isColor`
     * is true, the value is merged into the `cell_options` JSON under `column`), and the change is
     * committed. A classification or location change then re-runs PIC assignment as a non-blocking
     * side-effect AFTER commit, because that downstream call touches the same lead row.
     *
     * @param UpdateLeadColumnData $payload
     * @param string $projectLeadUid
     * @return array
     */
    public function store(UpdateLeadColumnData $payload, string $projectLeadUid): array
    {
        try {
            DB::transaction(function () use ($payload, $projectLeadUid) {
                $lead = $this->projectLeadRepo->show(
                    uid: $projectLeadUid,
                    select: 'id,name,project_class_id,uid,cell_options,event_type,venue,project_date,note',
                    lockForUpdate: true,
                    relation: [
                        'projectClass:id,name'
                    ]
                );

                if (! $lead) {
                    throw new DataNotFound(__('notification.projectLeadNotFound'));
                }

                $oldData = [];

                $updateData = $this->buildColumnUpdate($payload, $lead, $oldData);

                if (! empty($updateData)) {
                    $this->projectLeadRepo->update(data: $updateData, id: $projectLeadUid, triggeredEvent: true);

                    // write log here
                    activity()
                        ->causedBy(Auth::user())
                        ->performedOn($lead)
                        ->withProperties($oldData)
                        ->log('Column event type has been changed');
                }
            });

            // Downstream side-effect AFTER commit: a classification or location change re-runs PIC
            // assignment. It calls back into services that update the same lead, so it must run only
            // after commit, and a failure here must never fail the (already committed) column update.
            if (($payload->column === 'classification' && ! $payload->isColor) || $payload->column === 'location') {
                try {
                    $this->callPicAssignmentService($projectLeadUid);
                } catch (\Throwable $th) {
                    Log::error('Failed to run PIC assignment after column update', [
                        'project_lead_uid' => $projectLeadUid,
                        'error' => $th->getMessage(),
                    ]);
                }
            }

            return generalResponse(message: __('notification.projectLeadColumnUpdated'));
        } catch (\Throwable $th) {
            return errorResponse($th);
        }
    }

    /**
     * Map the incoming column payload onto the project lead's updatable fields.
     *
     * Mirrors the Node mapping exactly: only `classification` is skipped when `isColor` is set (or
     * when `newValue` is empty), every other column maps straight to its field, and `isColor`
     * additionally merges the value into the `cell_options` JSON keyed by `column`.
     *
     * @param UpdateLeadColumnData $payload
     * @param ProjectLead $lead
     * @return array
     */
    protected function buildColumnUpdate(UpdateLeadColumnData $payload, ProjectLead $lead, &$oldData = []): array
    {
        $updateData = [];

        if ($payload->column === 'classification' && ! $payload->isColor) {
            // Node leaves projectClassId undefined (no change) when newValue is empty.
            if ($payload->newValue) {
                $updateData['project_class_id'] = (int) $payload->newValue;
                $oldData['Project Class'] = $lead->projectClass->name;
            }
        }

        if ($payload->column === 'eventType') {
            $updateData['event_type'] = $payload->newValue;
            $oldData['Event Type'] = $lead->event_type->value;
        }

        if ($payload->column === 'location') {
            $updateData['venue'] = $payload->newValue;
            $oldData['Location'] = $lead->venue;
        }

        if ($payload->column === 'collab') {
            $updateData['collaboration'] = $payload->newValue;
            $oldData['Collaboration'] = $lead->collaboration;
        }

        if ($payload->column === 'date') {
            $updateData['project_date'] = $payload->newValue;
            $oldData['Project Date'] = Carbon::parse($lead->project_date)->format('d F Y');
        }

        if ($payload->column === 'eventName') {
            $updateData['name'] = $payload->newValue;
            $oldData['Name'] = $lead->name;
        }

        if ($payload->column === 'note') {
            $updateData['note'] = $payload->newValue;
            $oldData['Note'] = $lead->note;
        }

        if ($payload->isColor) {
            $currentCellOptions = $lead->cell_options ? json_decode($lead->cell_options, true) : [];
            if (! is_array($currentCellOptions)) {
                $currentCellOptions = [];
            }
            $currentCellOptions[$payload->column] = $payload->newValue;
            $updateData['cell_options'] = json_encode($currentCellOptions);
        }

        return $updateData;
    }

    /**
     * Re-run PIC assignment for a project lead via the Python microservice.
     *
     * @param string $projectLeadUid
     * @return void
     */
    protected function callPicAssignmentService(string $projectLeadUid): void
    {
        Http::withToken(request()->bearerToken())
            ->get(config('app.python_endpoint') . "/pic-assignment/queue/{$projectLeadUid}")
            ->throw();
    }

    /**
     * Notify cancel project action
     *
     * @param \Illuminate\Http\Client\Response|null $queueResponse
     * @param \Illuminate\Database\Eloquent\Collection|null $lead
     * @param string|null $errorMessage
     * @return void
     */
    protected function cancelNotify(
        \Illuminate\Http\Client\Response|null $queueResponse,
        \Illuminate\Database\Eloquent\Collection|ProjectLead|null $lead,
        string|null $errorMessage
    ): void {
        if ($lead) {
            $message = $queueResponse->ok() ? "Project lead {$lead->name} cancel & queue successfully." : "Cancel action for {$lead->name} failed";
            $title = $queueResponse->ok() ? "Lead cancel success" : 'Lead cancel failed';
        } else if (! $queueResponse && ! $lead) {
            $message = $errorMessage;
            $title = "Error while cancel project deal";
        } else {
            $message = "Error while cancel project deal";
            $title = "Error while cancel project deal";
        }

        SlackNotificationJob::dispatch(
            previewMessage: $title,
            message: $message,
            blockHeader: $title,
        );
    }
}
