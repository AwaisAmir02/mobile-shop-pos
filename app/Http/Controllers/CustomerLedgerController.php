<?php

namespace App\Http\Controllers;

use App\Actions\ClassAttendance;
use App\Actions\CustomerPayments;
use App\Actions\Homework;
use App\Actions\LibraryLoans;
use App\Enums\EducationTool;
use App\Enums\ExamStatus;
use App\Enums\StudentStatus;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Exam;
use App\Models\PaymentGatewayConnection;
use App\Models\Shop;
use App\Models\Student;
use App\Payments\JazzCash;
use App\ReportQueries\ExamResults;
use App\Support\ApiShopContext;
use App\Support\CustomerLedgerView;
use App\Support\ParentAccess;
use App\Support\PatientLinkView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * A customer's own read-only ledger, at a private link with no login (like the
 * WhatsApp reminder that carries it), and the Pay button on it. Everything is
 * read and written as that customer's shop (ApiShopContext), never another's.
 */
class CustomerLedgerController extends Controller
{
    /** The customer a ledger link (/k/…) belongs to; 404 for anything else. Also the patient link's way in (PatientLinkController). */
    public static function customerFor(string $token): Customer
    {
        abort_unless(strlen($token) === 32 && ctype_alnum($token), 404);

        $customer = Customer::withoutGlobalScopes()->where('ledger_token', $token)->firstOrFail();

        // A closed shop's ledger links go dark with it (App\Enums\ShopStatus).
        Shop::abortIfClosed($customer->shop_id);

        return $customer;
    }

    public function show(string $token): View
    {
        $customer = self::customerFor($token);

        return ApiShopContext::current()->run($customer->shop_id, function () use ($customer) {
            $view = new CustomerLedgerView($customer);
            $shop = Shop::findOrFail($customer->shop_id);

            return view('customer-ledger.show', [
                'customer' => $customer,
                'shop' => $shop,
                'total' => $view->total(),
                'owed' => $view->owed(),
                'history' => $view->history(),
                'gateway' => PaymentGatewayConnection::activeFor($customer->shop_id),
                'token' => $customer->ledger_token,
                'school' => $this->school($customer, $shop),
                'clinic' => PatientLinkView::section($customer, $shop),
            ]);
        });
    }

    /**
     * A school family's link (Education group): the children's attendance and
     * published exam results, homework diary and library books, behind a code sent to the family's phone on file
     * (ParentAccess). Null for every other customer, so their page is exactly
     * as before. Names, attendance and results appear only once the code is
     * entered; the home address never does.
     *
     * @return array{granted: bool, available: bool, phone: ?string, children: \Illuminate\Support\Collection}|null
     */
    protected function school(Customer $customer, Shop $shop): ?array
    {
        // Its plan decides too: no Students row, no family section; no attendance or exams row, none of that part.
        $hasChildren = Student::withoutGlobalScopes()->where('customer_id', $customer->id)->where('status', StudentStatus::Active->value)->exists();

        if (! $shop->isEducation() || ! $shop->usesTool(EducationTool::Students) || ! $hasChildren) {
            return null;
        }

        $granted = ParentAccess::granted($customer);
        $from = now('Asia/Karachi')->startOfMonth()->toDateString();
        $to = now('Asia/Karachi')->toDateString();

        return [
            'granted' => $granted,
            'available' => ParentAccess::available($customer),
            'phone' => ParentAccess::maskedPhone($customer),
            'children' => $granted
                ? Student::withoutGlobalScopes()->with(['section' => fn ($q) => $q->withoutGlobalScopes()->with(['schoolClass' => fn ($c) => $c->withoutGlobalScopes()])])
                    ->where('customer_id', $customer->id)->where('status', StudentStatus::Active->value)->orderBy('admitted_on')->get()
                    ->map(fn (Student $student) => [
                        'student' => $student,
                        'month' => $shop->usesTool(EducationTool::StudentAttendance) ? ClassAttendance::summary($student, $from, $to) : null,
                        'results' => $shop->usesTool(EducationTool::Exams) ? $this->results($student) : collect(),
                        'homework' => $shop->usesTool(EducationTool::Homework) ? Homework::forParent($student) : collect(),
                        'library' => $shop->usesTool(EducationTool::Library) ? LibraryLoans::outFor($student) : collect(),
                    ])
                : collect(),
        ];
    }

