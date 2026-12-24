<?php

namespace App\Services;

use App\Actions\FeeChallans;
use App\Models\FeeVoucher;
use App\Models\Shop;
use App\Models\Student;
use App\Services\Marketing\QrCodeService;
use App\Support\CustomerDuesStatement;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Printed fee vouchers: one A4 page per family, the parent's copy above the
 * school's, the way schools hand them out. Each shows the month's fee lines
 * child by child, what is still owed from before (arrears are not billed
 * twice: they are earlier vouchers, shown here as previous dues), the total
 * payable now, a QR to the family's own link to see and pay online, and the
 * school's bank account with the voucher's challan number when it has one.
 */
class FeeVoucherPdfService
{
    /** Bulk printing is capped so a page request stays quick; print a class at a time for more. */
    public const MAX_PER_FILE = 200;

    public function __construct(protected QrCodeService $qr) {}

    public function download(FeeVoucher $voucher): StreamedResponse
    {
        $output = $this->render($voucher);

        return response()->streamDownload(fn () => print ($output), $voucher->number().'.pdf');
    }

    /** @param  Collection<int, FeeVoucher>  $vouchers */
    public function downloadMany(Collection $vouchers, string $name): StreamedResponse
    {
        $output = $this->renderMany($vouchers);

        return response()->streamDownload(fn () => print ($output), $name.'.pdf');
    }

    public function render(FeeVoucher $voucher): string
    {
        return $this->renderMany(collect([$voucher]));
    }

    /** @param  Collection<int, FeeVoucher>  $vouchers */
    public function renderMany(Collection $vouchers): string
    {
        return Pdf::loadView('pdf.fee-voucher', $this->viewData($vouchers))->setPaper('a4')->output();
    }

    /**
     * What the pdf.fee-voucher view is given, so the printed rows can be checked as HTML.
     *
     * @param  Collection<int, FeeVoucher>  $vouchers
     * @return array{shop: Shop, pages: array<int, array<string, mixed>>}
     */
    public function viewData(Collection $vouchers): array
    {
        $vouchers = $vouchers->take(self::MAX_PER_FILE);
        $shop = Shop::findOrFail($vouchers->first()->shop_id);

        return [
            'shop' => $shop,
            'pages' => $vouchers->map(fn (FeeVoucher $voucher) => $this->page($voucher, $shop))->all(),
        ];
    }

    /** @return array<string, mixed> what one voucher's page shows */
    protected function page(FeeVoucher $voucher, Shop $shop): array
    {
        $voucher->loadMissing(['sale' => fn ($q) => $q->withoutGlobalScopes(), 'family' => fn ($q) => $q->withoutGlobalScopes()]);
        $items = $voucher->items()->withoutGlobalScopes()->get();
        $students = Student::withoutGlobalScopes()->with('section.schoolClass')->whereIn('id', $items->pluck('student_id')->filter()->unique())->get()->keyBy('id');
        $owesNow = round(CustomerDuesStatement::for($voucher->family)->total(), 2);
        $due = $voucher->amountDue();

        return [
            'voucher' => $voucher,
            'family' => $voucher->family,
            'groups' => $items->groupBy(fn ($item) => $item->student_id ?? 0)->map(fn ($lines, $studentId) => [
                'student' => $students->get($studentId),
                'lines' => $lines,
            ])->values(),
            'subtotal' => round((float) $voucher->sale->subtotal, 2),
            'discount' => round((float) $voucher->sale->discount_amount, 2),
            'total' => $voucher->total(),
            'paid' => $voucher->paid(),
            'due' => $due,
            'previous' => round($owesNow - $due, 2),
            'payable' => max(0.0, $owesNow),
            'fine' => round((float) $shop->fee_late_fine, 2),
            'qr' => $this->qr->dataUri($voucher->family->ledgerUrl(), 4),
            'challan' => FeeChallans::numberFor($voucher, $shop),
        ];
    }
}
