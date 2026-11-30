<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Food group P1 (restaurant, home kitchen, bakery & sweets): kitchen stations,
 * the menu with its add-ons, deals and recipes, tables, open orders and their
 * lines, ingredients used (with any shortfall), bakery production runs, cake
 * pre-orders and the tips payroll locks. Plus the shop's tax, service charge,
 * dine-in and tips settings, and the bill's service charge, tax and tip.
 *
 * Every new column on an existing table is blank or defaulted to nothing
 * (0 / false), so existing rows, shops and bills read as before. The tax
 * columns are the shop's own rates only: nothing here talks to a tax
 * authority.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kitchen_stations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('menu_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // Where this category's items are cooked, unless an item says otherwise.
            $table->foreignId('kitchen_station_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('kitchen_station_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->decimal('price', 12, 2)->default(0);
            // A deal ("2 burgers + drink") is a menu item made of other items (deal_items).
            $table->boolean('is_deal')->default(false);
            // The shop's own words about allergens, shown as theirs. Never verified by anyone.
            $table->string('allergen_note', 255)->nullable();
            // Off for the rest of the day when it runs out ("86").
            $table->boolean('is_available')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['shop_id', 'is_active']);
        });

        // Sizes and add-ons: "Size" (pick 1), "Extras" (pick up to 3).
        Schema::create('modifier_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedTinyInteger('min_choices')->default(0);
            $table->unsignedTinyInteger('max_choices')->default(1);
            $table->timestamps();
        });

        Schema::create('modifier_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('modifier_group_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // Added to the item's price; 0 for "no onion".
            $table->decimal('price', 10, 2)->default(0);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('menu_item_modifier_group', function (Blueprint $table) {
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('modifier_group_id')->constrained()->cascadeOnDelete();
            $table->primary(['menu_item_id', 'modifier_group_id']);
        });

        // What one of something takes from stock: a menu item, an add-on, or (bakery) one unit of a finished product.
        Schema::create('recipe_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('recipeable_type', 30);
            $table->unsignedBigInteger('recipeable_id');
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->timestamps();

            $table->index(['recipeable_type', 'recipeable_id']);
        });

        Schema::create('deal_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deal_id')->constrained('menu_items')->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->timestamps();
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 30);
            $table->string('area', 40)->nullable();
            $table->unsignedTinyInteger('seats')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('food_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // The token called out at the counter: 1, 2, 3… each day.
            $table->unsignedInteger('number');
            $table->date('order_date');
            $table->string('order_type', 20);
            $table->foreignId('dining_table_id')->nullable()->constrained()->nullOnDelete();
            // The waiter or staff member who took it: tips on its bills are theirs.
            $table->foreignId('waiter_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('guests')->nullable();
            $table->string('status', 20)->default('open');
            $table->string('note', 255)->nullable();
            $table->string('delivery_name', 100)->nullable();
            $table->string('delivery_phone', 20)->nullable();
            $table->string('delivery_address', 300)->nullable();
            $table->decimal('delivery_charge', 12, 2)->default(0);
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('billed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
            $table->unique(['shop_id', 'order_date', 'number']);
        });

        Schema::create('food_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('food_order_id')->constrained()->cascadeOnDelete();
            // A menu item, or a product sold as it is (a cold drink from stock).
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 150);
            // Whole for menu items; a product sold by weight (mithai by the kg) may be fractional.
            $table->decimal('quantity', 12, 3);
            // The item's price with its add-ons, for one.
            $table->decimal('unit_price', 12, 2);
            // [{option_id, group, name, price}] as chosen, so a later menu change can't alter it.
            $table->json('modifiers')->nullable();
            $table->string('note', 150)->nullable();
            $table->foreignId('kitchen_station_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('kot_number')->nullable();
            $table->string('status', 10)->default('new');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 150)->nullable();
            // The bill (share) it went on.
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });

        // Ingredients a bill or a production run took from stock, batch by batch, and any shortfall.
        Schema::create('food_ingredient_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('production_run_id')->nullable()->index();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_in_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('cost_price', 12, 2)->nullable();
            // Wanted by the recipe but not in stock: never taken, valued at the last cost for the variance report.
            $table->boolean('shortfall')->default(false);
            $table->date('used_on');
            $table->timestamps();

            $table->index(['shop_id', 'used_on']);
        });

        Schema::create('production_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->date('made_on');
            $table->date('expiry_date')->nullable();
            // What the ingredients taken from stock cost; the finished batch carries it.
            $table->decimal('total_cost', 12, 2)->default(0);
            // Ingredients the recipe wanted that weren't in stock, at their last cost (not in total_cost).
            $table->decimal('shortfall_cost', 12, 2)->default(0);
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('active');
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
        });

        Schema::table('food_ingredient_uses', fn (Blueprint $table) => $table->foreign('production_run_id')->references('id')->on('production_runs')->cascadeOnDelete());

        Schema::create('cake_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('size', 60);
            $table->string('flavour', 60);
            $table->string('message', 120)->nullable();
            $table->string('design_note', 255)->nullable();
            $table->dateTime('pickup_at');
            $table->decimal('price', 12, 2);
            // The advance taken, held as a customer deposit until the cake is collected.
            $table->foreignId('customer_deposit_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('booked');
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'status', 'pickup_at']);
        });

        Schema::create('tip_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payslip_id')->unique()->constrained()->cascadeOnDelete();
            $table->date('period');
            $table->decimal('computed', 12, 2);
            $table->decimal('adjustment', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::table('shops', function (Blueprint $table) {
            // A restaurant that seats people; off = counter only (fast food, juice corner, stall).
            $table->boolean('food_dine_in')->default(true);
            $table->boolean('food_tax_enabled')->default(false);
            // A label for the bill ("PRA", "SRB"), the shop's own reference. Nothing is sent anywhere.
            $table->string('food_tax_authority', 60)->nullable();
            $table->decimal('food_tax_cash_rate', 5, 2)->default(0);
            $table->decimal('food_tax_card_rate', 5, 2)->default(0);
            $table->boolean('food_tax_inclusive')->default(false);
            // 0 = off. Applied only to the order types listed.
            $table->decimal('food_service_charge_percent', 5, 2)->default(0);
            $table->json('food_service_charge_types')->nullable();
            $table->boolean('food_tips_enabled')->default(true);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('service_charge', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->boolean('tax_inclusive')->default(false);
            $table->decimal('tip_amount', 12, 2)->default(0);
            $table->foreignId('tip_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('food_order_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('food_order_item_id')->nullable()->constrained()->nullOnDelete();
            // A recipe line's exact cost (what its ingredients took from the batches); null on every other line.
            $table->decimal('line_cost', 12, 2)->nullable();
        });

        Schema::table('payslips', fn (Blueprint $table) => $table->decimal('tips_paid', 12, 2)->default(0));
        Schema::table('shipments', fn (Blueprint $table) => $table->foreignId('rider_id')->nullable()->constrained('employees')->nullOnDelete());
        Schema::table('stock_ins', fn (Blueprint $table) => $table->foreignId('production_run_id')->nullable()->constrained()->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('stock_ins', fn (Blueprint $table) => $table->dropConstrainedForeignId('production_run_id'));
        Schema::table('shipments', fn (Blueprint $table) => $table->dropConstrainedForeignId('rider_id'));
        Schema::table('payslips', fn (Blueprint $table) => $table->dropColumn('tips_paid'));
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('menu_item_id');
            $table->dropConstrainedForeignId('food_order_item_id');
            $table->dropColumn('line_cost');
        });
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tip_employee_id');
            $table->dropConstrainedForeignId('food_order_id');
            $table->dropColumn(['service_charge', 'tax_amount', 'tax_rate', 'tax_inclusive', 'tip_amount']);
        });
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['food_dine_in', 'food_tax_enabled', 'food_tax_authority', 'food_tax_cash_rate', 'food_tax_card_rate', 'food_tax_inclusive', 'food_service_charge_percent', 'food_service_charge_types', 'food_tips_enabled']));
        Schema::table('food_ingredient_uses', fn (Blueprint $table) => $table->dropForeign(['production_run_id']));

        foreach (['tip_locks', 'cake_orders', 'production_runs', 'food_ingredient_uses', 'food_order_items', 'food_orders', 'dining_tables', 'deal_items', 'recipe_lines', 'menu_item_modifier_group', 'modifier_options', 'modifier_groups', 'menu_items', 'menu_categories', 'kitchen_stations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
