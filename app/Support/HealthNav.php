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
            ['label' => 'Theatre', 'route' => 'theatre.index', 'icon' => 'calendar', 'group' => 'health', 'permission' => $desk, 'tool' => HealthTool::Theatre,
                'hint' => 'Operation bookings'],
            ['label' => 'Panel Claims', 'route' => 'claims.index', 'icon' => 'receipt', 'group' => 'health', 'permission' => $desk, 'tool' => HealthTool::PanelBilling,
                'hint' => 'Insurers, TPAs, Sehat Card'],
            ['label' => 'Health Setup', 'route' => 'health-setup.index', 'icon' => 'cog', 'group' => 'health', 'permission' => 'settings', 'tool' => HealthTool::Patients,
                'hint' => 'Doctors, tests, wards, privacy'],
        ];
    }
}
