<?php

namespace Tests\Feature;

use App\Models\CustomerRequest;
use App\Models\RequestPaymentSubmission;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ManualUpiPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public static function retiredRoutes(): array
    {
        return [
            ['GET', '/admin/settings/payments'], ['PUT', '/admin/settings/payments'],
            ['GET', '/payment/upi-qr'], ['GET', '/request/track/{id}/upi-qr'],
            ['POST', '/request/track/{id}/payment-submission'],
            ['GET', '/admin/requests/{id}/payment-submission/proof'],
            ['PATCH', '/admin/requests/{id}/payment-submission/reject'],
            ['POST', '/admin/requests/{id}/payments'],
            ['GET', '/admin/government-charge-types'], ['POST', '/admin/government-charge-types'],
            ['PUT', '/admin/government-charge-types/1'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retiredRoutes')]
    public function test_legacy_payment_endpoints_are_retired_even_for_verified_users(string $method, string $uri): void
    {
        $case = $this->eligibleRequest();
        $this->verifyTracking($case);
        $this->actingAs(User::factory()->create())->call($method, str_replace('{id}', $case->id, $uri), [
            'amount' => 500, 'utr_reference' => 'NO-SUBMISSION',
        ])->assertNotFound();
        $this->assertFalse($case->paymentSubmission()->exists());
        $this->assertFalse($case->payments()->exists());
        $this->assertSame('pending', $case->fresh()->payment_status);
    }

    public function test_verified_tracking_displays_status_without_legacy_amount_or_proof_controls(): void
    {
        $case = $this->eligibleRequest(8123.45);
        $this->submissionWithProof($case);
        $this->post(route('request.track.lookup'), ['reference_no' => $case->reference_no, 'mobile' => $case->mobile])
            ->assertOk()->assertSee('Payment Pending')->assertDontSee('8,123.45')->assertDontSee('8123.45')
            ->assertDontSee('utr_reference')->assertDontSee('payment-submission')->assertDontSee('upi-qr')
            ->assertDontSee('opaque-proof')->assertDontSee('UTR-PROOF-1');
    }

    public function test_confirmation_preserves_the_original_billing_charges_and_private_proof(): void
    {
        $case = $this->eligibleRequest();
        $charge = $case->billing->charges()->create(['name' => 'Stamp Duty', 'amount' => 125, 'display_order' => 1]);
        $bill = $case->billing->getRawOriginal();
        $proof = $this->submissionWithProof($case);
        $snapshot = $proof->fresh()->getRawOriginal();
        $this->actingAs(User::factory()->create())->patch(route('admin.requests.payment-received', $case))->assertSessionHasNoErrors();
        $this->assertSame($bill, $case->billing()->sole()->getRawOriginal());
        $this->assertSame($snapshot, $proof->fresh()->getRawOriginal());
        $this->assertSame('125.00', $charge->fresh()->amount);
        $this->assertSame('Stamp Duty', $charge->fresh()->name);
        Storage::disk('local')->assertExists($proof->proof_path);
        $this->assertSame('received', $case->fresh()->payment_status);
    }

    private function verifyTracking(CustomerRequest $request): void
    {
        $this->withSession(['public_tracking.verified_requests.'.$request->id => now()->timestamp]);
    }

    private function eligibleRequest(float $total = 500, array $attributes = []): CustomerRequest
    {
        $service = Service::query()->firstOrCreate(['slug' => 'upi-payment-test'], ['name_en' => 'UPI Payment Test', 'name_gu' => 'UPI Payment Test', 'is_active' => true]);
        $reference = $attributes['reference_no'] ?? 'SC/2026/000950';
        $digits = substr(preg_replace('/\D/', '', $reference), -6);
        $request = CustomerRequest::query()->create([
            'reference_no' => $reference,
            'file_number' => $attributes['file_number'] ?? 'SC/2026/F'.$digits,
            'request_origin' => 'online',
            'service_id' => $service->id,
            'name' => 'UPI Customer',
            'mobile' => '9999999999',
            'status' => 'payment_pending',
            'payment_status' => 'pending',
            'amount_due' => $total,
            'amount_paid' => 0,
            ...$attributes,
        ]);
        $request->billing()->create(['total_original_professional_fee' => $total, 'discount_type' => 'none', 'discount_value' => 0, 'discount_amount' => 0, 'net_professional_fee' => $total, 'gst_rate' => 0, 'gst_amount' => 0, 'government_charges_total' => 0, 'grand_total' => $total, 'pricing_locked_at' => now()]);

        return $request;
    }

    private function submissionWithProof(CustomerRequest $request): RequestPaymentSubmission
    {
        $path = 'payment-proofs/'.$request->id.'/opaque-proof.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 test');

        return RequestPaymentSubmission::query()->create(['request_id' => $request->id, 'utr_reference' => 'UTR-PROOF-1', 'amount' => 500, 'proof_path' => $path, 'proof_original_name' => 'payment-proof.pdf', 'proof_mime_type' => 'application/pdf', 'proof_file_size' => 13, 'status' => 'pending', 'submitted_at' => now()]);
    }
}
