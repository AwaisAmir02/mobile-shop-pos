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
    /** Quotations and proforma invoices that become a sale, a sales order or (an agency's) a project. */
    case Quotations = 'quotations';
    /** An agency's client projects, billed milestone by milestone. */
    case Projects = 'projects';
    /** Monthly retainers that bill themselves on their day. */
    case Retainers = 'retainers';
    /** Income tax a client keeps back when paying an invoice, recorded against it with the certificate number. */
    case ClientWithholding = 'client_withholding';
    /** P2, importers: purchase orders in a foreign currency, shipments (LC, bill of lading, arrival) and landed cost spread into the batches. */
    case Imports = 'imports';
}
