<?php

namespace App\Support;

/**
 * The exact SQL that starts stock tracking in production (phpMyAdmin, or the
 * migration, which runs these same strings). Set the go-live date first:
 *
 *     SET @go_live = '2026-12-02';
 *
 * then run OPENING_SQL and TRACKED_FROM_SQL. Run them in the same maintenance
 * window as the new code: a sale between the backfill and the code going live
 * would change stock with no row, and the health check would flag that product.
 *
 * Each batch with stock left gets one Opening row (its own cost, its own
 * branch). Stock no batch covers (typed on the product before batches, an
 * import, or old drift) gets one more row per product, at the product's cost,
 * at the Main branch. Together they add up to products.stock_quantity exactly.
 * balance_after counts up within a product: the uncovered row first, then the
 * batches in id order. Correlated subqueries, not window functions, so it runs
 * on MySQL 5.7 too.
 *
 * Stock on a date before @go_live can't be answered: nothing recorded how it
 * changed before then (the Products form edited it with no trace), so the
 * report says so instead of working backwards.
 */
class StockMovementBackfill
{
    public const OPENING_SQL = <<<'SQL'
        INSERT INTO stock_movements (shop_id, branch_id, product_id, stock_in_id, quantity, balance_after, cost_price, kind, source_type, source_id, source_line_id, note, user_id, moved_on, created_at)
        SELECT o.shop_id, o.branch_id, o.product_id, o.stock_in_id, o.quantity, o.balance_after, o.cost_price, 'opening', o.source_type, o.source_id, NULL, 'Stock on hand when tracking started', NULL, @go_live, NOW()
        FROM (
            SELECT p.shop_id,
                   (SELECT b.id FROM branches b WHERE b.shop_id = p.shop_id AND b.is_main = 1 ORDER BY b.id LIMIT 1) AS branch_id,
                   p.id AS product_id, NULL AS stock_in_id,
                   p.stock_quantity - COALESCE((SELECT SUM(s.quantity_remaining) FROM stock_ins s WHERE s.product_id = p.id AND s.status <> 'cancelled' AND s.quantity_remaining > 0), 0) AS quantity,
                   p.stock_quantity - COALESCE((SELECT SUM(s.quantity_remaining) FROM stock_ins s WHERE s.product_id = p.id AND s.status <> 'cancelled' AND s.quantity_remaining > 0), 0) AS balance_after,
                   p.cost_price, 'App\\Models\\Product' AS source_type, p.id AS source_id, 0 AS sort_key
            FROM products p
            WHERE p.stock_quantity - COALESCE((SELECT SUM(s.quantity_remaining) FROM stock_ins s WHERE s.product_id = p.id AND s.status <> 'cancelled' AND s.quantity_remaining > 0), 0) <> 0
            UNION ALL
            SELECT s.shop_id, s.branch_id, s.product_id, s.id AS stock_in_id, s.quantity_remaining AS quantity,
                   p.stock_quantity
                     - COALESCE((SELECT SUM(a.quantity_remaining) FROM stock_ins a WHERE a.product_id = s.product_id AND a.status <> 'cancelled' AND a.quantity_remaining > 0), 0)
                     + (SELECT SUM(b.quantity_remaining) FROM stock_ins b WHERE b.product_id = s.product_id AND b.status <> 'cancelled' AND b.quantity_remaining > 0 AND b.id <= s.id) AS balance_after,
                   s.cost_price, 'App\\Models\\StockIn' AS source_type, s.id AS source_id, s.id AS sort_key
            FROM stock_ins s
            JOIN products p ON p.id = s.product_id
            WHERE s.status <> 'cancelled' AND s.quantity_remaining > 0
        ) o
        WHERE NOT EXISTS (SELECT 1 FROM stock_movements m WHERE m.product_id = o.product_id)
        ORDER BY o.product_id, o.sort_key
        SQL;

    /** Every existing shop's stock history starts on the go-live date; a later shop's on the day it opened. */
    public const TRACKED_FROM_SQL = <<<'SQL'
        UPDATE shops SET stock_tracked_from = @go_live WHERE stock_tracked_from IS NULL
        SQL;
}
