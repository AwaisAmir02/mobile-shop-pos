<?php

namespace Tests\Feature;

use App\Enums\RecordStatus;
use App\Models\Branch;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Sale::owing() / owedByCustomer() under MySQL strict mode. They used a
 * HAVING on the withSum() aliases with no GROUP BY, which ONLY_FULL_GROUP_BY
 * refuses on production; strict mode was switched off to get round it, and
 * that also let negative stock into the database. The test is now a WHERE
 * over the same sums, and these tests pin that it picks the same sales.
 */
class SaleOwingScopeTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Ali Mobiles']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->actingAs($this->owner);
    }

    protected function sale(float $total): Sale
    {
        return Sale::create(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'subtotal' => $total, 'discount_amount' => 0, 'total' => $total]);
    }

    protected function pay(Sale $sale, float $amount): void
    {
        SalePayment::create(['shop_id' => $this->shop->id, 'sale_id' => $sale->id, 'user_id' => $this->owner->id, 'amount' => $amount, 'payment_date' => now()->toDateString(), 'payment_method' => 'cash']);
    }

    protected function returned(Sale $sale, float $dueReduction, array $attributes = []): SaleReturn
    {
        return SaleReturn::create($attributes + ['shop_id' => $this->shop->id, 'sale_id' => $sale->id, 'user_id' => $this->owner->id, 'return_date' => now()->toDateString(), 'value_total' => $dueReduction, 'due_reduction' => $dueReduction]);
    }

    /**
     * One sale per case, named for what it should do.
     *
     * @return array<string, Sale>
     */
    protected function matrix(): array
    {
        $cases = [
            'unpaid' => $this->sale(1000),
            'part paid' => $this->sale(1000),
            'fully paid' => $this->sale(1000),
            'overpaid' => $this->sale(1000),
            'paid in two parts' => $this->sale(1000),
            'return clears the rest' => $this->sale(1000),
            'return leaves some' => $this->sale(1000),
            'cancelled return still owes' => $this->sale(1000),
            'return in another branch clears it' => $this->sale(1000),
            'a paisa left' => $this->sale(1000.01),
            'zero total' => $this->sale(0),
        ];

        $this->pay($cases['part paid'], 400);
        $this->pay($cases['fully paid'], 1000);
        $this->pay($cases['overpaid'], 1200);
        $this->pay($cases['paid in two parts'], 600);
        $this->pay($cases['paid in two parts'], 400);
        $this->pay($cases['return clears the rest'], 700);
        $this->returned($cases['return clears the rest'], 300);
        $this->returned($cases['return leaves some'], 300);
        $this->returned($cases['cancelled return still owes'], 1000, ['status' => RecordStatus::Cancelled->value]);
        $branch = Branch::create(['shop_id' => $this->shop->id, 'name' => 'Saddar']);
        $this->returned($cases['return in another branch clears it'], 1000, ['branch_id' => $branch->id]);
        $this->pay($cases['a paisa left'], 1000);

        return $cases;
    }

    protected const OWING = ['unpaid', 'part paid', 'return leaves some', 'cancelled return still owes', 'a paisa left'];

    /** The old HAVING query, run with ONLY_FULL_GROUP_BY lifted for this one statement. */
    protected function legacyOwingIds(): array
    {
        $mode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        DB::statement("SET SESSION sql_mode = '".implode(',', array_diff(explode(',', $mode), ['ONLY_FULL_GROUP_BY']))."'");

        try {
            return Sale::query()->withSum('payments', 'amount')->withSum('returns', 'due_reduction')
                ->havingRaw('total - COALESCE(payments_sum_amount, 0) - COALESCE(returns_sum_due_reduction, 0) > 0')
                ->orderBy('sales.id')->pluck('id')->all();
        } finally {
            DB::statement("SET SESSION sql_mode = '{$mode}'");
        }
    }

    public function test_the_scope_has_no_having_clause(): void
    {
        $sql = strtolower(Sale::query()->owing()->toSql().' '.Sale::query()->owedByCustomer()->toSql());

        $this->assertStringNotContainsString('having', $sql);
    }

    public function test_owing_picks_exactly_the_sales_with_something_left_to_pay(): void
    {
        $cases = $this->matrix();

        $owing = Sale::query()->owing()->orderBy('sales.id')->pluck('id')->all();

        $this->assertSame(array_map(fn (string $name) => $cases[$name]->id, self::OWING), $owing);
    }

    public function test_owing_returns_the_same_rows_as_the_old_having_query(): void
    {
        $this->matrix();

        $this->assertSame($this->legacyOwingIds(), Sale::query()->owing()->orderBy('sales.id')->pluck('id')->all());
    }

    public function test_the_loaded_sums_and_amount_due_are_unchanged(): void
    {
        $cases = $this->matrix();

        $sales = Sale::query()->owing()->orderBy('sales.id')->get()->keyBy('id');

        $this->assertSame(600.0, $sales[$cases['part paid']->id]->amountDue());
        $this->assertSame(700.0, $sales[$cases['return leaves some']->id]->amountDue());
        $this->assertSame(1000.0, $sales[$cases['cancelled return still owes']->id]->amountDue());
        $this->assertSame(400.0, (float) $sales[$cases['part paid']->id]->payments_sum_amount, 'withSum() still loads the paid figure.');
        $this->assertSame(300.0, (float) $sales[$cases['return leaves some']->id]->returns_sum_due_reduction);
        $this->assertEqualsWithDelta(3300.01, $sales->sum(fn (Sale $sale) => $sale->amountDue()), 0.001);
    }

    public function test_it_runs_under_strict_mode_however_it_is_read_and_with_other_filters(): void
    {
        $cases = $this->matrix();
        $this->assertStringContainsString('ONLY_FULL_GROUP_BY', DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode);

        $this->assertSame(5, Sale::query()->owing()->get()->count());
        $this->assertSame(5, Sale::query()->owing()->count());
        $this->assertTrue(Sale::query()->owing()->exists());
        $this->assertSame(5, Sale::query()->owing()->paginate(2)->total());
        $this->assertSame([$cases['part paid']->id], Sale::query()->where('sales.id', $cases['part paid']->id)->owing()->pluck('id')->all());
        $this->assertSame(5, Sale::query()->owedByCustomer()->count());
    }

    public function test_owed_by_customer_still_reads_as_owing_for_a_shop_without_couriers(): void
    {
        $this->matrix();

        $this->assertSame(
            Sale::query()->owing()->orderBy('sales.id')->pluck('id')->all(),
            Sale::query()->owedByCustomer()->orderBy('sales.id')->pluck('id')->all(),
        );
    }

    // ── Guards so the class of bug can't come back ─────────────────────

    public function test_both_mysql_connections_run_in_strict_mode(): void
    {
        $this->assertTrue(config('database.connections.mysql.strict'));
        $this->assertTrue(config('database.connections.mariadb.strict'));

        $mode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        $this->assertStringContainsString('STRICT_TRANS_TABLES', $mode);
        $this->assertStringContainsString('ONLY_FULL_GROUP_BY', $mode);
    }

    public function test_no_having_in_the_codebase_lacks_an_aggregate(): void
    {
        $offenders = [];

        foreach (['app', 'resources/views', 'routes'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if (! str_ends_with($file->getFilename(), '.php')) {
                    continue;
                }

                $source = file_get_contents($file->getPathname());

                preg_match_all('/->\s*(?:or)?having(?:Raw|Between|Null|NotNull)?\s*\(\s*([\'"])(.*?)\1/is', $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

                foreach ($matches as $match) {
                    if (! preg_match('/\b(sum|count|avg|min|max|group_concat|bit_and|bit_or|std|stddev|variance)\s*\(/i', $match[2][0])) {
                        $line = substr_count(substr($source, 0, $match[0][1]), "\n") + 1;
                        $offenders[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname()).':'.$line.'  '.$match[2][0];
                    }
                }
            }
        }

        $this->assertSame([], $offenders, "A HAVING without an aggregate function makes MySQL treat the query as one group and strict mode (ONLY_FULL_GROUP_BY) refuses it. Filter rows with WHERE instead:\n".implode("\n", $offenders));
    }
}
