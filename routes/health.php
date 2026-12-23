<?php

use App\Http\Controllers\HealthFileController;
use App\Http\Controllers\HealthPrintController;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

/*
 * Hospitals & Clinics, loaded inside the signed-in shop group of web.php.
 * shop.tool 404s unless the shop is a clinic or hospital with that tool on
 * its plan (App\Enums\HealthTool). Front-desk screens take health-desk or
 * health-clinical; clinical records take health-clinical only, and a doctor
 * limited to their own patients is checked again on each record
 * (App\Support\PatientScope).
 */
$desk = 'shop.access:health-desk,health-clinical';
$clinical = 'shop.access:health-clinical';

Volt::route('patients', 'patients.index')->name('patients.index')->middleware([$desk, 'shop.tool:patients']);
Volt::route('patients/{patient}', 'patients.show')->name('patients.show')->whereNumber('patient')->middleware([$desk, 'shop.tool:patients']);
Volt::route('patients/{patient}/records', 'patients.records')->name('patients.records')->whereNumber('patient')->middleware([$clinical, 'shop.tool:consultations']);
Volt::route('patients/{patient}/access-log', 'patients.access-log')->name('patients.access-log')->whereNumber('patient')->middleware([$desk, 'shop.tool:patients']);
Route::get('patients/{patient}/photo', [HealthFileController::class, 'photo'])->name('patients.photo')->whereNumber('patient')->middleware([$desk, 'shop.tool:patients']);

Volt::route('opd', 'opd.index')->name('opd.index')->middleware([$desk, 'shop.tool:opd']);
Volt::route('visits/{visit}', 'visits.show')->name('visits.show')->whereNumber('visit')->middleware([$clinical, 'shop.tool:consultations']);

Volt::route('lab', 'lab.index')->name('lab.index')->middleware([$clinical, 'shop.tool:lab_orders']);
Volt::route('lab/{order}', 'lab.show')->name('lab.show')->whereNumber('order')->middleware([$clinical, 'shop.tool:lab_orders']);
Route::get('lab/{order}/attachment', [HealthFileController::class, 'labAttachment'])->name('lab.attachment')->whereNumber('order')->middleware([$clinical, 'shop.tool:lab_orders']);

Volt::route('dispensary', 'dispensary.index')->name('dispensary.index')->middleware([$clinical, 'shop.tool:dispensary']);
Volt::route('claims', 'claims.index')->name('claims.index')->middleware([$desk, 'shop.tool:panel_billing']);

Volt::route('wards', 'wards.index')->name('wards.index')->middleware([$desk, 'shop.tool:wards']);
Volt::route('admissions/{admission}', 'admissions.show')->name('admissions.show')->whereNumber('admission')->middleware([$desk, 'shop.tool:admissions']);
Volt::route('theatre', 'theatre.index')->name('theatre.index')->middleware([$desk, 'shop.tool:theatre']);

Volt::route('health-setup', 'health-setup.index')->name('health-setup.index')->middleware(['shop.access:settings', 'shop.tool:patients']);
Volt::route('health-report', 'health-report.index')->name('health-report.index')->middleware(['shop.access:reports', 'shop.tool:patients']);

// Printouts (App\Services\*PdfService); each checks the record's own permission and is logged when it is clinical.
Route::get('health/print/{kind}/{id}', HealthPrintController::class)->name('health.print')->whereNumber('id')
    ->whereIn('kind', HealthPrintController::KINDS)->middleware([$desk, 'shop.tool:patients']);
