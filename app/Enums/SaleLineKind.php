<?php

namespace App\Enums;

/**
 * What one line of a sale is. Every line before the Services round is a
 * product; the rest come from App\Actions\ServiceLines and never touch stock.
 */
enum SaleLineKind: string
{
    /** Goods from stock (the only kind there was before). */
    case Product = 'product';
    /** A service off the menu (a haircut, labour on a job), with who did it. */
    case Service = 'service';
    /** A membership or package bought on this bill; the Membership is made from it. */
    case Membership = 'membership';
    /** A session taken out of a package bought earlier: no charge on this bill. */
    case Package = 'package';
    /** A school fee on a fee voucher (Education group): a head for a month, for one child (student_id). */
    case Fee = 'fee';
    /**
     * A menu item on a food bill (Food group), or a cake order: not stock itself; its recipe's
     * ingredients are taken when it is billed (App\Actions\Recipes) and line_cost holds what they cost.
     */
    case Menu = 'menu';
    /**
     * A line billed by its description alone (Company group): a quoted line with no product,
     * a project milestone or a month of a retainer. Not stock; booked as service sales.
     */
    case Custom = 'custom';
    /** A doctor's consultation fee on a visit bill (Hospitals & Clinics), with the doctor as who did it. Booked as service sales. */
    case Consultation = 'consultation';

    public function label(): string
    {
        return match ($this) {
            self::Product => 'Product',
            self::Service => 'Service',
            self::Membership => 'Membership',
            self::Package => 'From package',
            self::Fee => 'Fee',
            self::Menu => 'Menu item',
            self::Custom => 'Billed item',
            self::Consultation => 'Consultation',
        };
    }

    /** Only a product takes stock, can be edited on the sale, or comes back into stock on a return. */
    public function isProduct(): bool
    {
        return $this === self::Product;
    }

    /** Returned for money without restocking. Memberships, package sessions and fees are undone by cancelling the sale (fees: by reissuing the voucher). */
    public function isReturnable(): bool
    {
        return $this === self::Product || $this === self::Service;
    }
}
