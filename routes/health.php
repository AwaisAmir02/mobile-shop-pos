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

// The inpatient chart (medicine orders and the MAR, vitals, notes) and the nursing station: clinical only.
Volt::route('admissions/{admission}/chart', 'admissions.chart')->name('admissions.chart')->whereNumber('admission')->middleware([$clinical, 'shop.tool:inpatient_charts']);
Volt::route('nursing', 'nursing.index')->name('nursing.index')->middleware([$clinical, 'shop.tool:inpatient_charts']);

// The ER register is the desk's too (logging arrivals); the MLC and birth and death registers are clinical.
Volt::route('emergency', 'emergency.index')->name('emergency.index')->middleware([$desk, 'shop.tool:emergency']);
Volt::route('emergency/mlc', 'emergency.mlc')->name('emergency.mlc')->middleware([$clinical, 'shop.tool:emergency']);
Volt::route('births-deaths', 'births-deaths.index')->name('births-deaths.index')->middleware([$clinical, 'shop.tool:births_deaths']);

// The blood bank holds donors' and patients' health data: clinical only. The sterile supply holds none: the desk's too.
Volt::route('blood-bank', 'blood-bank.index')->name('blood-bank.index')->middleware([$clinical, 'shop.tool:blood_bank']);
Volt::route('blood-bank/requests', 'blood-bank.requests')->name('blood-bank.requests')->middleware([$clinical, 'shop.tool:blood_bank']);
Volt::route('blood-bank/requests/{bloodRequest}', 'blood-bank.request')->name('blood-bank.request')->whereNumber('bloodRequest')
    ->middleware([$clinical, 'shop.tool:blood_bank']);
Volt::route('blood-bank/donations', 'blood-bank.donations')->name('blood-bank.donations')->middleware([$clinical, 'shop.tool:blood_bank']);
Volt::route('blood-bank/donors', 'blood-bank.donors')->name('blood-bank.donors')->middleware([$clinical, 'shop.tool:blood_bank']);
Volt::route('cssd', 'cssd.index')->name('cssd.index')->middleware([$desk, 'shop.tool:cssd']);

Volt::route('health-setup', 'health-setup.index')->name('health-setup.index')->middleware(['shop.access:settings', 'shop.tool:patients']);
Volt::route('health-report', 'health-report.index')->name('health-report.index')->middleware(['shop.access:reports', 'shop.tool:patients']);

// Printouts (App\Services\*PdfService); each checks the record's own permission and is logged when it is clinical.
Route::get('health/print/{kind}/{id}', HealthPrintController::class)->name('health.print')->whereNumber('id')
    ->whereIn('kind', HealthPrintController::KINDS)->middleware([$desk, 'shop.tool:patients']);
