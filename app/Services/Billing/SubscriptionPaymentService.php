<?php

namespace App\Services\Billing;

use App\Actions\CreateShopWithOwner;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Mail\NewSignupMail;
use App\Mail\PaymentReviewedMail;
use App\Models\Plan;
use App\Models\Shop;
use App\Models\ShopAddon;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\SubscriptionBillingService;
use App\Support\ShopOwnerEmail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SubscriptionPaymentService
{
    public const PROOF_DISK = 'local';

    public function __construct(
        protected SubscriptionBillingService $billing,
        protected PaymentGateways $gateways,
        protected Entitlements $entitlements,
        protected BillingCycle $cycle,
    ) {}

    /**
     * @param  array{name: string, phone: string, email?: ?string}  $shop
     * @param  array{name: string, email?: ?string, phone?: ?string, password?: string, password_hash?: string, phone_verified?: bool}  $owner
     * $admin: a Super Admin creating the shop from the admin area. Billing is
     * exactly a signup's (trial, automatic billing, first invoice); only the
     * invoice note and its author differ, and no new-signup alert is sent.
     *
     * @return array{0: Shop, 1: User, 2: SubscriptionPayment}
     */
    public function register(Plan $plan, array $shop, array $owner, bool $emailVerified = false, ?User $admin = null): array
    {
        if (! $plan->is_active) {
            throw new RuntimeException('This plan is no longer available.');
        }

        return DB::transaction(function () use ($plan, $shop, $owner, $emailVerified, $admin) {
            $today = now()->toDateString();

            [$createdShop, $user] = CreateShopWithOwner::handle($shop, $owner, [
                'plan_id' => $plan->id,
                'plan_type' => $plan->billing_interval->value,
                'subscription_status' => SubscriptionStatus::Inactive,
                'subscription_start_date' => $today,
            ], $emailVerified);

            // Full use of the plan from now; the first paid period starts when the trial ends.
            $createdShop->update($this->cycle->signupAttributes($plan));
            $createdShop->setRelation('plan', $plan);

            $invoice = $this->cycle->createInvoice($createdShop, $this->cycle->firstPeriodStart($createdShop), $admin ? 'created by HisabOKitab' : 'self-serve signup', $admin?->id ?? $user->id);

            $this->entitlements->syncFeatureFlags($createdShop);

            $payment = $this->gateways->current()->start($invoice);

            if ($admin === null) {
                $this->alertSignup($createdShop, $user);
            }

            return [$createdShop, $user, $payment];
        });
    }

    public function submitProof(SubscriptionPayment $payment, string $reference, ?UploadedFile $proof): SubscriptionPayment
    {
        return DB::transaction(function () use ($payment, $reference, $proof) {
            $payment = SubscriptionPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status === SubscriptionPaymentStatus::Confirmed) {
                throw new RuntimeException('This payment has already been confirmed.');
            }

            $oldProof = $payment->proof_path;
            $path = $proof?->store('payment-proofs/'.$payment->shop_id, self::PROOF_DISK);

            $payment->update([
                'status' => SubscriptionPaymentStatus::Pending,
                'reference' => trim($reference),
                'proof_path' => $path ?? $oldProof,
                'submitted_at' => now(),
                'rejection_reason' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
            ]);

            if ($path && $oldProof) {
                Storage::disk(self::PROOF_DISK)->delete($oldProof);
            }

            return $payment->fresh();
        });
    }

    public function confirm(SubscriptionPayment $payment, int $adminId): SubscriptionPayment
    {
        return DB::transaction(function () use ($payment, $adminId) {
            $payment = SubscriptionPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== SubscriptionPaymentStatus::Pending) {
                throw new RuntimeException('Only a pending payment can be confirmed.');
            }

            $invoice = $payment->invoice()->firstOrFail();

            if (! $invoice->isPaid()) {
                $this->billing->markPaid($invoice);
            }

            $shopAddon = ShopAddon::where('subscription_invoice_id', $invoice->id)->first();

            if ($shopAddon) {
                app(AddonService::class)->activate($shopAddon);
            } elseif ($invoice->plan_id !== null) {
                app(PlanChangeService::class)->apply($invoice);
            } else {
                $shop = Shop::findOrFail($payment->shop_id);
                // On automatic billing a period confirmed after its start day (the shop sat locked) starts today.
                $start = $this->cycle->enabled($shop) ? $this->cycle->startOnConfirm($invoice) : $invoice->period_start;

                Shop::whereKey($payment->shop_id)->update([
                    'subscription_status' => SubscriptionStatus::Active->value,
                    'subscription_start_date' => $start->toDateString(),
                ]);
            }

            $payment->update([
                'status' => SubscriptionPaymentStatus::Confirmed,
                'reviewed_by' => $adminId,
                'reviewed_at' => now(),
                'rejection_reason' => null,
            ]);

            return tap($payment->fresh(), fn (SubscriptionPayment $reviewed) => $this->tellOwner($reviewed));
        });
    }

    public function reject(SubscriptionPayment $payment, int $adminId, string $reason): SubscriptionPayment
    {
        return DB::transaction(function () use ($payment, $adminId, $reason) {
            $payment = SubscriptionPayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($payment->status !== SubscriptionPaymentStatus::Pending) {
                throw new RuntimeException('Only a pending payment can be rejected.');
            }

            $payment->update([
                'status' => SubscriptionPaymentStatus::Rejected,
                'reviewed_by' => $adminId,
                'reviewed_at' => now(),
                'rejection_reason' => trim($reason),
            ]);

            return tap($payment->fresh(), fn (SubscriptionPayment $reviewed) => $this->tellOwner($reviewed));
        });
    }

    /** Queued, and only sent once the surrounding transaction commits. */
    protected function tellOwner(SubscriptionPayment $payment): void
    {
        if (! ($email = ShopOwnerEmail::for($payment->shop_id))) {
            return;
        }

        try {
            Mail::to($email)->queue(new PaymentReviewedMail($payment));
        } catch (\Throwable $e) {
            Log::warning('Payment review email could not be queued.', ['payment' => $payment->id, 'error' => $e->getMessage()]);
        }
    }

    protected function alertSignup(Shop $shop, User $owner): void
    {
        if (blank($to = config('notifications.signup_alert_email'))) {
            return;
        }

        try {
            Mail::to($to)->queue(new NewSignupMail($shop, $owner));
        } catch (\Throwable $e) {
            Log::warning('Signup alert email could not be queued.', ['shop' => $shop->id, 'error' => $e->getMessage()]);
        }
    }
}
