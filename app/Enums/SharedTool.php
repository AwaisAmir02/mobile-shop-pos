<?php

namespace App\Enums;

/**
 * Tools that belong to no single business group: each is switched on for a
 * hand-picked set of sub-types across groups (CRM/ERP investigation,
 * 2026-12-07). Which sub-type gets which is decided in one place,
 * BusinessCategory::sharedTools(); a few sub-types may switch one on for
 * themselves (BusinessCategory::optionalSharedTools(), the shop's own
 * switch). A shop asks with Shop::usesTool(), and a screen behind one is
 * routed with the shop.tool middleware (404 without it).
 *
 * Values are shared with the other tool enums in the shop.tool middleware,
 * so no value may repeat across them.
 */
enum SharedTool: string
{
    /** People who asked before buying: who, what about, who follows up and when, until won (the group's first document) or lost. */
    case Enquiries = 'enquiries';

    /**
     * What to buy next, and from whom (App\Actions\PurchaseSuggestions): stock at or below its
     * reorder level, plus what booked orders, confirmed catering events and open work orders
     * still need, less what is already on order. Turned into a purchase order on the usual form.
     */
    case PurchaseSuggestions = 'purchase_suggestions';

    /**
     * Staff leave (App\Actions\Leaves): the shop's own kinds of leave, yearly days, requests and
     * approvals. Every sub-type has staff, so every one has it; its plan row lets a plan leave it out.
     */
    case StaffLeave = 'staff_leave';
}
