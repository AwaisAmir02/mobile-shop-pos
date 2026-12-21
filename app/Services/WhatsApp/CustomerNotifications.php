<?php

namespace App\Services\WhatsApp;

use App\Enums\FulfillmentStatus;
use App\Enums\NotificationStatus;
use App\Enums\NotificationType;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Product;
use App\Models\Repair;
use App\Models\RestockSubscription;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\WhatsAppContact;
use App\Models\WhatsAppOrder;
use App\Support\CustomerDuesStatement;
use App\Models\PaymentGatewayConnection;
use App\Services\Sms\PlivoSms;
use App\Support\PhoneNumber;
use RuntimeException;

class CustomerNotifications
{
    public const REMINDER_COOLDOWN_HOURS = 72;

    public function __construct(protected CustomerMessenger $messenger)
    {
    }

    public static function money(float $amount): string
    {
        return number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);
    }

    public function orderFulfillment(WhatsAppOrder $order, FulfillmentStatus $status, ?int $userId): CustomerNotification
    {
        $shop = Shop::findOrFail($order->shop_id);
        $contact = WhatsAppContact::withoutGlobalScope(ShopScope::class)->findOrFail($order->whatsapp_contact_id);
        $connection = $this->connectionFor($shop, NotificationType::OrderUpdate);

        $sentence = WhatsAppLanguage::t($contact, $status->messageKey(), ['order' => $order->orderNumber(), 'shop' => $shop->invoiceDisplayName()]);

        return $this->messenger->deliver(
            $connection, $contact, NotificationType::OrderUpdate, $order,
            $sentence, [],
            'order_update', [$order->orderNumber(), $shop->invoiceDisplayName(), $sentence],
            $userId,
        );
    }

    public function repairReady(Repair $repair, ?int $userId): CustomerNotification
    {
        $shop = Shop::findOrFail($repair->shop_id);
        $customer = $repair->customer_id ? Customer::withoutGlobalScope(ShopScope::class)->find($repair->customer_id) : null;

        if ($customer === null) {
            throw new RuntimeException('This repair has no customer attached.');
        }

        $connection = $this->connectionFor($shop, NotificationType::RepairReady);
        $contact = CustomerMessenger::contactForCustomer($customer, $connection)
            ?? throw new RuntimeException("{$customer->name} has no valid phone number.");

        $due = $repair->amountOwed();
        $dueLine = $due > 0 ? WhatsAppLanguage::t($contact, 'repair_ready_due', ['amount' => self::money($due)]) : '';
        $text = trim(WhatsAppLanguage::t($contact, 'repair_ready', [
            'name' => $customer->name,
            'device' => $repair->categoryLabel(),
            'ref' => $repair->receiptNumber(),
            'shop' => $shop->invoiceDisplayName(),
        ])."\n".$dueLine);

        return $this->messenger->deliver(
            $connection, $contact, NotificationType::RepairReady, $repair,
            $text, [],
            'repair_ready', [$customer->name, $repair->categoryLabel(), $repair->receiptNumber(), $shop->invoiceDisplayName(), $dueLine !== '' ? $dueLine : 'Thank you!'],
            $userId,
        );
    }

    /**
     * A repair workshop's job is ready (Services group). Reuses the approved
     * repair_ready template, worded for any unit, so no new template goes to
     * every shop's WhatsApp account.
     */
    public function jobCardReady(\App\Models\JobCard $job, ?int $userId): CustomerNotification
    {
        $shop = Shop::findOrFail($job->shop_id);
        $customer = Customer::withoutGlobalScope(ShopScope::class)->find($job->customer_id)
            ?? throw new RuntimeException('This job card has no customer.');
        $connection = $this->connectionFor($shop, NotificationType::RepairReady);
        $contact = CustomerMessenger::contactForCustomer($customer, $connection)
            ?? throw new RuntimeException("{$customer->name} has no valid phone number.");

        $job->loadMissing(['items', 'lines']);
        $total = $job->total();
        $dueLine = $total > 0 ? WhatsAppLanguage::t($contact, 'repair_ready_due', ['amount' => self::money($total)]) : '';
        $text = trim(WhatsAppLanguage::t($contact, 'repair_ready', [
            'name' => $customer->name,
            'device' => $job->unitsLabel(),
            'ref' => $job->number(),
            'shop' => $shop->invoiceDisplayName(),
        ])."\n".$dueLine);

        $notification = $this->messenger->deliver(
            $connection, $contact, NotificationType::RepairReady, $job,
            $text, [],
            'repair_ready', [$customer->name, $job->unitsLabel(), $job->number(), $shop->invoiceDisplayName(), $dueLine !== '' ? $dueLine : 'Thank you!'],
            $userId,
        );

        if ($notification->status !== \App\Enums\NotificationStatus::Sent) {
            throw new RuntimeException($notification->error ?? 'The message could not be sent.');
        }

        return $notification;
    }

    /** A booking coming up (Services group, sent once by services:reminders). */
    public function appointmentReminder(\App\Models\Appointment $appointment): CustomerNotification
    {
        $when = $appointment->starts_at->copy()->timezone('Asia/Karachi')->format('D d M \a\t g:i A');

        return $this->serviceReminder($appointment->customer_id, $appointment->shop_id, NotificationType::AppointmentReminder, $appointment, 'appointment_reminder',
            fn (Customer $c, Shop $shop) => ['name' => $c->name, 'shop' => $shop->invoiceDisplayName(), 'when' => $when, 'services' => $appointment->servicesLabel()],
            fn (Customer $c, Shop $shop) => [$c->name, $shop->invoiceDisplayName(), $when, $appointment->servicesLabel()]);
    }

    /**
     * A table booking (Food group P2), on the approved appointment_reminder
     * template as it is: "your appointment at {shop} on {when} for a table for 4".
     */
    public function reservationReminder(\App\Models\TableReservation $reservation): CustomerNotification
    {
        $when = $reservation->starts_at->copy()->timezone('Asia/Karachi')->format('D d M \a\t g:i A');

        return $this->serviceReminder($reservation->customer_id, $reservation->shop_id, NotificationType::AppointmentReminder, $reservation, 'appointment_reminder',
            fn (Customer $c, Shop $shop) => ['name' => $c->name, 'shop' => $shop->invoiceDisplayName(), 'when' => $when, 'services' => $reservation->partyLabel()],
            fn (Customer $c, Shop $shop) => [$c->name, $shop->invoiceDisplayName(), $when, $reservation->partyLabel()]);
    }

    /**
     * A courier's parcel (Courier group), to its receiver or its shipper. Uses the
     * approved order_update template as it is ("Update on your order {number} from
     * {courier}: ..."), so no new template goes to every shop's WhatsApp account.
     *
     * @param  array<string, string>  $replace  for lang whatsapp.{$key}
     */
    public function parcelUpdate(\App\Models\Consignment $parcel, string $key, array $replace = [], bool $toShipper = false): CustomerNotification
    {
        $shop = Shop::findOrFail($parcel->shop_id);
        $connection = $this->connectionFor($shop, NotificationType::ParcelUpdate);
        $contact = CustomerMessenger::contactForPhone($connection, $toShipper ? $parcel->sender_phone : $parcel->receiver_phone, $toShipper ? $parcel->sender_name : $parcel->receiver_name)
            ?? throw new RuntimeException('There is no valid phone number on parcel '.$parcel->tracking_number.'.');
        $sentence = WhatsAppLanguage::t($contact, $key, $replace + ['shop' => $shop->invoiceDisplayName(), 'number' => $parcel->tracking_number]);

        return $this->messenger->deliver(
            $connection, $contact, NotificationType::ParcelUpdate, $parcel,
            $shop->invoiceDisplayName().', '.$parcel->tracking_number.': '.$sentence, [],
            'order_update', [$parcel->tracking_number, $shop->invoiceDisplayName(), $sentence],
        );
    }

    /** A membership ending soon. */
    public function renewalReminder(\App\Models\Membership $membership): CustomerNotification
    {
        $date = $membership->ends_on->format('d M Y');

        return $this->serviceReminder($membership->customer_id, $membership->shop_id, NotificationType::RenewalReminder, $membership, 'membership_renewal',
            fn (Customer $c, Shop $shop) => ['name' => $c->name, 'plan' => $membership->plan_name, 'shop' => $shop->invoiceDisplayName(), 'date' => $date],
            fn (Customer $c, Shop $shop) => [$c->name, $membership->plan_name, $shop->invoiceDisplayName(), $date]);
    }

    /** A unit a workshop serviced is due again. */
    public function serviceDue(\App\Models\JobCard $job): CustomerNotification
    {
        $job->loadMissing('items');
        $due = 'due '.$job->service_due_on->format('d M Y');

        return $this->serviceReminder($job->customer_id, $job->shop_id, NotificationType::ServiceDue, $job, 'service_due',
            fn (Customer $c, Shop $shop) => ['name' => $c->name, 'unit' => $job->unitsLabel(), 'shop' => $shop->invoiceDisplayName(), 'due' => $due],
            fn (Customer $c, Shop $shop) => [$c->name, $job->unitsLabel(), $shop->invoiceDisplayName(), $due]);
    }

    /** A child marked absent today (Education group, sent once by school:alerts). */
    public function absenceAlert(\App\Models\StudentAttendance $absence): CustomerNotification
    {
        $student = $absence->student()->withoutGlobalScopes()->firstOrFail();
        $date = $absence->date->format('D j M');

        return $this->serviceReminder($student->customer_id, $absence->shop_id, NotificationType::AbsenceAlert, $absence, 'absence_alert',
            fn (Customer $c, Shop $shop) => ['name' => $c->name, 'student' => $student->name, 'shop' => $shop->invoiceDisplayName(), 'date' => $date],
            fn (Customer $c, Shop $shop) => [$c->name, $student->name, $shop->invoiceDisplayName(), $date]);
    }

    /** A child's exam result (Education P2): marks, percentage and position, and the family's link for the report card. */
    public function examResult(\App\Models\ExamResultNotice $notice): CustomerNotification
    {
        $student = $notice->student()->withoutGlobalScopes()->firstOrFail();
        $exam = $notice->exam()->withoutGlobalScopes()->firstOrFail();
        $result = (new \App\ReportQueries\ExamResults($exam))->forStudent($student);
        $values = [
            'student' => $student->name,
            'exam' => $exam->name,
            'obtained' => \App\Actions\Exams::number($result['obtained']),
            'total' => \App\Actions\Exams::number($result['total']),
            'percent' => \App\Actions\Exams::number($result['percent']),
            'position' => \App\Actions\Exams::positionLabel($result),
        ];

        return $this->serviceReminder($student->customer_id, $notice->shop_id, NotificationType::ExamResult, $notice, 'exam_result',
            fn (Customer $c, Shop $shop) => ['name' => $c->name] + $values + ['link' => $c->ledgerUrl()],
            fn (Customer $c, Shop $shop) => [$c->name, $values['student'], $values['exam'], $values['obtained'], $values['total'], $values['percent'], $values['position'], $c->ledgerUrl()]);
    }

    /** A family's fee voucher: when it is issued, and again as a reminder shortly before it is due. */
    public function feeVoucher(\App\Models\FeeVoucher $voucher): CustomerNotification
    {
        $names = (new \App\ReportQueries\FeeVoucherRegister($voucher->shop_id, $voucher->period->format('Y-m')))->studentNames([$voucher->sale_id])[$voucher->sale_id] ?? '';
        $about = $voucher->periodLabel().' fee voucher '.$voucher->number().($names !== '' ? ' for '.$names : '');
        $amount = self::money($voucher->amountDue());
        $due = $voucher->due_on->format('j M Y');

        return $this->serviceReminder($voucher->customer_id, $voucher->shop_id, NotificationType::FeeVoucher, $voucher, 'fee_voucher',
            fn (Customer $c, Shop $shop) => ['name' => $c->name, 'shop' => $shop->invoiceDisplayName(), 'about' => $about, 'amount' => $amount, 'due' => $due, 'link' => $c->ledgerUrl()],
            fn (Customer $c, Shop $shop) => [$c->name, $shop->invoiceDisplayName(), $about, $amount, $due, $c->ledgerUrl()]);
    }

    /**
     * One Services reminder: inside the 24-hour window as plain text, outside it
     * through its approved template. Throws when it can't go (not on WhatsApp
     * Messaging, no phone), so the caller leaves the manual link in place.
     */
    protected function serviceReminder(?int $customerId, int $shopId, NotificationType $type, \Illuminate\Database\Eloquent\Model $about, string $key, \Closure $textParams, \Closure $templateParams): CustomerNotification
    {
        $shop = Shop::findOrFail($shopId);
        $customer = ($customerId ? Customer::withoutGlobalScope(ShopScope::class)->find($customerId) : null)
            ?? throw new RuntimeException('There is no customer to remind.');
        $connection = $this->connectionFor($shop, $type);
        $contact = CustomerMessenger::contactForCustomer($customer, $connection)
            ?? throw new RuntimeException("{$customer->name} has no valid phone number.");

        return $this->messenger->deliver($connection, $contact, $type, $about, WhatsAppLanguage::t($contact, $key, $textParams($customer, $shop)), [], $key, $templateParams($customer, $shop));
    }

    public function paymentReminderPreview(Customer $customer, ?WhatsAppContact $contact = null): array
    {
        $statement = CustomerDuesStatement::for($customer);
        $items = $statement->items();
        $udhaar = $statement->udhaarBalance();
        $lines = [];

        $askedFor = 0.0;

        foreach ($items as $item) {
            $plan = $item['installments'] ?? null;

            if ($plan === null) {
                $askedFor += (float) $item['amountDue'];
                $lines[] = WhatsAppLanguage::t($contact, 'due.'.$item['source'], [
                    'label' => $item['label'],
                    'ref' => $item['reference'],
                    'amount' => self::money((float) $item['amountDue']),
                ]);
            } elseif ($plan['dueNow'] > 0) {
                // On instalments: ask for what has fallen due, not the whole balance.
                $askedFor += $plan['dueNow'];
                $lines[] = WhatsAppLanguage::t($contact, 'due.installment_due', [
                    'label' => $item['label'],
                    'ref' => $item['reference'],
                    'amount' => self::money($plan['dueNow']),
                    'left' => self::money((float) $item['amountDue']),
                ]);
            } elseif ($plan['next'] !== null) {
                $lines[] = WhatsAppLanguage::t($contact, 'due.installment_next', [
                    'label' => $item['label'],
                    'ref' => $item['reference'],
                    'amount' => self::money($plan['next']['left']),
                    'date' => $plan['next']['due_date']->format('d M Y'),
                ]);
            }
        }

        if ($udhaar > 0) {
            $lines[] = WhatsAppLanguage::t($contact, 'due.udhaar', ['amount' => self::money($udhaar)]);
        } elseif ($udhaar < 0) {
            $lines[] = WhatsAppLanguage::t($contact, 'due.udhaar_advance', ['amount' => self::money(abs($udhaar))]);
        }

        $total = $udhaar + $askedFor;
        $link = $customer->ledgerUrl();
        $canPay = PaymentGatewayConnection::activeFor($customer->shop_id) !== null;

        return [
            'lines' => $lines,
            'total' => $total,
            'link' => $link,
            'text' => WhatsAppLanguage::t($contact, 'reminder_intro', ['name' => $customer->name, 'shop' => Shop::find($customer->shop_id)?->invoiceDisplayName()])
                ."\n\n".collect($lines)->map(fn ($l) => '• '.$l)->implode("\n")
                ."\n\n".WhatsAppLanguage::t($contact, 'reminder_total', ['total' => self::money($total)])
                ."\n\n".WhatsAppLanguage::t($contact, $canPay ? 'reminder_link_pay' : 'reminder_link_view', ['link' => $link])
                ."\n\n".WhatsAppLanguage::t($contact, 'reminder_outro'),
        ];
    }

    public function lastReminder(Customer $customer): ?CustomerNotification
    {
        return CustomerNotification::withoutGlobalScope(ShopScope::class)
            ->where('customer_id', $customer->id)
            ->where('type', NotificationType::PaymentReminder->value)
            ->where('status', NotificationStatus::Sent->value)
            ->latest('sent_at')
            ->first();
    }

    public function paymentReminder(Customer $customer, ?int $userId): CustomerNotification
    {
        $last = $this->lastReminder($customer);

        if ($last !== null && $last->sent_at->gt(now()->subHours(self::REMINDER_COOLDOWN_HOURS))) {
            throw new RuntimeException("A reminder was already sent to {$customer->name} ".$last->sent_at->diffForHumans().'.');
        }

        // Only instalments not yet due: say so before anything else, rather than "nothing outstanding".
        if ($this->paymentReminderPreview($customer)['total'] <= 0 && CustomerDuesStatement::for($customer)->items()->contains(fn ($item) => isset($item['installments']))) {
            throw new RuntimeException("Nothing is due yet from {$customer->name}: their next instalment hasn't fallen due.");
        }

        $shop = Shop::findOrFail($customer->shop_id);
        $connection = $this->connectionFor($shop, NotificationType::PaymentReminder);
        $contact = CustomerMessenger::contactForCustomer($customer, $connection)
            ?? throw new RuntimeException("{$customer->name} has no valid phone number.");

        $preview = $this->paymentReminderPreview($customer, $contact);

        if ($preview['total'] <= 0) {
            throw new RuntimeException("{$customer->name} has nothing outstanding.");
        }

        $params = [$customer->name, $shop->invoiceDisplayName(), implode('; ', $preview['lines']), self::money($preview['total'])];

        // Outside WhatsApp's 24-hour window a template is needed: the one with the link once Meta has approved it.
        $withLink = TemplateManager::approved($connection, 'payment_reminder_link', WhatsAppLanguage::for($contact)) !== null;

        return $this->messenger->deliver(
            $connection, $contact, NotificationType::PaymentReminder, $customer,
            $preview['text'], [],
            $withLink ? 'payment_reminder_link' : 'payment_reminder', $withLink ? [...$params, $preview['link']] : $params,
            $userId,
        );
    }

    public function smsRemindersAvailable(): bool
    {
        return (bool) config('reminders.sms.enabled') && app(PlivoSms::class)->configured();
    }

    public function smsSentThisMonth(int $shopId): int
    {
        return CustomerNotification::withoutGlobalScope(ShopScope::class)
            ->where('shop_id', $shopId)
            ->where('delivery_mode', 'sms')
            ->where('status', NotificationStatus::Sent->value)
            ->where('sent_at', '>=', now()->startOfMonth())
            ->count();
    }

    /**
     * The same reminder by SMS, for customers without WhatsApp. Sent from the
     * platform's Plivo account, which costs real money per message, so it's
     * off unless switched on (config reminders.sms) and capped per shop per
     * month. Kept short enough for one SMS: the total and the ledger link.
     */
    public function paymentReminderSms(Customer $customer, ?int $userId): CustomerNotification
    {
        if (! $this->smsRemindersAvailable()) {
            throw new RuntimeException('SMS reminders aren\'t switched on.');
        }

        $last = $this->lastReminder($customer);

        if ($last !== null && $last->sent_at->gt(now()->subHours(self::REMINDER_COOLDOWN_HOURS))) {
            throw new RuntimeException("A reminder was already sent to {$customer->name} ".$last->sent_at->diffForHumans().'.');
        }

        if ($this->smsSentThisMonth($customer->shop_id) >= (int) config('reminders.sms.monthly_cap_per_shop')) {
            throw new RuntimeException('This month\'s SMS reminders are used up ('.config('reminders.sms.monthly_cap_per_shop').'). Send by WhatsApp, or wait for next month.');
        }

        if (! $customer->phone || ! PhoneNumber::isPakistaniMobile($customer->phone)) {
            throw new RuntimeException("{$customer->name} has no Pakistani mobile number.");
        }

        $preview = $this->paymentReminderPreview($customer);

        if ($preview['total'] <= 0) {
            throw new RuntimeException("{$customer->name} has nothing due right now.");
        }

        $shop = Shop::findOrFail($customer->shop_id);
        $canPay = PaymentGatewayConnection::activeFor($customer->shop_id) !== null;
        $text = self::smsText(mb_strimwidth($shop->invoiceDisplayName(), 0, 25, ''), mb_strimwidth($customer->name, 0, 20, ''), self::money($preview['total']), $preview['link'], $canPay);

        $notification = new CustomerNotification([
            'shop_id' => $customer->shop_id,
            'customer_id' => $customer->id,
            'type' => NotificationType::PaymentReminder,
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'delivery_mode' => 'sms',
            'body' => $text,
            'sent_by' => $userId,
        ]);

        try {
            $notification->wamid = app(PlivoSms::class)->send($customer->phone, $text) ?: null;
            $notification->status = NotificationStatus::Sent;
            $notification->sent_at = now();
        } catch (RuntimeException $e) {
            $notification->status = NotificationStatus::Failed;
            $notification->error = mb_substr($e->getMessage(), 0, 500);
        }

        $notification->save();

        return $notification;
    }

    /** Plain characters only, so it stays one SMS. */
    public static function smsText(string $shop, string $name, string $total, string $link, bool $canPay): string
    {
        $clean = fn (string $s) => trim(preg_replace('/[^A-Za-z0-9 .,&\-]/', '', $s) ?? '');

        return $clean($shop).': '.$clean($name).', Rs '.$total.' is due. '.($canPay ? 'See and pay' : 'See your account').': '.$link;
    }

    public function restock(RestockSubscription $subscription): CustomerNotification
    {
        $shop = Shop::findOrFail($subscription->shop_id);
        $product = Product::withoutGlobalScope(ShopScope::class)->findOrFail($subscription->product_id);
        $contact = WhatsAppContact::withoutGlobalScope(ShopScope::class)->findOrFail($subscription->whatsapp_contact_id);
        $price = self::money($product->currentSellingPrice(\App\Support\BranchStock::onlinePool((int) $shop->id)));

        return $this->messenger->deliver(
            $this->connectionFor($shop, NotificationType::RestockAlert), $contact, NotificationType::RestockAlert, $product,
            WhatsAppLanguage::t($contact, 'restock', ['name' => $product->name, 'shop' => $shop->invoiceDisplayName(), 'price' => $price]), [],
            'restock_alert', [$product->name, $shop->invoiceDisplayName(), $price],
        );
    }

    public function reviewRequest(WhatsAppOrder $order): CustomerNotification
    {
        $shop = Shop::findOrFail($order->shop_id);
        $contact = WhatsAppContact::withoutGlobalScope(ShopScope::class)->findOrFail($order->whatsapp_contact_id);
        $name = $contact->displayName();

        return $this->messenger->deliver(
            $this->connectionFor($shop, NotificationType::ReviewRequest), $contact, NotificationType::ReviewRequest, $order,
            WhatsAppLanguage::t($contact, 'review_request', ['name' => $name, 'order' => $order->orderNumber(), 'shop' => $shop->invoiceDisplayName()]),
            [
                'rate:5' => WhatsAppLanguage::t($contact, 'btn_review_great'),
                'rate:4' => WhatsAppLanguage::t($contact, 'btn_review_good'),
                'rate:2' => WhatsAppLanguage::t($contact, 'btn_review_bad'),
            ],
            'review_request', [$name, $order->orderNumber(), $shop->invoiceDisplayName()],
        );
    }

    /**
     * A delivered parcel's review request (O8, App\Actions\ParcelReviews): the same approved
     * review_request template and rating buttons as a WhatsApp order's, plus the feedback
     * page's link when the chat is open. Throws when the customer can't be messaged.
     */
    public function parcelReviewRequest(\App\Models\Shipment $shipment): CustomerNotification
    {
        $shop = Shop::findOrFail($shipment->shop_id);
        $connection = $this->connectionFor($shop, NotificationType::ReviewRequest);
        $customer = \App\Models\Customer::withoutGlobalScopes()->whereKey(\App\Models\Sale::withoutGlobalScopes()->whereKey($shipment->sale_id)->value('customer_id'))->first()
            ?? throw new RuntimeException('This parcel\'s sale has no customer to ask.');
        $contact = CustomerMessenger::contactForCustomer($customer, $connection)
            ?? throw new RuntimeException('This customer has no WhatsApp number.');
        $name = $contact->displayName();

        return $this->messenger->deliver(
            $connection, $contact, NotificationType::ReviewRequest, $shipment,
            WhatsAppLanguage::t($contact, 'review_request', ['name' => $name, 'order' => $shipment->reference, 'shop' => $shop->invoiceDisplayName()])."\n\n".\App\Actions\ParcelReviews::link($shipment),
            [
                'rate:5' => WhatsAppLanguage::t($contact, 'btn_review_great'),
                'rate:4' => WhatsAppLanguage::t($contact, 'btn_review_good'),
                'rate:2' => WhatsAppLanguage::t($contact, 'btn_review_bad'),
            ],
            'review_request', [$name, $shipment->reference, $shop->invoiceDisplayName()],
        );
    }

    protected function connectionFor(Shop $shop, NotificationType $type)
    {
        if (! $shop->{$type->feature()->column()}) {
            throw new RuntimeException($type->feature()->label().' is not enabled for this shop.');
        }

        return CustomerMessenger::whatsappConnection($shop->id)
            ?? throw new RuntimeException('WhatsApp is not connected for this shop.');
    }
}
