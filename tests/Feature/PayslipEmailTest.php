<?php

namespace Tests\Feature;

use App\Actions\PayslipDelivery;
use App\Actions\Payroll;
use App\Mail\LowStockMail;
use App\Mail\PayslipMail;
use App\Models\Employee;
use App\Models\Payslip;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Sending a paid payslip to the employee: by email (PDF attached, the shop's
 * name and logo, replies to the owner) or by a WhatsApp link, picked per send.
 */
class PayslipEmailTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
    }

    protected function payrollShop(array $attributes = []): Shop
    {
        $shop = Shop::create($attributes + ['name' => 'Ali Mobiles', 'payroll_enabled' => true]);
        $email = User::where('email', 'owner@alimobiles.pk')->exists() ? 'owner'.$shop->id.'@example.pk' : 'owner@alimobiles.pk';
        $this->owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true, 'email' => $email]);
        $this->actingAs($this->owner);
        RateLimiter::clear('payslip-email:'.$shop->id);

        return $shop;
    }

    protected function employee(Shop $shop, array $attributes = []): Employee
    {
        return Employee::create($attributes + ['shop_id' => $shop->id, 'name' => 'Bilal', 'salary_type' => 'fixed', 'rate' => 30000, 'phone' => '0300 1234567', 'email' => 'bilal@example.pk']);
    }

    protected function paidPayslip(Employee $employee): Payslip
    {
        $draft = $this->draft($employee);

        return Payroll::pay($draft, now()->toDateString(), null, $this->owner->id);
    }

    protected function draft(Employee $employee): Payslip
    {
        Payroll::generate($employee->shop_id, now()->format('Y-m'), null, $this->owner->id);

        return Payslip::where('employee_id', $employee->id)->sole();
    }

    protected function brand(Shop $shop): void
    {
        $shop->update([
            'branding_enabled' => true,
            'invoice_display_name' => 'Ali Mobiles & Repairs',
            'logo_path' => UploadedFile::fake()->image('logo.png', 40, 40)->store('branding/'.$shop->id, 'public'),
        ]);
    }

    // ── The employee form ──────────────────────────────────────────────

    public function test_an_employee_email_is_optional_validated_and_editable(): void
    {
        $shop = $this->payrollShop();

        Livewire::test('payroll.employees')
            ->call('openCreate')
            ->set('name', 'Bilal')->set('salaryType', 'fixed')->set('rate', '30000')
            ->set('email', 'not-an-email')
            ->call('save')
            ->assertHasErrors('email')
            ->set('email', '')
            ->call('save')
            ->assertHasNoErrors();

        $employee = Employee::where('shop_id', $shop->id)->sole();
        $this->assertNull($employee->email);

        Livewire::test('payroll.employees')
            ->call('openEdit', $employee->id)
            ->set('email', 'bilal@example.pk')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('bilal@example.pk', $employee->fresh()->email);

        Livewire::test('payroll.employees')->call('openEdit', $employee->id)->assertSet('email', 'bilal@example.pk');
    }

    // ── Sending ────────────────────────────────────────────────────────

    public function test_emailing_a_paid_payslip_queues_one_mail_to_the_employee_with_the_pdf_attached(): void
    {
        $shop = $this->payrollShop();
        $payslip = $this->paidPayslip($this->employee($shop));

        Livewire::test('payroll.run')->call('emailPayslip', $payslip->id)->assertDispatched('toast', type: 'success');

        Mail::assertQueued(PayslipMail::class, 1);
        Mail::assertQueued(PayslipMail::class, function (PayslipMail $mail) use ($payslip) {
            $this->assertTrue($mail->hasTo('bilal@example.pk'));
            $this->assertTrue($mail->hasReplyTo('owner@alimobiles.pk'));
            $this->assertTrue($mail->hasFrom(config('mail.from.address'), 'Ali Mobiles via HisabOKitab'));
            $this->assertTrue($mail->hasSubject('Your payslip from Ali Mobiles for '.$payslip->period->format('F Y')));
            $this->assertCount(1, $mail->attachments());

            return true;
        });
    }

    public function test_the_pdf_attachment_is_the_payslip_pdf(): void
    {
        $shop = $this->payrollShop();
        $payslip = $this->paidPayslip($this->employee($shop));

        $attachments = (new PayslipMail($payslip, null))->attachments();

        $this->assertCount(1, $attachments);
        $this->assertSame($payslip->number().'.pdf', $attachments[0]->as);
        $bytes = $attachments[0]->attachWith(fn () => null, fn (\Closure $data) => $data());
        $this->assertStringStartsWith('%PDF', $bytes);
    }

    public function test_an_unbranded_shop_sends_under_its_plain_name_with_no_logo(): void
    {
        $shop = $this->payrollShop();
        $shop->update(['invoice_display_name' => 'Stored But Off', 'logo_path' => UploadedFile::fake()->image('logo.png')->store('branding/'.$shop->id, 'public')]);
        $payslip = $this->paidPayslip($this->employee($shop));

        $mail = new PayslipMail($payslip->fresh(), 'owner@alimobiles.pk');

        $this->assertTrue($mail->hasFrom(config('mail.from.address'), 'Ali Mobiles via HisabOKitab'));
        $mail->assertSeeInHtml('Ali Mobiles');
        $mail->assertDontSeeInHtml('Stored But Off');
        $mail->assertDontSeeInHtml('data-shop-logo', false);
        $mail->assertSeeInHtml('Sent for Ali Mobiles by HisabOKitab.');
        $mail->assertSeeInHtml('Rs 30,000.00');
    }

    public function test_a_branded_shop_sends_under_its_display_name_with_its_logo(): void
    {
        $shop = $this->payrollShop();
        $this->brand($shop);
        $payslip = $this->paidPayslip($this->employee($shop));

        $mail = new PayslipMail($payslip->fresh(), 'owner@alimobiles.pk');

        $this->assertTrue($mail->hasFrom(config('mail.from.address'), 'Ali Mobiles & Repairs via HisabOKitab'));
        $this->assertTrue($mail->hasSubject('Your payslip from Ali Mobiles & Repairs for '.$payslip->period->format('F Y')));
        $mail->assertSeeInHtml('data-shop-logo', false);
        $mail->assertSeeInHtml('Sent for Ali Mobiles &amp; Repairs by HisabOKitab.', false);
        $mail->assertSeeInHtml('reply to this email');
    }

    public function test_the_logo_is_embedded_inline_when_the_mail_is_actually_built(): void
    {
        $shop = $this->payrollShop();
        $this->brand($shop);
        $payslip = $this->paidPayslip($this->employee($shop));

        // Mail::fake() never renders; build it on a real (array) mailer instead.
        $manager = new \Illuminate\Mail\MailManager(app());
        (new PayslipMail($payslip->fresh(), 'owner@alimobiles.pk'))->to('bilal@example.pk')->send($manager->mailer('array'));
        $sent = $manager->mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();

        $this->assertStringContainsString('src="cid:', $sent->getHtmlBody());
        $this->assertCount(2, $sent->getAttachments(), 'The inline logo plus the payslip PDF.');
    }

    public function test_the_shop_mail_does_not_use_the_system_layout_and_system_mails_are_unchanged(): void
    {
        $shop = $this->payrollShop();
        $payslip = $this->paidPayslip($this->employee($shop));

        $mail = new PayslipMail($payslip, null);
        $mail->assertDontSeeInHtml('You’re receiving this because you own a shop');
        $mail->assertDontSeeInHtml('reply to this email');
        $this->assertFalse($mail->hasReplyTo('owner@alimobiles.pk'));

        // A system mail keeps HisabOKitab's own sender and layout.
        $system = new LowStockMail($shop, [['name' => 'Cable', 'stock' => '1']]);
        $this->assertNull($system->envelope()->from);
        $this->assertSame([], $system->envelope()->replyTo);
        $system->assertSeeInHtml('You’re receiving this because you own a shop on HisabOKitab.');
    }

    public function test_an_employee_without_an_email_has_no_email_choice_and_cannot_be_sent_one(): void
    {
        $shop = $this->payrollShop();
        $payslip = $this->paidPayslip($this->employee($shop, ['email' => null]));

        $this->assertNull(PayslipDelivery::emailTo($payslip));
        Livewire::test('payroll.run')->assertDontSee('Email payslip')->assertSee('Send on WhatsApp')
            ->call('emailPayslip', $payslip->id)->assertDispatched('toast', type: 'error');

        Mail::assertNothingQueued();
    }

    public function test_a_draft_or_cancelled_payslip_cannot_be_sent(): void
    {
        $shop = $this->payrollShop();
        $draft = $this->draft($this->employee($shop));

        Livewire::test('payroll.run')->assertDontSee('Email payslip')->assertDontSee('Send on WhatsApp')
            ->call('emailPayslip', $draft->id)->assertDispatched('toast', type: 'error');
        $this->assertNull(PayslipDelivery::whatsappLink($draft));
        Livewire::test('payroll.history')->assertSee('PDF')->assertDontSeeHtml('data-row-menu');

        Mail::assertNothingQueued();
    }

    public function test_both_choices_show_on_run_payroll_and_payroll_history_for_a_paid_payslip(): void
    {
        $shop = $this->payrollShop();
        $payslip = $this->paidPayslip($this->employee($shop));

        foreach (['payroll.run', 'payroll.history'] as $screen) {
            Livewire::test($screen)->assertSee('Email payslip')->assertSee('Send on WhatsApp')->assertSee('https://wa.me/923001234567', false);
        }

        Livewire::test('payroll.history')->call('emailPayslip', $payslip->id)->assertDispatched('toast', type: 'success');
        Mail::assertQueued(PayslipMail::class, 1);
    }

    public function test_the_whatsapp_text_names_the_shop_month_and_net_pay(): void
    {
        $shop = $this->payrollShop();
        $this->brand($shop);
        $payslip = $this->paidPayslip($this->employee($shop));

        $text = PayslipDelivery::whatsappText($payslip->fresh());

        $this->assertStringContainsString('Assalam o Alaikum Bilal', $text);
        $this->assertStringContainsString($payslip->period->format('F Y').' from Ali Mobiles & Repairs', $text);
        $this->assertStringContainsString('net pay Rs 30,000', $text);
    }

    public function test_another_shops_payslip_cannot_be_emailed(): void
    {
        $other = $this->payrollShop(['name' => 'Other Shop']);
        $foreign = $this->paidPayslip($this->employee($other));

        $this->payrollShop();

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::test('payroll.run')->call('emailPayslip', $foreign->id);
    }

    public function test_a_shop_is_capped_per_day(): void
    {
        $shop = $this->payrollShop();
        $payslip = $this->paidPayslip($this->employee($shop));

        foreach (range(1, PayslipDelivery::DAILY_EMAILS_PER_SHOP) as $i) {
            RateLimiter::hit('payslip-email:'.$shop->id, 86400);
        }

        Livewire::test('payroll.run')->call('emailPayslip', $payslip->id)->assertDispatched('toast', type: 'error');
        Mail::assertNothingQueued();
    }
}
