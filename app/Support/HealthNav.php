<?php

namespace App\Support;

use App\Enums\HealthTool;
use App\Enums\ShopScreen;

/**
 * The Hospitals & Clinics links in the sidebar, kept here so the sidebar
 * stays one list of the other groups. Each is filtered like every other
 * link: its permission, then its tool (a clinic never sees the hospital
 * ones). Front-desk screens need health-desk, records need health-clinical.
 */
class HealthNav
{
    /** @return list<array<string, mixed>> */
    public static function links(): array
    {
        $desk = ShopScreen::HealthDesk->value;
        $clinical = ShopScreen::HealthClinical->value;

        return [
            ['label' => 'Patients', 'route' => 'patients.index', 'icon' => 'customers', 'group' => 'health', 'permission' => [$desk, $clinical], 'tool' => HealthTool::Patients,
                'hint' => 'Register, find, MR numbers', 'active' => ['patients.*']],
            ['label' => 'OPD', 'route' => 'opd.index', 'icon' => 'clipboard', 'group' => 'health', 'permission' => [$desk, $clinical], 'tool' => HealthTool::Opd,
                'hint' => 'Appointments and tokens', 'active' => ['opd.*', 'visits.*']],
            ['label' => 'Lab', 'route' => 'lab.index', 'icon' => 'chart', 'group' => 'health', 'permission' => $clinical, 'tool' => HealthTool::LabOrders,
                'hint' => 'Orders and results', 'active' => ['lab.*']],
            ['label' => 'Dispensary', 'route' => 'dispensary.index', 'icon' => 'cube', 'group' => 'health', 'permission' => $clinical, 'tool' => HealthTool::Dispensary,
                'hint' => 'Give out prescriptions'],
            ['label' => 'Beds', 'route' => 'wards.index', 'icon' => 'building', 'group' => 'health', 'permission' => $desk, 'tool' => HealthTool::Wards,
                'hint' => 'Bed board and admissions', 'active' => ['wards.*', 'admissions.*']],
            ['label' => 'Nursing', 'route' => 'nursing.index', 'icon' => 'clipboard', 'group' => 'health', 'permission' => $clinical, 'tool' => HealthTool::InpatientCharts,
                'hint' => 'Doses due, vitals, charts', 'active' => ['nursing.*']],
            ['label' => 'Emergency', 'route' => 'emergency.index', 'icon' => 'bell', 'group' => 'health', 'permission' => [$desk, $clinical], 'tool' => HealthTool::Emergency,
                'hint' => 'ER arrivals, triage, MLC', 'active' => ['emergency.*']],
            ['label' => 'Births & Deaths', 'route' => 'births-deaths.index', 'icon' => 'book', 'group' => 'health', 'permission' => $clinical, 'tool' => HealthTool::BirthsDeaths,
                'hint' => 'Statutory registers'],
            ['label' => 'Blood Bank', 'route' => 'blood-bank.index', 'icon' => 'layers', 'group' => 'health', 'permission' => $clinical, 'tool' => HealthTool::BloodBank,
                'hint' => 'Stock, donors, cross-match, issue', 'active' => ['blood-bank.*']],
            ['label' => 'CSSD', 'route' => 'cssd.index', 'icon' => 'sparkles', 'group' => 'health', 'permission' => [$desk, $clinical], 'tool' => HealthTool::Cssd,
                'hint' => 'Sterilizer loads and sets'],
            ['label' => 'Theatre', 'route' => 'theatre.index', 'icon' => 'calendar', 'group' => 'health', 'permission' => $desk, 'tool' => HealthTool::Theatre,
                'hint' => 'Operation bookings'],
            ['label' => 'Panel Claims', 'route' => 'claims.index', 'icon' => 'receipt', 'group' => 'health', 'permission' => $desk, 'tool' => HealthTool::PanelBilling,
                'hint' => 'Insurers, TPAs, Sehat Card'],
            ['label' => 'Health Setup', 'route' => 'health-setup.index', 'icon' => 'cog', 'group' => 'health', 'permission' => 'settings', 'tool' => HealthTool::Patients,
                'hint' => 'Doctors, tests, wards, privacy'],
        ];
    }
}