    /**
     * A child's published exam results, newest first, for the parent.
     *
     * @return \Illuminate\Support\Collection<int, array{exam: Exam, result: array}>
     */
    protected function results(Student $student): \Illuminate\Support\Collection
    {
        return Exam::withoutGlobalScopes()->where('shop_id', $student->shop_id)->where('status', ExamStatus::Published->value)
            ->orderByDesc('published_at')->limit(6)->get()
            ->map(fn (Exam $exam) => ['exam' => $exam, 'result' => (new ExamResults($exam))->forStudent($student)])
            ->filter(fn (array $row) => $row['result']['papers'] !== [])
            ->values();
    }

    /** A child's report card, for the parent: only once the code is entered, only a published exam, only their own child. */
    public function reportCard(string $token, int $exam, int $student): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $customer = self::customerFor($token);
        abort_unless(ParentAccess::granted($customer), 403);
        abort_unless($customer->shop?->usesTool(EducationTool::Exams), 404);

        return ApiShopContext::current()->run($customer->shop_id, function () use ($customer, $exam, $student) {
            $exam = Exam::withoutGlobalScopes()->where('shop_id', $customer->shop_id)->where('status', ExamStatus::Published->value)->findOrFail($exam);
            $student = Student::withoutGlobalScopes()->where('customer_id', $customer->id)->findOrFail($student);

            return app(\App\Services\ReportCardPdfService::class)->download($exam, $student);
        });
    }

    /** Sends the parent a code to open attendance. */
    public function parentCode(Request $request, string $token): RedirectResponse
    {
        $customer = self::customerFor($token);

        try {
            ParentAccess::sendCode($customer, $request->ip());
        } catch (\RuntimeException $e) {
            return redirect()->route('customer-ledger.show', $token)->withErrors(['code' => $e->getMessage()]);
        }

        return redirect()->route('customer-ledger.show', $token)->with('code_sent', true);
    }

    public function parentVerify(Request $request, string $token): RedirectResponse
    {
        $customer = self::customerFor($token);
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:10']])['code'];

        if (! ParentAccess::verify($customer, $code)) {
            return redirect()->route('customer-ledger.show', $token)->with('code_sent', true)->withErrors(['code' => "That code isn't right, or it has expired. Ask for a new one."]);
        }

        return redirect()->route('customer-ledger.show', $token);
    }

    public function pay(Request $request, string $token): View|RedirectResponse
    {
        $customer = self::customerFor($token);
        $connection = PaymentGatewayConnection::activeFor($customer->shop_id) ?? abort(404);
        $data = $request->validate(['amount' => ['required', 'numeric']]);

        return ApiShopContext::current()->run($customer->shop_id, function () use ($customer, $connection, $data, $token) {
            try {
                $payment = CustomerPayments::start($customer, $connection, (float) $data['amount']);
            } catch (ValidationException $e) {
                return redirect()->route('customer-ledger.show', $token)->withErrors($e->errors());
            }

            $shop = Shop::findOrFail($customer->shop_id);

            return view('customer-ledger.redirect', [
                'action' => JazzCash::actionUrl($connection),
                'fields' => JazzCash::checkoutFields($connection, $payment, route('payments.jazzcash.return'), $shop->invoiceDisplayName().' account'),
            ]);
        });
    }

    /** JazzCash posts the signed result here, from the customer's browser and as its IPN. */
    public function jazzcashReturn(Request $request): RedirectResponse|\Illuminate\Http\Response
    {
        $payment = CustomerPayments::completeJazzCash($request->all());

        if ($payment === null) {
            return response('Unknown or unsigned payment result.', 400);
        }

        $customer = Customer::withoutGlobalScopes()->findOrFail($payment->customer_id);
        $flash = match ($payment->status) {
            CustomerPayment::PAID => ['paid' => 'Thank you! Rs '.number_format((float) $payment->amount, 2).' has been paid.'],
            CustomerPayment::PENDING => ['pending' => 'Your payment is waiting to be completed: '.($payment->response_message ?: 'please finish it with JazzCash').'.'],
            default => ['failed' => 'The payment didn\'t go through'.($payment->response_message ? ': '.$payment->response_message : '').'. Nothing was taken.'],
        };

        // The IPN is a server call with no customer to show a page to.
        if ($request->expectsJson()) {
            return response('OK');
        }

        // Paid through one order's link (O7): back to that order's page.
        if ($payment->sale_payment_link_id !== null) {
            $token = \App\Models\SalePaymentLink::withoutGlobalScopes()->whereKey($payment->sale_payment_link_id)->value('token');

            return $token !== null ? redirect()->route('order-payment.show', $token)->with($flash) : response('OK');
        }

        if (! $customer->ledger_token) {
            return response('OK');
        }

        return redirect()->route('customer-ledger.show', $customer->ledger_token)->with($flash);
    }
}
