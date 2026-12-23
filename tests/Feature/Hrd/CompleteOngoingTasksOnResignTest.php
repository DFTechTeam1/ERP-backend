<?php

use App\Actions\PartialTaskPermissionCheck;
use App\Actions\Project\DetailCache;
use App\Enums\Production\TaskPicStatus;
use App\Enums\Production\TaskStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Modules\Hrd\Actions\CompleteOngoingTasksOnResign;
use Modules\Hrd\Models\Employee;
use Modules\Production\Models\Project;
use Modules\Production\Models\ProjectBoard;
use Modules\Production\Models\ProjectPersonInCharge;
use Modules\Production\Models\ProjectTask;
use Modules\Production\Models\ProjectTaskPic;
use Modules\Production\Models\ProjectTaskPicApprovalstate;
use Modules\Production\Models\ProjectTaskPicWorkstate;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseHas;

/**
 * CompleteOngoingTasksOnResign completes every OnProgress task the employee is a PIC of, via the
 * normal MarkAsComplete pipeline (quietly), and records "completed on resignation" on each task log.
 * The flow-specific pipeline runs for real; only the heavy output collaborators are stubbed.
 */
beforeEach(function () {
    Queue::fake();

    $this->mock(DetailCache::class, function ($mock) {
        $mock->shouldReceive('handle')->andReturn(['full_detail' => 'stub']);
    });
    $this->mock(PartialTaskPermissionCheck::class, function ($mock) {
        $mock->shouldReceive('handle')->andReturnUsing(fn ($taskDetail, $telegramEmployee = null) => $taskDetail);
    });

    $actor = Employee::factory()->withUser()->create();
    actingAs(User::where('employee_id', $actor->id)->firstOrFail());
});

/** Build an OnProgress task with $worker as its current PIC, ready for MarkAsComplete. */
function cotrOngoingTask(Employee $worker): ProjectTask
{
    $project = Project::factory()->withBoards()->create();
    $pm = Employee::factory()->create();
    ProjectPersonInCharge::create(['project_id' => $project->id, 'pic_id' => $pm->id]);
    $sourceBoardId = (int) ProjectBoard::where('project_id', $project->id)->get()->first()->id;

    $task = ProjectTask::factory()->create([
        'project_id' => $project->id,
        'project_board_id' => $sourceBoardId,
        'status' => TaskStatus::OnProgress->value,
        'current_pics' => json_encode([$worker->id]),
        'current_board' => null,
        'end_date' => '2026-10-01 10:00:00',
        'exclude_from_point_calculation' => false,
    ]);
    ProjectTaskPic::create([
        'project_task_id' => $task->id,
        'employee_id' => $worker->id,
        'status' => TaskPicStatus::Approved->value,
        'assigned_at' => Carbon::now(),
        'approved_at' => Carbon::now(),
    ]);
    $workState = ProjectTaskPicWorkstate::create([
        'task_id' => $task->id,
        'employee_id' => $worker->id,
        'started_at' => Carbon::now(),
        'first_finish_at' => null,
        'complete_at' => null,
    ]);
    ProjectTaskPicApprovalstate::create([
        'task_id' => $task->id,
        'pic_id' => $pm->id,
        'project_id' => $project->id,
        'work_state_id' => $workState->id,
        'started_at' => Carbon::now(),
        'approved_at' => null,
    ]);

    return $task;
}

it('completes the employee ongoing tasks and records why', function () {
    $worker = Employee::factory()->create();
    $taskA = cotrOngoingTask($worker);
    $taskB = cotrOngoingTask($worker);

    $summary = CompleteOngoingTasksOnResign::run($worker->id, 'Zola');

    expect($summary['completed_count'])->toBe(2)
        ->and($summary['task_uids'])->toContain($taskA->uid, $taskB->uid);

    foreach ([$taskA, $taskB] as $task) {
        assertDatabaseHas('project_tasks', [
            'id' => $task->id,
            'status' => TaskStatus::Completed->value,
            'is_pool_task' => true,
        ]);
        assertDatabaseHas('project_task_logs', [
            'project_task_id' => $task->id,
            'type' => 'completeOnResign',
        ]);
    }
});

it('ignores non-OnProgress tasks and other employees tasks', function () {
    $worker = Employee::factory()->create();
    $other = Employee::factory()->create();

    $ongoing = cotrOngoingTask($worker);

    // Worker's already-completed task (not OnProgress) must be left alone.
    $completed = ProjectTask::factory()->create(['status' => TaskStatus::Completed->value]);
    ProjectTaskPic::create([
        'project_task_id' => $completed->id,
        'employee_id' => $worker->id,
        'status' => TaskPicStatus::Approved->value,
    ]);

    // Another employee's OnProgress task must be left alone.
    $otherTask = cotrOngoingTask($other);

    $summary = CompleteOngoingTasksOnResign::run($worker->id, 'Zola');

    expect($summary['completed_count'])->toBe(1)
        ->and($summary['task_uids'])->toBe([$ongoing->uid]);

    assertDatabaseHas('project_tasks', ['id' => $completed->id, 'status' => TaskStatus::Completed->value]);
    assertDatabaseHas('project_tasks', ['id' => $otherTask->id, 'status' => TaskStatus::OnProgress->value]);
});

it('returns an empty summary when the employee has no ongoing tasks', function () {
    $worker = Employee::factory()->create();

    $summary = CompleteOngoingTasksOnResign::run($worker->id, 'Zola');

    expect($summary['completed_count'])->toBe(0)
        ->and($summary['task_uids'])->toBe([]);
});
