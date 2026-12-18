<?php

namespace Tests\Feature;

use App\Models\CustomerRequest;
use App\Models\Service;
use App\Models\StatusHistory;
use App\Models\User;
use App\Models\WorkScopeItem;
use App\Services\RequestChecklistInitializer;
use App\Services\RequestWorkflowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class RequestWorkflowServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_workflow_submission_generates_unique_reference_numbers(): void
    {
        $service = $this->createService();
        $workflow = app(RequestWorkflowService::class);

        $first = $workflow->submit([
            'service_id' => $service->id,
            'name' => 'First Customer',
            'mobile' => '9999999999',
        ], []);
        $second = $workflow->submit([
            'service_id' => $service->id,
            'name' => 'Second Customer',
            'mobile' => '8888888888',
        ], []);

        $this->assertNotSame($first->reference_no, $second->reference_no);
        $this->assertSame(CustomerRequest::CURRENT_CASE_PLANNING_VERSION, $first->case_planning_version);
        $this->assertTrue($first->usesChecklistWorkflow());
    }

    public function test_service_acceptance_snapshots_configured_default_work_scopes(): void
    {
        $service = $this->createService();
        $scope = WorkScopeItem::query()->create(['name_en' => 'Drafting', 'name_gu' => 'Drafting', 'normalized_name' => 'drafting', 'is_active' => true]);
        $service->defaultWorkScopes()->attach($scope->id, ['is_default' => true, 'display_order' => 3]);
        $retired = WorkScopeItem::query()->create(['name_en' => 'Stamp Duty Calculation', 'name_gu' => 'Test', 'normalized_name' => 'stamp duty calculation', 'is_active' => true]);
        $service->defaultWorkScopes()->attach($retired->id, ['is_default' => true, 'display_order' => 4]);
        $request = app(RequestWorkflowService::class)->submit(['service_id' => $service->id, 'name' => 'Customer', 'mobile' => '9999999999'], []);
        $selected = $request->requestServices()->firstOrFail();
        $admin = User::factory()->create();

        app(RequestWorkflowService::class)->decideService($request, $selected, ['decision' => 'approved'], $admin);

        $this->assertDatabaseHas('work_scope_items', ['id' => $retired->id]);
        $this->assertDatabaseMissing('request_service_work_scopes', ['work_scope_item_id' => $retired->id]);
        $this->actingAs($admin)->get(route('admin.requests.show', $request))->assertOk()->assertDontSee('Stamp Duty Calculation');
        $this->patch(route('admin.requests.case-planning.save', $request), ['services' => [
            $selected->id => ['decision' => 'approved', 'work_scope_ids' => [$retired->id]],
        ]])->assertSessionHasErrors('work_scopes');
        $this->assertDatabaseHas('request_service_work_scopes', [
            'request_service_id' => $selected->id,
            'work_scope_item_id' => $scope->id,
            'name_en_snapshot' => 'Drafting',
            'status' => 'pending',
            'display_order' => 3,
            'selected_by' => $admin->id,
        ]);
    }

    public function test_approval_blocks_current_workflow_without_initialized_checklist(): void
    {
        $service = $this->createService();
        $request = app(RequestWorkflowService::class)->submit(['service_id' => $service->id, 'name' => 'Customer', 'mobile' => '9999999999'], []);
        $selected = $request->requestServices()->firstOrFail();
        $admin = User::factory()->create();
        app(RequestWorkflowService::class)->decideService($request, $selected, ['decision' => 'approved'], $admin);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Select a work item for each accepted base service.');
        app(RequestWorkflowService::class)->approve($request, false, $admin);
    }

    public function test_repair_only_converts_editable_unpaid_post_cutoff_request(): void
    {
        $admin = User::factory()->create();
        $eligible = $this->createRequest('received');
        $eligible->forceFill(['created_at' => '2026-08-03 10:00:00'])->save();
        $historical = $this->createRequest('received', ['reference_no' => 'SC/2026/HISTORICAL']);
        $historical->forceFill(['created_at' => '2026-08-01 10:00:00'])->save();

        app(RequestChecklistInitializer::class)->repairEligible($eligible, $admin);

        $this->assertSame(CustomerRequest::CURRENT_CASE_PLANNING_VERSION, $eligible->fresh()->case_planning_version);
        $this->assertSame(0, $historical->fresh()->case_planning_version);
        $this->assertDatabaseHas('request_case_action_histories', ['request_id' => $eligible->id, 'action' => 'checklist_initialized']);
    }

    public function test_repair_refuses_paid_or_historical_requests(): void
    {
        $admin = User::factory()->create();
        $paid = $this->createRequest('payment_received', ['amount_paid' => 100]);
        $paid->forceFill(['created_at' => '2026-08-03 10:00:00'])->save();
        $historical = $this->createRequest('received', ['reference_no' => 'SC/2026/HISTORICAL']);
        $historical->forceFill(['created_at' => '2026-08-01 10:00:00'])->save();

        foreach ([$paid, $historical] as $request) {
            try {
                app(RequestChecklistInitializer::class)->repairEligible($request, $admin);
                $this->fail('Expected unsafe checklist repair to be rejected.');
            } catch (ValidationException) {
                $this->assertSame(0, $request->fresh()->case_planning_version);
            }
        }
    }

    public function test_permitted_transition_creates_status_history(): void
    {
        $request = $this->createRequest('received');

        app(RequestWorkflowService::class)->transition($request, [
            'status' => 'under_review',
            'remarks' => 'Review started.',
            'is_visible_to_customer' => true,
        ], User::factory()->create());

        $this->assertSame('under_review', $request->fresh()->status);
        $this->assertDatabaseHas('request_status_histories', [
            'request_id' => $request->id,
            'from_status' => 'received',
            'to_status' => 'under_review',
        ]);
    }

    public function test_approval_preserves_an_existing_file_number(): void
    {
        $request = $this->createRequest('under_review', ['file_number' => 'SC/2025/F000099']);
        $request->requestServices()->create(['service_id' => $request->service_id, 'status' => 'approved', 'decided_at' => now()]);
        app(RequestWorkflowService::class)->approve($request, true, User::factory()->create());
        $this->assertSame('SC/2025/F000099', $request->fresh()->file_number);
    }

    public function test_forbidden_transition_does_not_change_the_request_or_create_history(): void
    {
        $request = $this->createRequest('received');

        try {
            app(RequestWorkflowService::class)->transition($request, [
                'status' => 'completed',
                'is_visible_to_customer' => false,
            ], User::factory()->create());
            $this->fail('Expected a validation exception.');
        } catch (ValidationException) {
            // Expected: received cannot transition directly to completed.
        }

        $this->assertSame('received', $request->fresh()->status);
        $this->assertDatabaseCount('request_status_histories', 0);
    }

    public function test_payment_confirmation_preserves_financial_history(): void
    {
        $request = $this->createRequest('payment_pending', ['payment_status' => 'pending', 'file_number' => 'SC/2026/F000001', 'request_origin' => 'offline']);
        $this->createFrozenBilling($request, 250);

        app(RequestWorkflowService::class)->confirmPayment($request, User::factory()->create());

        $this->assertSame('awaiting_staff_assignment', $request->fresh()->status);
        $this->assertFalse($request->payments()->exists());
        $this->assertNotNull($request->fresh()->payment_received_at);
        $this->assertSame('250.00', $request->fresh()->billing->grand_total);
        $this->assertDatabaseHas('request_status_histories', [
            'request_id' => $request->id,
            'to_status' => 'payment_received',
        ]);
    }

    public function test_payment_confirmation_rolls_back_when_history_creation_fails(): void
    {
        $request = $this->createRequest('payment_pending', ['payment_status' => 'pending', 'file_number' => 'SC/2026/F000001', 'request_origin' => 'offline']);
        $this->createFrozenBilling($request, 250);

        StatusHistory::creating(function (): void {
            throw new RuntimeException('Unable to create status history.');
        });

        try {
            app(RequestWorkflowService::class)->confirmPayment($request, User::factory()->create());
            $this->fail('Expected status history creation to fail.');
        } catch (RuntimeException) {
            // Expected: the transaction must roll back every database write.
        }

        $this->assertSame('payment_pending', $request->fresh()->status);
        $this->assertNull($request->fresh()->payment_received_at);
        $this->assertNull($request->fresh()->payment_received_by);
        $this->assertDatabaseCount('request_payments', 0);
        $this->assertDatabaseCount('request_status_histories', 0);
    }

    public function test_legacy_primary_service_without_a_child_row_still_requires_an_explicit_decision(): void
    {
        $case = $this->createRequest('under_review', ['file_number' => 'SC/2024/F000013', 'payment_status' => 'not_required']);
        $this->actingAs(User::factory()->create())->get(route('admin.requests.show', $case))
            ->assertOk()->assertSee('Payment Required');
        $this->patch(route('admin.requests.approve', $case))->assertSessionHasErrors('payment_required');
        $this->patch(route('admin.requests.approve', $case), ['payment_required' => 0])->assertSessionHasNoErrors();
        $case->refresh();
        $this->assertSame('SC/2024/F000013', $case->file_number);
        $this->assertSame('awaiting_staff_assignment', $case->status);
        $this->assertFalse($case->payment_required);
        $this->assertFalse($case->requestServices()->exists());
        $this->assertNull($case->billing);
    }

    public function test_legacy_frozen_review_accepts_confirmation_without_rewriting_the_snapshot(): void
    {
        $case = $this->createRequest('under_review', ['payment_status' => 'pending', 'file_number' => 'SC/2024/F000014']);
        $this->createFrozenBilling($case, 250);
        $snapshot = $case->billing->getRawOriginal();
        $this->assertFalse($case->canPlan());
        $this->assertFalse($case->canProceed());
        $this->actingAs(User::factory()->create())->patch(route('admin.requests.payment-received', $case))->assertSessionHasNoErrors();
        $case->refresh();
        $this->assertSame('SC/2024/F000014', $case->file_number);
        $this->assertSame('received', $case->paymentState());
        $this->assertSame('awaiting_staff_assignment', $case->status);
        $this->assertNotNull($case->case_approved_at);
        $this->assertSame($snapshot, $case->billing->getRawOriginal());
        $this->assertFalse($case->payments()->exists());
        $this->assertSame(['approved', 'payment_pending', 'payment_received', 'awaiting_staff_assignment'],
            $case->statusHistory()->reorder('id')->pluck('to_status')->all());
    }

    private function createService(): Service
    {
        $suffix = fake()->unique()->numerify('######');

        return Service::query()->create([
            'name_en' => 'Sale Deed '.$suffix,
            'name_gu' => 'Sale Deed Gujarati '.$suffix,
            'slug' => 'sale-deed-'.$suffix,
            'sort_order' => 1,
            'is_active' => true,
        ]);
    }

    private function createFrozenBilling(CustomerRequest $request, float $total): void
    {
        $request->billing()->create([
            'total_original_professional_fee' => $total,
            'discount_type' => 'none',
            'discount_value' => 0,
            'discount_amount' => 0,
            'net_professional_fee' => $total,
            'gst_rate' => 0,
            'gst_amount' => 0,
            'government_charges_total' => 0,
            'grand_total' => $total,
            'pricing_locked_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createRequest(string $status, array $attributes = []): CustomerRequest
    {
        return CustomerRequest::query()->create([
            'reference_no' => 'SC/2026/000001',
            'service_id' => $this->createService()->id,
            'name' => 'Customer',
            'mobile' => '9999999999',
            'status' => $status,
            ...$attributes,
        ]);
    }
}
