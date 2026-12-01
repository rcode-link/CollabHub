<?php

namespace Tests\Feature\Billing;

use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_payment_is_recorded_in_cents(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = Invoice::factory()->create();

        $this->postJson('/api/v1/payments', [
            'invoice_id' => $invoice->id,
            'value' => 99.99,
            'date' => '2026-11-15',
        ])->assertCreated()->assertJsonPath('data.value', 99.99);

        $this->assertDatabaseHas('payments', ['invoice_id' => $invoice->id, 'value' => 9999]);
    }

    public function test_payment_validation(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/payments', ['invoice_id' => 999, 'value' => -5, 'date' => 'nope'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['invoice_id', 'value', 'date']);
    }

    public function test_payments_can_be_listed_and_filtered(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = Invoice::factory()->create();
        $matching = Payment::factory()->create(['invoice_id' => $invoice->id, 'date' => '2026-06-15']);
        Payment::factory()->create(['invoice_id' => $invoice->id, 'date' => '2025-01-01']);
        Payment::factory()->create(['date' => '2026-06-15']);

        $ids = collect($this->getJson("/api/v1/payments?company_id={$invoice->company_id}&date_from=2026-01-01&date_to=2026-12-31")
            ->assertOk()->json('data'))->pluck('id');

        $this->assertSame([$matching->id], $ids->all());
    }

    public function test_payment_can_be_viewed_and_deleted(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $payment = Payment::factory()->create(['value' => 1500]);

        $this->getJson("/api/v1/payments/{$payment->id}")->assertOk()->assertJsonPath('data.value', 15);
        $this->deleteJson("/api/v1/payments/{$payment->id}")->assertNoContent();

        $this->assertModelMissing($payment);
    }

    public function test_payments_require_billing_permissions(): void
    {
        $payment = Payment::factory()->create();
        $this->actingAsUser($this->member());

        $this->getJson('/api/v1/payments')->assertForbidden();
        $this->getJson("/api/v1/payments/{$payment->id}")->assertForbidden();
        $this->postJson('/api/v1/payments', ['invoice_id' => $payment->invoice_id, 'value' => 1, 'date' => '2026-01-01'])->assertForbidden();
        $this->deleteJson("/api/v1/payments/{$payment->id}")->assertForbidden();
    }
}
