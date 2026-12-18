<?php

namespace Tests\Feature\Admin;

use App\Models\CustomerRequest;
use App\Models\Service;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovalPaymentFinalizationTest extends TestCase
{
    use RefreshDatabase;

    public static function decisions(): array
    {
        return [
            'required' => [true, 'payment_pending', 'pending'],
            'not required' => [false, 'awaiting_staff_assignment', 'not_required'],
        ];
    }

    #[DataProvider('decisions')]
    public function test_decision_is_explicit_and_independent_of_stored_fees(bool $required, string $status, string $payment): void
    {
        [$request, $items] = $this->requestWithServices();
        $admin = User::factory()->create();
        $this->approveAll($admin, $request, $items);
        $url = route('admin.requests.approve', $request);
        $this->get(route('admin.requests.show', $request))->assertOk()->assertSee('Payment Required')
            ->assertDontSee('Professional Fee')->assertDontSee('GST Rate')->assertDontSee('Grand Total');
        $this->patch($url)->assertSessionHasErrors('payment_required');
        $this->patch($url, ['payment_required' => 'maybe'])->assertSessionHasErrors('payment_required');
        $this->assertNull($request->fresh()->file_number);
        $this->patch($url, ['payment_required' => (int) $required, ...$this->billingPayload()])->assertSessionHasNoErrors();
        $case = $request->fresh();
        $this->assertSame($request->reference_no, $case->reference_no);
        $this->assertMatchesRegularExpression('~^SC/\d{4}/F\d{6}$~', $case->file_number);
        $this->assertSame($admin->id, $case->case_approved_by);
        $this->assertNotNull($case->case_approved_at);
        $this->assertSame($required, $case->payment_required);
        $this->assertSame($status, $case->status);
        $this->assertSame($payment, $case->payment_status);
        $this->assertSame(! $required, $case->canProceed());
        $this->assertNull($case->billing);
        $this->assertSame('0.00', $case->amount_due);
        $this->assertSame('1000.00', $items[0]->fresh()->professional_fee);
        $this->assertSame('2000.00', $items[1]->fresh()->professional_fee);
        $this->patch($url, ['payment_required' => ! $required])->assertSessionHasErrors('payment_required');
        $this->assertSame($case->file_number, $case->fresh()->file_number);
        $this->assertSame($required, $case->fresh()->payment_required);
        $this->patch(route('admin.requests.services.decision', [$case, $items[0]]), ['decision' => 'rejected', 'decision_notes' => 'test'])->assertSessionHasErrors();
        $this->assertSame('approved', $items[0]->fresh()->status);
    }

    public function test_unresolved_services_and_generic_transitions_cannot_bypass_approval(): void
    {
        [$request, $items] = $this->requestWithServices();
        $admin = User::factory()->create();
        $this->approveAll($admin, $request, [$items[0]]);
        $this->patch(route('admin.requests.approve', $request), ['payment_required' => 0])->assertSessionHasErrors('services');
        $this->patch(route('admin.requests.transition', $request), ['status' => 'approved'])->assertSessionHasErrors('status');
        $this->assertNull($request->fresh()->file_number);
        $this->assertFalse($request->fresh()->canProceed());
    }

    public static function blockedTransitions(): array
    {
        return array_map(fn ($status) => [$status], ['approved', 'payment_received', 'awaiting_staff_assignment',
            'in_progress', 'draft_in_progress', 'ready_for_registration', 'completed', 'dispatched']);
    }

    #[DataProvider('blockedTransitions')]
    public function test_pending_cannot_be_cleared_using_the_generic_status_action(string $status): void
    {
        [$case, $items] = $this->requestWithServices();
        $admin = User::factory()->create();
        $this->approveAll($admin, $case, $items);
        $this->patch(route('admin.requests.approve', $case), ['payment_required' => 1])->assertSessionHasNoErrors();
        $this->patch(route('admin.requests.transition', $case), compact('status'))->assertSessionHasErrors('status');
        $this->assertSame('payment_pending', $case->fresh()->status);
        $this->assertNull($case->fresh()->payment_received_at);
        $this->assertFalse($case->fresh()->canProceed());
    }

    #[DataProvider('decisions')]
    public function test_assignment_and_confirmation_follow_the_admin_decision(bool $required, string $status, string $payment): void
    {
        [$case, $items] = $this->requestWithServices();
        $admin = User::factory()->create();
        $staff = User::factory()->create(['role' => 'staff']);
        $this->approveAll($admin, $case, $items);
        $this->patch(route('admin.requests.approve', $case), ['payment_required' => $required])->assertSessionHasNoErrors();
        $file = $case->fresh()->file_number;
        $assign = route('admin.requests.assignment.update', $case);
        $payload = ['assigned_user_id' => $staff->id];
        $confirm = route('admin.requests.payment-received', $case);
        if ($required) {
            $this->put($assign, $payload)->assertSessionHasErrors('assigned_user_id');
            $this->assertNull($case->fresh()->assigned_user_id);
            $this->get(route('admin.requests.show', $case))->assertSee('Mark Payment Received')
                ->assertDontSee('name="amount"', false)->assertDontSee('transaction_reference');
            $this->patch($confirm)->assertSessionHasNoErrors();
            $this->assertNotNull($case->fresh()->payment_received_at);
            $this->assertSame($admin->id, $case->fresh()->payment_received_by);
            $this->assertSame('received', $case->fresh()->payment_status);
        } else {
            $this->assertNull($case->fresh()->payment_received_by);
        }
        $this->patch($confirm)->assertSessionHasErrors('payment');
        $this->assertSame((int) $required, $case->statusHistory()->where('to_status', 'payment_received')->count());
        $this->assertSame('awaiting_staff_assignment', $case->fresh()->status);
        $this->assertSame($file, $case->fresh()->file_number);
        $this->assertFalse($case->payments()->exists());
        $this->assertFalse($case->paymentSubmission()->exists());
        $this->put($assign, $payload)->assertSessionHasNoErrors();
        $this->assertSame($staff->id, $case->fresh()->assigned_user_id);
    }

    public function test_staff_cannot_decide_or_confirm_payment(): void
    {
        [$case, $items] = $this->requestWithServices();
        $staff = User::factory()->create(['role' => 'staff']);
        $this->approveAll(User::factory()->create(), $case, $items);
        $case->update(['assigned_user_id' => $staff->id]);
        $this->actingAs($staff)->patch(route('admin.requests.approve', $case), ['payment_required' => false])->assertForbidden();
        $case->update(['status' => 'payment_pending', 'file_number' => 'SC/2026/F111111', 'payment_required' => true]);
        $this->patch(route('admin.requests.payment-received', $case))->assertForbidden();
        $this->assertNull($case->fresh()->payment_received_at);
    }

    public function test_no_fee_or_charge_route_can_modify_a_legacy_case(): void
    {
        [$case, $items] = $this->requestWithServices();
        $this->actingAs(User::factory()->create());
        foreach (['fee', 'services/'.$items[0]->id.'/fee', 'billing/finalize', 'billing/unlock'] as $path) {
            $this->patch('/admin/requests/'.$case->id.'/'.$path, $this->billingPayload())->assertNotFound();
        }
        $this->assertSame('1000.00', $items[0]->fresh()->professional_fee);
        $this->assertFalse($case->billing()->exists());
    }

    private function requestWithServices(): array
    {
        $first = $this->service('First Service', 1000);
        $second = $this->service('Second Service', 2000);
        $request = CustomerRequest::query()->create(['reference_no' => 'SC/2026/'.fake()->unique()->numerify('######'), 'service_id' => $first->id, 'name' => 'Approval Customer', 'mobile' => '9999999999', 'status' => 'under_review', 'payment_status' => 'not_required', 'amount_due' => 0, 'last_status_changed_at' => now()]);
        $items = collect([$first, $second])->map(fn ($service) => $request->requestServices()->create(['service_id' => $service->id, 'service_name_en_snapshot' => $service->name_en, 'professional_fee' => $service->service_fee, 'gst_rate' => $service->gst_rate, 'government_charges' => 0, 'status' => 'under_review']))->all();

        return [$request, $items];
    }

    private function approveAll(User $admin, CustomerRequest $request, array $items): void
    {
        foreach ($items as $item) {
            $this->actingAs($admin)->patch(route('admin.requests.services.decision', [$request, $item]), ['decision' => 'approved'])->assertSessionHasNoErrors();
        }
    }

    private function billingPayload(array $overrides = []): array
    {
        return array_replace(['discount_type' => 'percentage', 'discount_value' => 10, 'discount_reason' => 'regular_customer', 'internal_note' => null, 'gst_rate' => 18, 'government_charges' => [['name' => 'Stamp Duty', 'amount' => 200, 'note' => 'As applicable', 'display_order' => 0], ['name' => 'Registration Fee', 'amount' => 100, 'display_order' => 1]]], $overrides);
    }

    private function service(string $name, float $fee): Service
    {
        $suffix = fake()->unique()->numerify('######');

        return Service::query()->create(['name_en' => $name.' '.$suffix, 'name_gu' => $name.' '.$suffix, 'slug' => str($name)->slug().'-'.$suffix, 'service_fee' => $fee, 'gst_rate' => 18, 'estimated_days' => 5, 'is_active' => true]);
    }
}
