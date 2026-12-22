<?php

namespace App\Enums;

use App\Models\Customer;
use App\Models\Membership;
use App\Models\Proposal;
use App\Models\Quotation;
use App\Models\Student;

/**
 * What a won enquiry became: the business's own first document, never a new
 * one (App\Actions\Enquiries::outcomeFor picks it per shop). Stored on the
 * enquiry with the document's id, the RecipeOwner pattern, so no class
 * names are written to the database.
 */
enum EnquiryOutcome: string
{
    /** A company: a quotation (or proforma invoice) for the new customer. */
    case Quotation = 'quotation';
    /** An agency: a proposal the client accepted (it is won then, not when the proposal is written). */
    case Proposal = 'proposal';
    /** A school, college or academy: the child admitted. */
    case Student = 'student';
    /** A gym or trainer that switched enquiries on: a membership sold on the bill. */
    case Membership = 'membership';
    /** A distributor: a new shop (customer) on a delivery route. */
    case RouteCustomer = 'route_customer';

    /** The button that converts an open enquiry. */
    public function actionLabel(): string
    {
        return match ($this) {
            self::Quotation => 'Make quotation',
            self::Proposal => 'Make proposal',
            self::Student => 'Admit student',
            self::Membership => 'Sell membership',
            self::RouteCustomer => 'Add to a route',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Quotation => 'Quotation',
            self::Proposal => 'Proposal',
            self::Student => 'Student',
            self::Membership => 'Membership',
            self::RouteCustomer => 'Customer on a route',
        };
    }

    /** @return class-string<\Illuminate\Database\Eloquent\Model> */
    public function modelClass(): string
    {
        return match ($this) {
            self::Quotation => Quotation::class,
            self::Proposal => Proposal::class,
            self::Student => Student::class,
            self::Membership => Membership::class,
            self::RouteCustomer => Customer::class,
        };
    }
}
