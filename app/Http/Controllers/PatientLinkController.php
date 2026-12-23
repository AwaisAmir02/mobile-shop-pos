<?php

namespace App\Http\Controllers;

use App\Contracts\Auditable;
use App\Enums\AccessAction;
use App\Enums\HealthTool;
use App\Models\Customer;
use App\Models\Patient;
use App\Services\HealthPdfService;
use App\Support\ApiShopContext;
use App\Support\AuditTrail;
use App\Support\PatientAccess;
use App\Support\PatientLinkView;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A patient's own prescriptions and reports on their payer's link (/k/…),
 * behind a code to the patient's own phone (PatientAccess). The ledger page
 * itself is CustomerLedgerController's; this is the code, and the downloads.
 * Every download is logged against the record as opened online.
 */
class PatientLinkController extends Controller
{
    public const ACTOR = 'Patient (own link)';

    public function code(Request $request, string $token, int $patient): RedirectResponse
    {
        [$customer, $patient] = $this->patient($token, $patient);

        try {
            PatientAccess::sendCode($patient, $request->ip());
        } catch (RuntimeException $e) {
            return $this->back($customer)->withErrors(['patient_code' => $e->getMessage()])->with('patient_code_for', $patient->id);
        }

        return $this->back($customer)->with('patient_code_for', $patient->id);
    }

    public function verify(Request $request, string $token, int $patient): RedirectResponse
    {
        [$customer, $patient] = $this->patient($token, $patient);
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:10']])['code'];

        if (! PatientAccess::verify($patient, $code)) {
            return $this->back($customer)->with('patient_code_for', $patient->id)
                ->withErrors(['patient_code' => "That code isn't right, or it has expired. Ask for a new one."]);
        }

        return $this->back($customer);
    }

    public function prescription(string $token, int $patient, int $record): StreamedResponse
    {
        [, $patient] = $this->patient($token, $patient, granted: true);

        return ApiShopContext::current()->run($patient->shop_id, function () use ($patient, $record) {
            $prescription = PatientLinkView::prescriptions($patient)->findOrFail($record);
            $this->logOpened($prescription);

            return app(HealthPdfService::class)->prescription($prescription);
        });
    }

    public function report(string $token, int $patient, int $record): StreamedResponse
    {
        [, $patient] = $this->patient($token, $patient, granted: true);

        return ApiShopContext::current()->run($patient->shop_id, function () use ($patient, $record) {
            $order = PatientLinkView::reports($patient)->findOrFail($record);
            $this->logOpened($order);

            return app(HealthPdfService::class)->labReport($order);
        });
    }

    /** @return array{0: Customer, 1: Patient} only a patient on this link's account, at a shop with the results link */
    protected function patient(string $token, int $patientId, bool $granted = false): array
    {
        $customer = CustomerLedgerController::customerFor($token);
        abort_unless($customer->shop?->isHealth() && $customer->shop->usesTool(HealthTool::ResultsLink), 404);

        $patient = Patient::withoutGlobalScopes()->where('shop_id', $customer->shop_id)->where('customer_id', $customer->id)->findOrFail($patientId);
        $patient->setRelation('payer', $customer);
        abort_if($granted && ! PatientAccess::granted($patient), 403);

        return [$customer, $patient];
    }

    protected function logOpened(Auditable $record): void
    {
        AuditTrail::record($record, AccessAction::OpenedOnline, null, null, self::ACTOR);
    }

    protected function back(Customer $customer): RedirectResponse
    {
        return redirect()->to(route('customer-ledger.show', $customer->ledger_token).'#patients');
    }
}
