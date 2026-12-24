<?php

namespace App\Support\SiteIndustries;

use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;

/**
 * The Hospitals & Clinics pages of the marketing site, in SiteIndustries'
 * shapes: one group overview and a page per sub-type. Kept apart from
 * SiteIndustries only for its size; SiteIndustries merges them in.
 */
class HealthPages
{
    public const GROUP = 'hospitals-clinics';

    /** @return array<string, array<string, mixed>> */
    public static function group(): array
    {
        return [self::GROUP => [
            'group' => BusinessGroup::Health,
            'name' => 'Hospitals & Clinics',
            'seo_title' => 'Clinic & Hospital Management Software in Pakistan',
            'summary' => 'Patient registration, OPD tokens, visit notes and prescriptions, lab results and billing, with wards and admissions for hospitals.',
            'icon' => 'heart',
            'badge' => 'New',
            'notice' => 'New: clinic and hospital tools are built and tested, but no clinic has run its daily work on them yet, so we’ll set up your doctors and first patients with you. Panel and insurance claims are tracked here and sent to the insurer the way you send them today; HisabOKitab doesn’t connect to Sehat Card or any insurer.',
            'eyebrow' => 'Clinics & hospitals',
            'title' => 'Every patient’s record kept private, every bill accounted for',
            'lead' => 'Register the patient once, give them a token for their doctor, write the visit and the prescription, and bill it on the same account their family pays from.',
            'description' => 'Clinic and hospital software for Pakistan: patient registration with MR numbers, OPD tokens per doctor, visit notes, English and Urdu prescriptions, lab results, billing and doctor shares, plus wards and admissions.',
            'shared_title' => 'What every clinic and hospital gets',
            'items' => [
                ['id', 'Patient registration', 'An MR number, CNIC, the person who pays, and allergies and conditions pinned at the top of every visit.'],
                ['ticket', 'OPD tokens per doctor', 'Booked times and walk-in tokens on one board for each doctor, with a printed token slip.'],
                ['clipboard', 'Visit notes', 'Vitals, complaint, examination, diagnosis with its ICD-10 code, advice and a follow-up date.'],
                ['printer', 'Prescriptions', 'On your letterhead with the doctor’s registration number, dose times in English and Roman Urdu.'],
                ['receipt', 'Billing & doctor shares', 'The consultation and procedures on one bill, part payment or on account, and each doctor’s share worked out for payroll.'],
                ['lock', 'Private by design', 'Clinical records only for clinical staff, two-step sign-in, a doctor limited to their own patients, and a log of every view.'],
            ],
            'spotlights' => [
                ['No diagnosis in a message', 'A patient’s reminders name the clinic and the time only. A report opens on their link with a code sent to their own phone, and patients never get marketing or review requests.'],
            ],
            'related' => ['payroll', 'cash-balances', 'reports'],
        ]];
    }

