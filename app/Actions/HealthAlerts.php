<?php

namespace App\Actions;

use App\Enums\AppointmentStatus;
use App\Enums\HealthTool;
use App\Enums\LabOrderStatus;
use App\Enums\NotificationStatus;
use App\Enums\NotificationType;
use App\Models\Appointment;
use App\Models\CustomerNotification;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Shop;
use App\Services\WhatsApp\CustomerMessenger;
use App\Services\WhatsApp\WhatsAppLanguage;
use App\Support\PatientAccess;
use App\Support\PatientLinkView;
use Illuminate\Support\Collection;
use RuntimeException;
use Throwable;

/**
 * The only two WhatsApp messages a clinic or hospital sends a patient, both
 * automatic, once each, by health:alerts:
 *
 * - an appointment coming up (health_appointment_reminder): the clinic and
 *   the time, never the doctor, whose specialty can say what it is about;
 * - a signed lab report ready on the link (health_record_ready): never the
 *   test's name or its result. Only where the plan has the results link, and
 *   never for a report the link wouldn't show (a private visit's).
 *
 * To the patient's own phone, or a minor's guardian (PatientAccess), never a
 * payer who isn't the patient. SchoolAlerts' pattern otherwise: Customer
 * Messages on and connected, patient messages not switched off
 * (shops.health_alerts_enabled), marked before sending so a failure is never
 * retried in a loop. No review request, broadcast or marketing ever goes to
 * a patient (docs/patient-data.md).
 */
class HealthAlerts
{
    /** A report signed longer ago than this isn't announced (the alerts turned on later). */
    public const READY_DAYS = 3;

    /** @return array{reminders: int, ready: int} sent */
    public static function sendDue(int $limit = 200): array
    {
        $sent = ['reminders' => 0, 'ready' => 0];

        foreach (self::dueReminders($limit) as $appointment) {
            $appointment->forceFill(['reminded_at' => now()])->save();
            $when = $appointment->starts_at->copy()->timezone('Asia/Karachi')->format('D d M \a\t g:i A');
            $sent['reminders'] += self::attempt(fn () => self::send($appointment->patient, NotificationType::PatientReminder, $appointment,
                'health_appointment_reminder', ['when' => $when], [$when]));
        }

        foreach (self::dueReports($limit) as $order) {
            $order->forceFill(['notified_at' => now()])->save();
            $link = $order->patient->payer?->ledgerUrl();
            $sent['ready'] += self::attempt(fn () => $link === null ? throw new RuntimeException('No link.')
                : self::send($order->patient, NotificationType::RecordReady, $order, 'health_record_ready', ['link' => $link], [$link]));
        }

        return $sent;
    }

    /** @return Collection<int, Appointment> booked for a patient in the next day, not yet reminded */
    public static function dueReminders(int $limit = 200): Collection
    {
        return Appointment::withoutGlobalScopes()
            ->with(['patient' => fn ($q) => $q->withoutGlobalScopes()->with(['payer' => fn ($p) => $p->withoutGlobalScopes()])])
            ->whereIn('shop_id', self::shopIds(HealthTool::Opd))
            ->where('status', AppointmentStatus::Booked->value)
            ->whereNotNull('patient_id')
            ->whereNull('reminded_at')
            ->whereBetween('starts_at', [now()->addHour(), now()->addDay()])
            ->orderBy('starts_at')
            ->limit($limit)
            ->get();
    }

    /** @return Collection<int, LabOrder> signed lately, shown on the link, not yet announced */
    public static function dueReports(int $limit = 200): Collection
    {
        $shopIds = array_intersect(self::shopIds(HealthTool::LabOrders), self::shopIds(HealthTool::ResultsLink));

        return LabOrder::withoutGlobalScopes()
            ->with(['patient' => fn ($q) => $q->withoutGlobalScopes()->with(['payer' => fn ($p) => $p->withoutGlobalScopes()])])
            ->whereIn('shop_id', $shopIds)
            ->where('status', LabOrderStatus::Done->value)
            ->whereNull('notified_at')
            ->where('signed_at', '>=', now()->subDays(self::READY_DAYS))
            ->orderBy('signed_at')
            ->limit($limit)
            ->get()
            ->filter(fn (LabOrder $order) => PatientLinkView::reports($order->patient)->whereKey($order->id)->exists())
            ->values();
    }

    protected static function send(Patient $patient, NotificationType $type, Appointment|LabOrder $about, string $key, array $text, array $params): CustomerNotification
    {
        $shop = Shop::findOrFail($patient->shop_id);
        $connection = CustomerMessenger::whatsappConnection($shop->id) ?? throw new RuntimeException('WhatsApp is not connected for this shop.');
        $minor = $patient->isMinor();
        $name = $minor ? (string) $patient->payer?->name : $patient->name;
        $contact = CustomerMessenger::contactForPhone($connection, PatientAccess::destination($patient), $name)
            ?? throw new RuntimeException('There is no phone of the patient\'s own to send to.');
        $replace = ['name' => $name, 'shop' => $shop->invoiceDisplayName()] + $text;

        $notification = app(CustomerMessenger::class)->deliver($connection, $contact, $type, $about, WhatsAppLanguage::t($contact, $key, $replace), [],
            $key, [$name, $shop->invoiceDisplayName(), ...$params]);

        if ($notification->status === NotificationStatus::Failed) {
            throw new RuntimeException($notification->error ?? 'The message could not be sent.');
        }

        return $notification;
    }

    protected static function attempt(callable $send): int
    {
        try {
            $send();

            return 1;
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** @return list<int> */
    protected static function shopIds(HealthTool $tool): array
    {
        return Shop::query()
            ->where('whatsapp_messaging_enabled', true)
            ->where('health_alerts_enabled', true)
            ->open()
            ->whereNotNull('business_category')
            ->get(Shop::TOOL_COLUMNS)
            ->filter(fn (Shop $shop) => $shop->isHealth() && $shop->usesTool($tool))
            ->pluck('id')
            ->all();
    }
}
