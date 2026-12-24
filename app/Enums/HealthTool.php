<?php

namespace App\Enums;

/**
 * The tools a clinic or hospital uses (Hospitals & Clinics group), the
 * EducationTool pattern: which sub-type gets which is decided in one place,
 * BusinessCategory::healthTools(). A shop asks with Shop::usesTool(), and a
 * screen behind one is routed with the shop.tool middleware (404 without it).
 *
 * Values are shared with the other tool enums in the shop.tool middleware,
 * so no value may repeat across them.
 */
enum HealthTool: string
{
    /** Patient registration: MR numbers, the payer account, CNIC, allergies and conditions. */
    case Patients = 'patients';
    /** Doctors' appointments and the OPD walk-in queue, with a token per doctor per day. */
    case Opd = 'opd';
    /** The consultation record (vitals, examination, diagnosis with its ICD-10 code) and prescriptions. */
    case Consultations = 'consultations';
    /** The patient's own link: prescriptions and reports behind a one-time code to their phone. */
    case ResultsLink = 'results_link';
    /** Lab and radiology orders, parameter results against reference ranges, outside reports attached. */
    case LabOrders = 'lab_orders';
    /** The in-house dispensary: medicines kept in stock (soonest expiry first) and prescriptions dispensed from it. */
    case Dispensary = 'dispensary';
    /** Panel and insurance billing: which insurer, TPA or Sehat Card pays, and each claim's status and papers. */
    case PanelBilling = 'panel_billing';
    /** Hospital: departments, each with its own OPD and IPD revenue. */
    case Departments = 'departments';
    /** Hospital: wards, rooms and beds on a bed board, with room rates. */
    case Wards = 'wards';
    /** Hospital: admissions, the advance, the running bill and discharge with its summary. */
    case Admissions = 'admissions';
    /** Hospital: operation theatre bookings and fixed-price procedure packages. */
    case Theatre = 'theatre';
    /** Hospital: an admission's chart: medicine orders and the doses given (MAR), vitals with an ICU chart, and dated notes. */
    case InpatientCharts = 'inpatient_charts';
    /** Hospital: the emergency room's arrivals with triage and what happened next, and the medico-legal (MLC) register. */
    case Emergency = 'emergency';
    /** Hospital: the birth and death registers, with the birth slip and death certificate to print. */
    case BirthsDeaths = 'births_deaths';
    /** Hospital: its own blood bank: donors, donations with grouping and screening, stock by group, requests, cross-match, issue and reactions. */
    case BloodBank = 'blood_bank';
    /** Hospital: the sterile supply department: instrument sets, sterilizer cycles and where each sterile pack went. */
    case Cssd = 'cssd';

    /** @return list<self> what only a hospital has; a clinic's plans never list these */
    public static function hospitalOnly(): array
    {
        return [self::Departments, self::Wards, self::Admissions, self::Theatre, self::InpatientCharts, self::Emergency, self::BirthsDeaths,
            self::BloodBank, self::Cssd];
    }
}
