<?php

namespace Tests\Feature\Admin;

use App\Models\CustomerRequest;
use App\Models\Service;
use App\Models\User;
use App\Support\IndiaDateTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualPaymentManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_confirm_or_approve(): void
    {
        $case = $this->request();
        $this->patch(route('admin.requests.payment-received', $case))->assertRedirect();
        $this->patch(route('admin.requests.approve', $case), ['payment_required' => false])->assertRedirect();
        $this->assertNull($case->fresh()->payment_required);
    }

    public static function ineligibleCases(): array
    {
        return [
            ['received', 'pending', null], ['under_review', 'pending', 'SC/2026/F000013'],
            ['payment_pending', 'pending', null], ['rejected', 'pending', 'SC/2026/F000013'],
            ['closed', 'pending', 'SC/2026/F000013'], ['archived', 'pending', 'SC/2026/F000013'],
            ['awaiting_staff_assignment', 'not_required', 'SC/2026/F000013'],
            ['awaiting_staff_assignment', 'received', 'SC/2026/F000013'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ineligibleCases')]
    public function test_confirmation_is_not_available_for_ineligible_cases(string $status, string $payment, ?string $file): void
    {
        $case = $this->request(['status' => $status, 'payment_status' => $payment, 'file_number' => $file]);
        $this->actingAs(User::factory()->create())->patch(route('admin.requests.payment-received', $case))->assertSessionHasErrors('payment');
        $this->assertNull($case->fresh()->payment_received_at);
        $this->assertFalse($case->payments()->exists());
        $this->assertSame($status, $case->fresh()->status);
    }

    public function test_date_only_values_are_not_shifted_by_ist_presentation(): void
    {
        config(['app.display_timezone' => 'Asia/Kolkata']);

        $date = CarbonImmutable::parse('2026-08-15 00:00:00', 'Asia/Kolkata');
        $this->assertSame('15 Aug 2026', $date->format('d M Y'));
        $this->assertSame('Asia/Kolkata', IndiaDateTime::timezone());
    }

    public static function activeCases(): array
    {
        return [['online', 'payment_pending'], ['offline', 'approved'], ['online', 'draft_in_progress'], ['offline', 'ready_for_registration']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('activeCases')]
    public function test_legacy_confirmation_does_not_reprice_or_rewind_an_active_case(string $origin, string $stage): void
    {
        $case = $this->request(['request_origin' => $origin, 'status' => $stage, 'payment_status' => 'partial',
            'file_number' => 'SC/2025/F000013', 'amount_due' => 500, 'amount_paid' => 75]);
        $legacy = $case->payments()->create(['amount' => 75, 'payment_status' => 'received', 'payment_method' => 'upi',
            'transaction_reference' => 'HISTORICAL-REF', 'received_at' => now()]);
        $before = $legacy->fresh()->getRawOriginal();
        $admin = User::factory()->create();
        $this->actingAs($admin)->patch(route('admin.requests.payment-received', $case))->assertSessionHasNoErrors();
        $this->assertSame($before, $case->payments()->sole()->getRawOriginal());
        $case->refresh();
        $this->assertSame('500.00', $case->amount_due);
        $this->assertSame('75.00', $case->amount_paid);
        $this->assertSame('SC/2025/F000013', $case->file_number);
        $this->assertSame('received', $case->paymentState());
        $this->assertSame(in_array($stage, ['payment_pending', 'approved']) ? 'awaiting_staff_assignment' : $stage, $case->status);
        $this->assertSame($admin->id, $case->payment_received_by);
        $this->assertTrue($case->canProceed());
    }

    private function request(array $attributes = []): CustomerRequest
    {
        $service = Service::query()->firstOrCreate(['slug' => 'payment-test'], ['name_en' => 'Payment Test', 'name_gu' => 'ચુકવણી ટેસ્ટ', 'is_active' => true, 'sort_order' => 1]);

        return CustomerRequest::query()->create(['reference_no' => 'SC/2026/000901', 'request_origin' => 'online', 'service_id' => $service->id, 'name' => 'Payment Customer', 'mobile' => '9999999999', 'address' => 'Patan, Gujarat', 'status' => 'received', 'payment_status' => 'not_required', 'last_status_changed_at' => now(), ...$attributes]);
    }
}
