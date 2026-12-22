<?php

namespace App\Enums;

/**
 * The tools a company uses (Company group P1), the FoodTool pattern: which
 * sub-type gets which is decided in one place, BusinessCategory::companyTools(),
 * and a manufacturer that also imports (business_addons) gets both lists. A
 * shop asks with Shop::usesTool(), and a screen behind one is routed with the
 * shop.tool middleware (404 without it).
 *
 * Values are shared with the other tool enums in the shop.tool middleware,
 * so no value may repeat across them. FoodTool::Production already owns
 * 'production': a manufacturer reaches the same Production screen through
 * Manufacturing, which also makes a run refuse when materials are short.
 */
enum CompanyTool: string
{
    /** Production from a bill of materials (the shared Production screen), refused when materials are short, with labour and overhead per unit. */
    case Manufacturing = 'manufacturing';
    /** A factory's planning, on top of Manufacturing: parts worked out down every level (App\Actions\ProductionPlans) and the work order schedule (App\Actions\WorkOrderSchedule). */
    case ProductionPlanning = 'production_planning';
    case Warehouse = 'warehouse';
    /** Inspection plans, inspections on arrival and when made, and the quality problem log (App\Actions\Inspections). */
    case Quality = 'quality';
    /** Work centres, routings and load against capacity (App\Actions\CapacityLoad), on top of Manufacturing and Production planning. */
    case Capacity = 'capacity';
    /** Preventive schedules, maintenance jobs with downtime and spare parts, on the work centre register (App\Actions\MaintenanceJobs). */
    case Maintenance = 'maintenance';
    /** Quotations and proforma invoices that become a sale, a sales order or (an agency's) a project. */
    case Quotations = 'quotations';
    /** An agency's proposals (scope of work), accepted by the client on a private link and then started as a project (App\Actions\Proposals). */
    case Proposals = 'proposals';
    /** Files and links handed over on an agency's projects, approved by the client (App\Actions\Deliverables). */
    case Deliverables = 'deliverables';
    /** An agency's clients sign in to see their projects, deliverables and invoices, and approve (App\Actions\ClientAccess). */
    case ClientPortal = 'client_portal';
    /** An agency's client projects, billed milestone by milestone. */
    case Projects = 'projects';
    /** An agency's task board: who does what on a project, by when (App\Actions\ProjectTasks). Works on top of Projects. */
    case Tasks = 'project_tasks';
    /** Monthly retainers that bill themselves on their day. */
    case Retainers = 'retainers';
    /** Income tax a client keeps back when paying an invoice, recorded against it with the certificate number. */
    case ClientWithholding = 'client_withholding';
    /** P2, importers: purchase orders in a foreign currency, shipments (LC, bill of lading, arrival) and landed cost spread into the batches. */
    case Imports = 'imports';
}
