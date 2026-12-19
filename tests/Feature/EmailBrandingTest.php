<?php

namespace Tests\Feature;

use App\Actions\Payroll;
use App\Enums\OtpPurpose;
use App\Mail\BackupFailedMail;
use App\Mail\LowStockMail;
use App\Mail\PayslipMail;
use App\Mail\RenewalReminderMail;
use App\Mail\ShopCreatedMail;
use App\Mail\VerificationCodeMail;
use App\Models\BackupRun;
use App\Models\Employee;
use App\Models\Payslip;
use App\Models\Shop;
use App\Models\User;
use App\Support\EmailBrand;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The shared email frame and whose branding heads each mail: HisabOKitab's
 * own on everything HisabOKitab sends (even to a shop with Branding on), the
 * shop's on what a shop sends to its own people, and HisabOKitab's again
 * when that shop has no Branding.
 */
class EmailBrandingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    protected function brandedShop(): Shop
    {
        $shop = Shop::create(['name' => 'Ali Mobiles', 'payroll_enabled' => true]);
        $shop->update([
            'branding_enabled' => true,
            'invoice_display_name' => 'Ali Mobiles & Repairs',
            'logo_path' => UploadedFile::fake()->image('logo.png', 40, 40)->store('branding/'.$shop->id, 'public'),
        ]);

        return $shop->fresh();
    }

    protected function payslip(Shop $shop): Payslip
    {
        $owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
        $this->actingAs($owner);
        $employee = Employee::create(['shop_id' => $shop->id, 'name' => 'Bilal', 'salary_type' => 'fixed', 'rate' => 30000, 'email' => 'bilal@example.pk']);
        Payroll::generate($shop->id, now()->format('Y-m'), null, $owner->id);

        return Payroll::pay(Payslip::where('employee_id', $employee->id)->sole(), now()->toDateString(), null, $owner->id)->fresh();
    }

    public function test_every_email_view_goes_through_one_of_the_two_shared_layouts(): void
    {
        $views = collect(File::files(resource_path('views/emails')))
            ->map(fn ($file) => $file->getFilename())
            ->reject(fn (string $name) => in_array($name, ['layout.blade.php', 'shop-layout.blade.php'], true));

        $this->assertNotEmpty($views);

        foreach ($views as $name) {
            $this->assertMatchesRegularExpression(
                "/^@extends\('emails\.(layout|shop-layout)'\)/",
                (string) file_get_contents(resource_path('views/emails/'.$name)),
                $name.' must extend emails.layout or emails.shop-layout, not carry its own HTML.',
            );
        }
    }

    public function test_the_platform_logo_ships_with_the_code_not_in_public(): void
    {
        $this->assertFileExists(resource_path(EmailBrand::PLATFORM_LOGO));
        $logo = EmailBrand::platformLogo();
        $this->assertSame('image/png', $logo['mime']);
        $this->assertLessThan(20 * 1024, strlen($logo['data']), 'The logo rides in every email; keep it small.');
    }

    public function test_hisabokitab_mail_to_a_branded_shop_still_carries_hisabokitabs_own_logo(): void
    {
        $shop = $this->brandedShop();
        $owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true, 'email' => 'owner@alimobiles.pk']);

        foreach ([
            new LowStockMail($shop, [['name' => 'Cable', 'stock' => '1']]),
            new RenewalReminderMail($shop, now()->addDays(3), 3),
            new ShopCreatedMail($shop, $owner, 'Password123!'),
        ] as $mail) {
            $mail->assertSeeInHtml('data-platform-logo', false);
            $mail->assertDontSeeInHtml('data-shop-logo', false);
            $mail->assertDontSeeInHtml('Ali Mobiles &amp; Repairs', false);
            $mail->assertSeeInHtml('data-email-card', false);
            $mail->assertSeeInHtml('You’re receiving this because you own a shop on HisabOKitab.');
            $mail->assertSeeInHtml('hisabokitab.com');
        }
    }

    public function test_a_branded_shop_mail_carries_the_shop_logo_and_name_and_not_hisabokitabs(): void
    {
        $mail = new PayslipMail($this->payslip($this->brandedShop()), null);

        $mail->assertSeeInHtml('data-shop-logo', false);
        $mail->assertDontSeeInHtml('data-platform-logo', false);
        $mail->assertSeeInHtml('data-email-sender', false);
        $mail->assertDontSeeInHtml('data-brand-stripe', false);
        $mail->assertSeeInHtml('Ali Mobiles &amp; Repairs', false);
        $mail->assertSeeInHtml('Powered by HisabOKitab.com');
    }

    public function test_an_unbranded_shop_mail_falls_back_to_hisabokitabs_logo_with_the_shops_plain_name(): void
    {
        $shop = $this->brandedShop();
        $shop->update(['branding_enabled' => false]);
        $mail = new PayslipMail($this->payslip($shop->fresh()), null);

        $mail->assertSeeInHtml('data-platform-logo', false);
        $mail->assertDontSeeInHtml('data-shop-logo', false);
        $mail->assertDontSeeInHtml('data-email-sender', false);
        $mail->assertSeeInHtml('data-brand-stripe', false);
        $mail->assertSeeInHtml('Ali Mobiles');
        $mail->assertDontSeeInHtml('Ali Mobiles &amp; Repairs', false);
        $mail->assertSeeInHtml('Sent for Ali Mobiles by HisabOKitab.');
    }

    public function test_a_real_send_embeds_the_logo_inline_rather_than_linking_it(): void
    {
        $shop = Shop::create(['name' => 'Ali Mobiles']);
        $manager = new MailManager(app());
        (new LowStockMail($shop, [['name' => 'Cable', 'stock' => '1']]))->to('owner@example.pk')->send($manager->mailer('array'));
        $sent = $manager->mailer('array')->getSymfonyTransport()->messages()->first()->getOriginalMessage();

        $this->assertStringContainsString('src="cid:', $sent->getHtmlBody());
        $this->assertStringNotContainsString('data:image', $sent->getHtmlBody());
        $this->assertCount(1, $sent->getAttachments());
    }

    public function test_the_mails_that_used_their_own_html_now_use_the_shared_frame(): void
    {
        $code = new VerificationCodeMail('123456', OtpPurpose::Signup);
        $code->assertSeeInHtml('data-email-card', false);
        $code->assertSeeInHtml('data-platform-logo', false);
        $code->assertSeeInHtml('123456');
        $code->assertSeeInHtml('Sent because this email address was entered on HisabOKitab.');
        $code->assertDontSeeInHtml('because you own a shop');

        $backup = new BackupFailedMail(new BackupRun(['trigger' => 'scheduled', 'started_at' => now(), 'error' => 'Disk full']));
        $backup->assertSeeInHtml('data-email-card', false);
        $backup->assertSeeInHtml('Disk full');
        $backup->assertSeeInHtml('Sent to the backup alert inbox');
        $backup->assertSeeInHtml(route('admin.backups'));
    }

    public function test_the_password_reset_mail_is_branded_and_keeps_the_stock_reset_link(): void
    {
        $user = User::factory()->create(['email' => 'asif@example.pk']);

        $message = (new ResetPassword('reset-token-123'))->toMail($user);
        $html = (string) $message->render();

        $this->assertSame('Reset your HisabOKitab password', $message->subject);
        $this->assertStringContainsString('data-email-card', $html);
        $this->assertStringContainsString('data-platform-logo', $html);
        $this->assertStringContainsString(e(url(route('password.reset', ['token' => 'reset-token-123', 'email' => 'asif@example.pk'], false))), $html);
        $this->assertStringContainsString('60 minutes', $html);
        $this->assertStringNotContainsString('Laravel', $html);
    }
}
