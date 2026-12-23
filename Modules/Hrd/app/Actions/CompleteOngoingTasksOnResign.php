<?php

namespace Modules\Hrd\Actions;

use App\Actions\Project\Task\MarkAsComplete;
use App\Enums\Production\TaskStatus;
use Lorisleiva\Actions\Concerns\AsAction;
use Modules\Production\Repository\ProjectTaskLogRepository;
use Modules\Production\Repository\ProjectTaskRepository;

/**
 * Complete every ongoing (OnProgress) production task the employee is a PIC of, as a shortcut
 * taken before they resign — otherwise those tasks block the resignation guard
 * (EmployeeService::mainResignLogic). Each task goes through the normal MarkAsComplete pipeline
 * (notifications suppressed for this bulk cleanup), and an extra "completed on resignation" record
 * is written to the task log so the audit trail shows WHY it was completed.
 *
 * Caller owns the DB transaction (e.g. EmployeeService::completeOngoingTasksBeforeResign).
 */
class CompleteOngoingTasksOnResign
{
    use AsAction;

    /**
     * @param  int  $employeeId  The resigning employee (project_task_pics.employee_id).
     * @param  string  $employeeName  Used only in the audit-log text.
     * @return array{completed_count: int, task_uids: array<int, string>}
     */
    public function handle(int $employeeId, string $employeeName): array
    {
        $taskRepo = app(ProjectTaskRepository::class);

        // Only OnProgress tasks the employee is a current PIC of — exactly what blocks resignation.
        $tasks = $taskRepo->list(
            select: 'id,uid,project_id,status',
            where: 'status = '.TaskStatus::OnProgress->value,
            relation: ['project:id,uid'],
            whereHas: [
                [
                    'relation' => 'pics',
                    'query' => "employee_id = {$employeeId}",
                ],
            ],
        );

        $completedUids = [];

        foreach ($tasks as $task) {
            // Reuse the full completion pipeline; keep it quiet for a bulk cleanup.
            MarkAsComplete::run(
                projectUid: $task->project->uid,
                taskUid: $task->uid,
                sendNotification: false,
            );

            $this->recordResignCompletion($task->id, $employeeName);

            $completedUids[] = $task->uid;
        }

        return [
            'completed_count' => count($completedUids),
            'task_uids' => $completedUids,
        ];
    }

    /**
     * Leave an explicit task-log entry stating the task was completed because the employee resigned.
     */
    protected function recordResignCompletion(int $taskId, string $employeeName): void
    {
        app(ProjectTaskLogRepository::class)->store([
            'project_task_id' => $taskId,
            'type' => 'completeOnResign',
            'text' => __('notification.taskAutoCompletedOnResign', ['name' => $employeeName]),
            'user_id' => auth()->id() ?? 0,
        ]);
    }
}
