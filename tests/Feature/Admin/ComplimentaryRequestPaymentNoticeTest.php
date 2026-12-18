<?php

namespace Tests\Feature\Admin;

use App\Enums\NotificationMilestone;
use App\Mail\CustomerMilestoneMail;
use App\Models\CustomerRequest;
use App\Models\Service;
use App\Models\User;
use App\Services\Notifications\CustomerMessageFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ComplimentaryRequestPaymentNoticeTest extends TestCase
{
    use RefreshDatabase;

    public static function notices(): array
    {
        return [
            [NotificationMilestone::Accepted, true, 'Payment Pending'],
            [NotificationMilestone::Accepted, false, 'No payment is required'],
            [NotificationMilestone::PaymentReceived, true, 'Payment received'],
            [NotificationMilestone::PaymentPending, true, 'Payment is pending'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notices')]
    public function test_customer_messages_disclose_status_only(NotificationMilestone $milestone, bool $required, string $label): void
    {
        [$request, $row] = $this->requestCase();
        $row->update(['status' => 'approved', 'decided_at' => now()]);
        $admin = User::factory()->create();
        $this->actingAs($admin)->patch(route('admin.requests.approve', $request), ['payment_required' => $required])->assertSessionHasNoErrors();
        if ($milestone === NotificationMilestone::PaymentReceived) {
            $this->patch(route('admin.requests.payment-received', $request))->assertSessionHasNoErrors();
        }
        $request->billing()->create(['total_original_professional_fee' => 3500, 'net_professional_fee' => 3500, 'grand_total' => 3500, 'pricing_locked_at' => now()]);
        $message = app(CustomerMessageFactory::class)->make($request->fresh(), $milestone);
        $html = (new CustomerMilestoneMail($message))->render();
        $this->assertStringContainsString($label, $html);
        $this->assertStringContainsString($request->reference_no, $html);
        $this->assertArrayNotHasKey('outstanding_amount', $message);
        foreach (['₹', '3,500', '3500.00', 'Amount:', 'GST', 'Stamp Duty'] as $private) {
            $this->assertStringNotContainsString($private, $html.json_encode($message));
        }
    }

    private function requestCase(string $reference = 'SC/2026/COMP001'): array
    {
        $service = $this->service('Base Professional Service', 3500);
        $request = CustomerRequest::query()->create([
            'reference_no' => $reference, 'service_id' => $service->id, 'name' => 'Complimentary Customer',
            'mobile' => '9999999999', 'email' => 'customer@example.test', 'request_origin' => 'online',
            'status' => 'under_review', 'payment_status' => 'not_required', 'amount_due' => 0, 'last_status_changed_at' => now(),
        ]);
        $row = $request->requestServices()->create([
            'service_id' => $service->id, 'service_name_en_snapshot' => $service->name_en,
            'service_name_gu_snapshot' => $service->name_gu, 'professional_fee' => 3500,
            'original_professional_fee' => 3500, 'gst_rate' => 18, 'status' => 'under_review',
        ]);

        return [$request, $row, $service];
    }

    private function service(string $name, float $fee): Service
    {
        return Service::query()->create([
            'name_en' => $name, 'name_gu' => $name, 'slug' => str($name)->slug().'-'.fake()->unique()->numberBetween(1, 999999),
            'service_fee' => $fee, 'gst_rate' => 18, 'estimated_days' => 5, 'requires_payment_before_processing' => true,
            'is_active' => true, 'available_online' => true, 'available_offline' => true,
        ]);
    }
}
