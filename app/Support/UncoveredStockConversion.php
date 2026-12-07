<?php

namespace App\Support;

/**
 * The exact SQL that gives every product's stock a branch (Round B, B0): the
 * migration runs these same strings, and so can phpMyAdmin. Set the date first:
 *
 *     SET @go_live = '2026-12-30';
 *
 * then run each of STATEMENTS in order. Every one is safe to run again.
 *
 * Stock no batch covers (typed on the product form, quick-create or an import,
 * or old drift) becomes the product's opening batch at the Main branch: one row
 * per product with origin 'opening', no cost and no price of its own, so it is
 * valued, costed and sold exactly as that stock always was, at the product's
 * own cost and price, and after every received batch. Nothing in the ledger
 * moves: ProductStockBuilder counts an opening batch as the stock it replaces.
 *
 * A product whose batches already hold more than its stock (old drift the
 * other way) is left alone; stock:health lists it.
 *
 * Then every branch holding batch stock of a product gets one baseline row in
 * stock_movements (quantity 0, kind 'branch_opening') carrying that stock as
 * branch_balance_after, the point each branch's running balance counts from.
 *
 * Correlated subqueries and grouped derived tables only, so it runs on MySQL 5.7.
 */
final class UncoveredStockConversion
{
    /** A Main opening batch already there (a second run) takes whatever is uncovered now. */
    public const TOP_UP_SQL = <<<'SQL'
        UPDATE stock_ins o
        JOIN branches b ON b.id = o.branch_id AND b.is_main = 1
        JOIN products p ON p.id = o.product_id
        JOIN (SELECT product_id, SUM(quantity_remaining) AS held FROM stock_ins WHERE status <> 'cancelled' GROUP BY product_id) s ON s.product_id = o.product_id
        SET o.quantity = o.quantity + (p.stock_quantity - s.held),
            o.quantity_remaining = o.quantity_remaining + (p.stock_quantity - s.held),
            o.updated_at = NOW()
        WHERE o.origin = 'opening' AND o.status <> 'cancelled' AND p.stock_quantity > s.held
        SQL;

    /** Otherwise a new one at Main. */
    public const OPENING_SQL = <<<'SQL'
        INSERT INTO stock_ins (shop_id, branch_id, product_id, product_name, quantity, unit, quantity_remaining, payment_status, amount_paid, stock_date, note, status, origin, landed_cost, created_at, updated_at)
        SELECT p.shop_id, b.id, p.id, p.name,
               p.stock_quantity - COALESCE((SELECT SUM(s.quantity_remaining) FROM stock_ins s WHERE s.product_id = p.id AND s.status <> 'cancelled'), 0),
               p.unit,
               p.stock_quantity - COALESCE((SELECT SUM(s.quantity_remaining) FROM stock_ins s WHERE s.product_id = p.id AND s.status <> 'cancelled'), 0),
               'paid', 0, @go_live, 'Stock no batch covered, carried in at Main', 'active', 'opening', 0, NOW(), NOW()
        FROM products p
        JOIN branches b ON b.id = (SELECT m.id FROM branches m WHERE m.shop_id = p.shop_id AND m.is_main = 1 ORDER BY m.id LIMIT 1)
        WHERE p.stock_quantity > COALESCE((SELECT SUM(s.quantity_remaining) FROM stock_ins s WHERE s.product_id = p.id AND s.status <> 'cancelled'), 0)
          AND NOT EXISTS (SELECT 1 FROM stock_ins x WHERE x.product_id = p.id AND x.branch_id = b.id AND x.origin = 'opening' AND x.status <> 'cancelled')
        SQL;

    /** Where each branch's running balance starts: its batch stock of the product now. */
    public const BASELINE_SQL = <<<'SQL'
        INSERT INTO stock_movements (shop_id, branch_id, product_id, stock_in_id, quantity, balance_after, branch_balance_after, cost_price, kind, source_type, source_id, source_line_id, note, user_id, moved_on, created_at)
        SELECT p.shop_id, s.branch_id, p.id, NULL, 0, p.stock_quantity, s.held, NULL, 'branch_opening', 'App\\Models\\Product', p.id, NULL, 'Stock at this branch when per-branch tracking began', NULL, @go_live, NOW()
        FROM (SELECT product_id, branch_id, SUM(quantity_remaining) AS held FROM stock_ins WHERE status <> 'cancelled' AND branch_id IS NOT NULL AND product_id IS NOT NULL GROUP BY product_id, branch_id) s
        JOIN products p ON p.id = s.product_id
        WHERE s.held > 0
          AND NOT EXISTS (SELECT 1 FROM stock_movements m WHERE m.product_id = s.product_id AND m.branch_id = s.branch_id AND m.branch_balance_after IS NOT NULL)
        ORDER BY p.id, s.branch_id
        SQL;

    /** In order. */
    public const STATEMENTS = [self::TOP_UP_SQL, self::OPENING_SQL, self::BASELINE_SQL];
}
