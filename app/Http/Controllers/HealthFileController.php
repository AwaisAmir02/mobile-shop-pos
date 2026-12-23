<?php

namespace App\Http\Controllers;

use App\Actions\LabOrders;
use App\Actions\Patients;
use App\Enums\AccessAction;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Support\AuditTrail;
use App\Support\PatientScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A patient's photo and a test's attached report: private files, never cached, each behind its own permission. */
class HealthFileController extends Controller
{
    protected const HEADERS = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];

    public function photo(Patient $patient): StreamedResponse
    {
        $disk = Storage::disk(Patients::PHOTO_DISK);
        abort_if($patient->photo_path === null || ! $disk->exists($patient->photo_path), 404);

        return $disk->response($patient->photo_path, $patient->mr_no.'.'.pathinfo($patient->photo_path, PATHINFO_EXTENSION), self::HEADERS);
    }

    public function labAttachment(Request $request, LabOrder $order): StreamedResponse
    {
        abort_unless(PatientScope::allows($request->user(), Patient::findOrFail($order->patient_id)), 404);
        $disk = Storage::disk(LabOrders::DISK);
        abort_if($order->attachment_path === null || ! $disk->exists($order->attachment_path), 404);
        AuditTrail::record($order, AccessAction::Viewed, 'Attached report', $request->user());

        return $disk->response($order->attachment_path, (string) $order->attachment_name, self::HEADERS);
    }
}
