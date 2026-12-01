<?php

namespace Tests\Feature\Billing;

use App\Mail\InvoiceMail;
use App\Models\BillingItem;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class InvoiceTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    private Company $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = Company::factory()->create([
            'name' => 'Acme',
            'is_costumer_company' => true,
            'prefix' => 'ACM',
            'currency_id' => Currency::factory()->create()->id,
            'default_vat_rate' => 17,
        ]);
    }

    private function invoice(array $attributes = []): Invoice
    {
        return Invoice::factory()->create(array_merge(['company_id' => $this->customer->id], $attributes));
    }

    public function test_invoice_can_be_created_as_draft(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/invoices', [
            'number' => 'INV-ACM-00001',
            'date' => '2026-11-01',
            'due_date' => '2026-11-30',
            'company_id' => $this->customer->id,
        ])->assertCreated()->assertJsonPath('data.number', 'INV-ACM-00001');

        $this->assertDatabaseHas('invoices', ['number' => 'INV-ACM-00001', 'sent' => false, 'total' => 0]);
    }

    public function test_invoice_validation(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $this->invoice(['number' => 'TAKEN']);

        $this->postJson('/api/v1/invoices', ['number' => 'TAKEN', 'company_id' => 999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['number', 'date', 'due_date', 'company_id']);
    }

    public function test_invoices_require_billing_permissions(): void
    {
        $invoice = $this->invoice();
        $this->actingAsUser($this->member());

        $this->getJson('/api/v1/invoices')->assertForbidden();
        $this->getJson("/api/v1/invoices/{$invoice->id}")->assertForbidden();
        $this->postJson('/api/v1/invoices', ['number' => 'X', 'date' => '2026-01-01', 'due_date' => '2026-01-02', 'company_id' => $this->customer->id])->assertForbidden();
        $this->deleteJson("/api/v1/invoices/{$invoice->id}")->assertForbidden();
    }

    public function test_viewer_without_create_permission_can_read_but_not_write(): void
    {
        $invoice = $this->invoice();
        $this->actingAsUser($this->grant($this->member(), $this->company(), ['can-view-billing-info']));

        $this->getJson('/api/v1/invoices')->assertOk();
        $this->getJson("/api/v1/invoices/{$invoice->id}")->assertOk();
        $this->putJson("/api/v1/invoices/{$invoice->id}", ['note' => 'x'])->assertForbidden();
    }

    public function test_index_filters_by_status_search_and_company(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $draft = $this->invoice(['number' => 'INV-1', 'sent' => false, 'total' => 1000]);
        $paid = $this->invoice(['number' => 'INV-2', 'sent' => true, 'total' => 1000, 'due_date' => now()->addWeek()]);
        Payment::factory()->create(['invoice_id' => $paid->id, 'value' => 1000]);
        $partial = $this->invoice(['number' => 'INV-3', 'sent' => true, 'total' => 1000, 'due_date' => now()->addWeek()]);
        Payment::factory()->create(['invoice_id' => $partial->id, 'value' => 400]);
        $overdue = $this->invoice(['number' => 'INV-4', 'sent' => true, 'total' => 1000, 'due_date' => now()->subWeek()]);
        $other = Invoice::factory()->create(['number' => 'OTHER-1']);

        $ids = fn (string $query) => collect($this->getJson("/api/v1/invoices?{$query}")->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$draft->id], $ids('status=draft&company_id='.$this->customer->id));
        $this->assertSame([$paid->id], $ids('status=paid'));
        $this->assertSame([$partial->id], $ids('status=partial'));
        $this->assertSame([$overdue->id], $ids('status=overdue'));
        $this->assertEqualsCanonicalizing([$partial->id], $ids('status=sent'));
        $this->assertSame([$other->id], $ids('search=OTHER'));
        $this->assertCount(4, $ids('company_id='.$this->customer->id));
    }

    public function test_invoice_detail_includes_items_and_due_amount(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = $this->invoice();
        $item = BillingItem::factory()->create(['price' => 50]);
        $invoice->items()->create(['billing_item_id' => $item->id, 'price' => 5000, 'qty' => 200, 'total' => 10000, 'vat_rate' => 0]);
        Payment::factory()->create(['invoice_id' => $invoice->id, 'value' => 2500]);

        $this->getJson("/api/v1/invoices/{$invoice->id}")
            ->assertOk()
            ->assertJsonPath('data.total', 100)
            ->assertJsonPath('data.due_amount', 75)
            ->assertJsonCount(1, 'data.items');
    }

    public function test_adding_item_copies_billing_item_price_and_recalculates_total(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = $this->invoice();
        $item = BillingItem::factory()->create(['price' => 120]);

        $this->postJson('/api/v1/invoices-items', ['invoice_id' => $invoice->id, 'item_id' => $item->id])->assertOk();

        $line = $invoice->items()->firstOrFail();
        $this->assertSame(12000, (int) $line->price);
        $this->assertSame(100, (int) $line->qty);
        $this->assertEquals(17, $line->vat_rate);
        $this->assertSame(12000, (int) $invoice->fresh()->total);
    }

    public function test_updating_item_recalculates_line_and_invoice_total(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = $this->invoice();
        $item = BillingItem::factory()->create(['price' => 10]);
        $this->postJson('/api/v1/invoices-items', ['invoice_id' => $invoice->id, 'item_id' => $item->id, 'vat_rate' => 0])->assertOk();
        $line = $invoice->items()->firstOrFail();

        $this->putJson("/api/v1/invoices-items/{$line->id}", ['price' => 25.5, 'qty' => 3, 'vat_rate' => 10])->assertOk();

        $line->refresh();
        $this->assertSame(2550, (int) $line->price);
        $this->assertSame(300, (int) $line->qty);
        $this->assertSame(7650, (int) $line->total);
        $this->assertEquals(10, $line->vat_rate);
        $this->assertSame(7650, (int) $invoice->fresh()->total);
    }

    public function test_removing_item_recalculates_total(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = $this->invoice();
        $item = BillingItem::factory()->create(['price' => 10]);
        $this->postJson('/api/v1/invoices-items', ['invoice_id' => $invoice->id, 'item_id' => $item->id])->assertOk();

        $this->deleteJson('/api/v1/invoices-items/'.$invoice->items()->value('id'))->assertOk();

        $this->assertSame(0, (int) $invoice->fresh()->total);
    }

    public function test_invoice_fields_can_be_updated(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = $this->invoice();

        $this->putJson("/api/v1/invoices/{$invoice->id}", [
            'note' => 'Thanks!',
            'due_date' => '2027-01-31',
            'sent' => true,
        ])->assertOk();

        $invoice->refresh();
        $this->assertSame('Thanks!', $invoice->note);
        $this->assertTrue((bool) $invoice->sent);
        $this->assertStringStartsWith('2027-01-31', (string) $invoice->due_date);
    }

    public function test_next_number_uses_prefix_and_increments(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->getJson("/api/v1/invoices/next-number?company_id={$this->customer->id}")
            ->assertOk()
            ->assertJsonPath('number', 'INV-ACM-00001');

        $this->invoice(['number' => 'INV-ACM-00009']);
        $this->invoice(['number' => 'INV-ACM-00010']);

        $this->getJson("/api/v1/invoices/next-number?company_id={$this->customer->id}")
            ->assertJsonPath('number', 'INV-ACM-00011');
    }

    public function test_next_number_falls_back_to_name_prefix(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $customer = Company::factory()->create(['name' => 'globex', 'is_costumer_company' => true, 'prefix' => null]);

        $this->getJson("/api/v1/invoices/next-number?company_id={$customer->id}")
            ->assertOk()
            ->assertJsonPath('prefix', 'GLO');
    }

    public function test_invoice_pdf_can_be_downloaded(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = $this->invoice();

        $response = $this->get("/api/v1/invoices/{$invoice->id}/download");

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
    }

    public function test_invoice_is_emailed_with_cc_and_marked_sent(): void
    {
        Mail::fake();
        $this->company()->update(['invoice_cc_emails' => 'books@example.com, boss@example.com']);
        $this->actingAsUser($this->companyAdmin());
        $invoice = $this->invoice();

        $this->postJson("/api/v1/invoices/{$invoice->id}/send", [
            'email' => 'client@example.com',
            'subject' => 'Your invoice',
        ])->assertOk();

        Mail::assertSent(InvoiceMail::class, fn (InvoiceMail $mail) => $mail->hasTo('client@example.com')
            && $mail->hasCc('books@example.com')
            && $mail->hasCc('boss@example.com'));
        $this->assertTrue((bool) $invoice->fresh()->sent);
    }

    public function test_send_validation(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = $this->invoice();

        $this->postJson("/api/v1/invoices/{$invoice->id}/send", ['email' => 'nope'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'subject']);
    }

    public function test_invoice_deletion_removes_items(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = $this->invoice();
        $this->postJson('/api/v1/invoices-items', ['invoice_id' => $invoice->id, 'item_id' => BillingItem::factory()->create()->id])->assertOk();

        $this->deleteJson("/api/v1/invoices/{$invoice->id}")->assertNoContent();

        $this->assertDatabaseMissing('invoices', ['id' => $invoice->id]);
        $this->assertDatabaseMissing('invoice_items', ['invoice_id' => $invoice->id]);
    }

    public function test_invoice_can_be_downloaded_as_pdf(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $invoice = $this->invoice(['number' => 'INV-ACM-00042']);
        $this->postJson('/api/v1/invoices-items', ['invoice_id' => $invoice->id, 'item_id' => BillingItem::factory()->create()->id])->assertOk();

        $response = $this->get("/api/v1/invoices/{$invoice->id}/download")->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('INV-ACM-00042.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_download_restores_application_locale(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $this->customer->update(['invoice_locale' => 'de']);
        app()->setLocale('en');

        $this->get("/api/v1/invoices/{$this->invoice()->id}/download")->assertOk();

        $this->assertSame('en', app()->getLocale());
    }

    public function test_download_requires_billing_permission(): void
    {
        $invoice = $this->invoice();
        $this->actingAsUser($this->member());

        $this->getJson("/api/v1/invoices/{$invoice->id}/download")->assertForbidden();
    }
}
