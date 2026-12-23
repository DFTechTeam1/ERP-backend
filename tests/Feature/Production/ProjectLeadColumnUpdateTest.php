<?php

use App\Data\Production\Lead\UpdateLeadColumnData;
use Illuminate\Support\Facades\Http;
use Modules\Company\Models\ProjectClass;
use Modules\Production\Models\ProjectLead;
use Modules\Production\Services\ProjectLeadService;

use function Pest\Laravel\assertDatabaseHas;

/**
 * ProjectLeadService::store() — ported from the Node ProjectLeadService.updateColumn. It maps a
 * single {column, newValue, isColor} payload onto a project lead's fields (or merges a colour into
 * the cell_options JSON), then re-runs PIC assignment via the Python microservice ONLY for a
 * classification (non-colour) or location change, as a non-blocking post-commit side-effect.
 */
function leadColumnService(): ProjectLeadService
{
    return app(ProjectLeadService::class);
}

function leadColumnPayload(string $column, mixed $newValue, bool $isColor = false): UpdateLeadColumnData
{
    return new UpdateLeadColumnData(column: $column, newValue: $newValue, isColor: $isColor);
}

beforeEach(function () {
    Http::fake(); // intercept the PIC-assignment call; default 200
    config(['app.python_endpoint' => 'http://python.test']);
});

it('updates a mapped field and does not trigger PIC assignment for a plain column', function () {
    $lead = ProjectLead::factory()->create(['name' => 'Old Name']);

    $response = leadColumnService()->store(leadColumnPayload('eventName', 'New Event Name'), $lead->uid);

    expect($response['error'])->toBeFalse();
    assertDatabaseHas('project_leads', ['id' => $lead->id, 'name' => 'New Event Name']);
    Http::assertNothingSent();
});

it('updates the venue and triggers PIC assignment on a location change', function () {
    $lead = ProjectLead::factory()->create(['venue' => 'Old Venue']);

    $response = leadColumnService()->store(leadColumnPayload('location', 'Grand Ballroom'), $lead->uid);

    expect($response['error'])->toBeFalse();
    assertDatabaseHas('project_leads', ['id' => $lead->id, 'venue' => 'Grand Ballroom']);
    Http::assertSent(fn ($request) => str_contains($request->url(), "/pic-assignment/queue/{$lead->uid}"));
});

it('updates project_class_id and triggers PIC assignment on a classification change', function () {
    $lead = ProjectLead::factory()->create();
    $newClass = ProjectClass::factory()->create();

    $response = leadColumnService()->store(leadColumnPayload('classification', (string) $newClass->id), $lead->uid);

    expect($response['error'])->toBeFalse();
    assertDatabaseHas('project_leads', ['id' => $lead->id, 'project_class_id' => $newClass->id]);
    Http::assertSent(fn ($request) => str_contains($request->url(), "/pic-assignment/queue/{$lead->uid}"));
});

it('merges the colour into cell_options without touching the mapped field or PIC assignment', function () {
    $lead = ProjectLead::factory()->create([
        'project_class_id' => ($class = ProjectClass::factory()->create())->id,
        'cell_options' => json_encode(['note' => '#aaaaaa']),
    ]);

    // classification + isColor: the classification field is NOT changed (guarded by !isColor),
    // the colour is merged into cell_options, and PIC assignment does NOT run.
    $response = leadColumnService()->store(leadColumnPayload('classification', '#ff0000', isColor: true), $lead->uid);

    expect($response['error'])->toBeFalse();

    $lead->refresh();
    expect($lead->project_class_id)->toBe($class->id)
        ->and(json_decode($lead->cell_options, true))->toBe(['note' => '#aaaaaa', 'classification' => '#ff0000']);
    Http::assertNothingSent();
});

it('does not fail the update when PIC assignment errors (non-blocking)', function () {
    Http::fake(['*' => Http::response('boom', 500)]);
    $lead = ProjectLead::factory()->create(['venue' => 'Old Venue']);

    $response = leadColumnService()->store(leadColumnPayload('location', 'New Venue'), $lead->uid);

    // The column update still succeeds and persists even though the downstream PIC call failed.
    expect($response['error'])->toBeFalse();
    assertDatabaseHas('project_leads', ['id' => $lead->id, 'venue' => 'New Venue']);
});

it('returns an error when the project lead does not exist', function () {
    $response = leadColumnService()->store(leadColumnPayload('eventName', 'x'), 'non-existent-uid');

    expect($response['error'])->toBeTrue();
});