    /** @return array<string, array<string, mixed>> */
    public static function pages(): array
    {
        return [
            'clinic' => [
                'group' => self::GROUP,
                'category' => BusinessCategory::Clinic,
                'name' => 'Clinics & Doctors’ Practices',
                'short' => 'Clinic',
                'seo_title' => 'Clinic Software Pakistan: OPD Tokens & Prescriptions',
                'summary' => 'OPD tokens, visit notes, English and Urdu prescriptions, lab results and billing for a doctor’s clinic or a polyclinic.',
                'icon' => 'heart',
                'eyebrow' => 'Clinics, family doctors & polyclinics',
                'title' => 'From the token to the prescription to the bill',
                'lead' => 'The front desk registers the patient and hands out the token. The doctor sees the queue, writes the visit and signs the prescription. The desk bills it, and the doctor’s share is worked out for you.',
                'description' => 'Clinic software for Pakistani doctors: patient registration, walk-in OPD tokens per doctor, visit notes with ICD-10, signed prescriptions in English and Urdu, lab results, billing and a patient results link.',
                'items' => [
                    ['id', 'Patients & MR numbers', 'Search by name, phone, MR number or CNIC. A child is registered on the parent’s account, so the family pays one balance.'],
                    ['ticket', 'Walk-in tokens', 'Each doctor’s tokens count from 1 every day, with a printed slip, and booked appointments sit on the same board.'],
                    ['calendar', 'Online booking', 'Patients book a time on your booking page; the desk links the booking to the patient when they arrive.'],
                    ['clipboard', 'The visit', 'Vitals, the doctor’s notes and the diagnosis with an ICD-10 code. Once signed it can’t be changed quietly: a correction sits beside the original.'],
                    ['printer', 'Prescriptions', 'Medicines with dose, how often, before or after food and for how many days, printed on your letterhead in English and Roman Urdu.'],
                    ['receipt', 'Bills & doctor shares', 'Consultation fee per doctor, procedures from your list, and the doctor’s percentage in Staff Earnings and payroll.'],
                    ['link', 'Results link', 'Patients open their own prescriptions and reports with a code sent to their own phone, never their family’s.'],
                    ['clipboard', 'Lab & radiology', 'On plans that include it: order tests, enter results with ranges and flags, attach an outside lab’s report and sign it.'],
                    ['box', 'Dispensary', 'On plans that include it: give out a signed prescription from your own stock, earliest expiry first.'],
                    ['shield', 'Panel claims', 'On plans that include it: track what each company, insurer or Sehat Card claim owes you and which papers went with it.'],
                    ['lock', 'Who sees what', 'Front desk and clinical permissions, doctors limited to their own patients, two-step sign-in, and a log of who opened each patient’s records.'],
                ],
                'spotlights' => [
                    ['Urdu on paper', 'Prescriptions print dose times in Roman Urdu (“Din mein teen baar, khanay ke baad”). Urdu script on the printout isn’t supported yet.'],
                    ['Claims are tracked, not sent', 'Panel and insurance claims are recorded here, with their status and papers, and their payment taken in like any other. Submitting the claim is still done with the insurer.'],
                ],
                'related' => ['payroll', 'cash-balances', 'reports'],
            ],
            'hospital' => [
                'group' => self::GROUP,
                'category' => BusinessCategory::Hospital,
                'name' => 'Hospitals',
                'short' => 'Hospital',
                'seo_title' => 'Hospital Management Software Pakistan: IPD & Billing',
                'summary' => 'Everything a clinic gets, plus departments, wards and beds, admissions with an advance and a running bill, discharge summaries and operation theatre bookings.',
                'icon' => 'building',
                'eyebrow' => 'Hospitals & nursing homes',
                'title' => 'Every bed, every admission and every rupee of the advance',
                'lead' => 'Admit the patient to a bed with an advance, add charges as they happen, and at discharge the room days are worked out and the advance comes off the final bill.',
                'description' => 'Hospital software for Pakistan: OPD and departments, ward and bed board, IPD admissions with advance and running bill, bed transfers, discharge summary, operation theatre bookings and packages.',
                'items' => [
                    ['building', 'Departments', 'OPD and admission revenue split by department, side by side.'],
                    ['home', 'Wards, rooms & beds', 'A bed board with what’s free, occupied, being cleaned or out of use, and each room’s daily rate.'],
                    ['id', 'Admissions', 'Admit to a bed with the attending doctor and an advance; move beds when needed, and each stay is charged at its own rate.'],
                    ['receipt', 'Running bill', 'Tests, procedures and medicines go on the admission as they happen, so the desk can tell the family where the bill stands.'],
                    ['wallet', 'Discharge', 'Room days are added, the advance comes off the oldest charges first, and what’s left is owed on the payer’s account.'],
                    ['printer', 'Discharge summary', 'Final diagnosis, course in hospital, procedures and discharge medicines, signed by the doctor and printed on your letterhead.'],
                    ['calendar', 'Operation theatre', 'Book a theatre with the surgeon and anaesthetist without clashes, and bill the procedure package once it’s done.'],
                    ['clipboard', 'Ward charts', 'Medicine orders and each dose given (MAR), vitals, an ICU chart and notes; an entry is struck out, never edited.'],
                    ['box', 'Ward supply', 'The dispensary sends each ward its patients’ ordered medicines, on the admission’s running bill.'],
                    ['bolt', 'Emergency & MLC', 'An ER register with triage colours, a bill for each arrival, and a medico-legal case register.'],
                    ['id', 'Births & deaths', 'Birth and death registers, with the birth slip and death certificate the family takes to the union council or NADRA.'],
                    ['heart', 'Blood bank', 'Donors and their screening, blood stock by group and component, cross-match and issue to a patient.'],
                    ['shield', 'Sterile supply (CSSD)', 'Sterilizer cycles and instrument sets, from a load’s indicators to the ward or theatre the pack goes to.'],
                    ['heart', 'And a clinic’s tools', 'OPD tokens, visit notes, prescriptions, lab results, the dispensary, panel claims and the patients’ results link.'],
                    ['lock', 'Records on a need-to-know basis', 'A hospital owner doesn’t see clinical records unless they switch it on, and that switch is logged too.'],
                ],
                'spotlights' => [
                    ['What it doesn’t do yet', 'The dispensary uses your one stock, not a separate store per ward.'],
                ],
                'related' => ['payroll', 'cash-balances', 'reports'],
            ],
        ];
    }
}
