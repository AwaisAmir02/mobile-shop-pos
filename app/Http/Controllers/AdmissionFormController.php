<?php

namespace App\Http\Controllers;

use App\Actions\AdmissionForm;
use App\Enums\Gender;
use App\Models\Shop;
use App\Support\ApiShopContext;
use App\Support\PublicFormGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * A school's online admission form (/admission/{token}): no login, linkable
 * and fit to sit in the school's own website's frame. Each application lands
 * on Enquiries (AdmissionForm::submit). Stateless, like the booking page:
 * spam is held off by throttle:booking and PublicFormGuard.
 */
class AdmissionFormController extends Controller
{
    public const MAX_SECONDS = 14400;

    /** Action field => the form's own field name, so a message shows under the right box. */
    private const FIELDS = ['name' => 'parent_name'];

    public function show(string $token): Response
    {
        $shop = $this->shop($token);
        $issued = now()->timestamp;

        return response()->view('admission.show', [
            'shop' => $shop,
            'token' => $token,
            'classes' => AdmissionForm::classes($shop),
            'genders' => Gender::cases(),
            'issued' => $issued,
            'signature' => PublicFormGuard::sign('admission', $token, $issued),
        ])->withHeaders(['Content-Security-Policy' => 'frame-ancestors *', 'Cache-Control' => 'no-store']);
    }

    public function submit(Request $request, string $token): JsonResponse
    {
        $shop = $this->shop($token);

        if (! PublicFormGuard::passes($request, 'admission', $token, self::MAX_SECONDS)) {
            return response()->json(['ok' => false, 'message' => 'Please refresh the page and try again.'], 422);
        }

        try {
            $result = ApiShopContext::current()->run($shop->id, fn () => AdmissionForm::submit($shop, $request->only(
                ['parent_name', 'phone', 'student_name', 'student_dob', 'student_gender', 'school_class_id', 'note'],
            )));
        } catch (ValidationException $e) {
            $field = array_key_first($e->errors());

            return response()->json(['ok' => false, 'message' => collect($e->errors())->flatten()->first(), 'field' => self::FIELDS[$field] ?? $field], 422);
        }

        $school = $shop->invoiceDisplayName();

        return response()->json(['ok' => true, 'message' => $result['again']
            ? 'We already have your application for '.$result['enquiry']->student_name.'. '.$school.' will contact you soon.'
            : 'Thank you. Your application for '.$result['enquiry']->student_name.' has reached '.$school.'. They will call or WhatsApp you soon.']);
    }

    /** Unknown, switched off, closed, or not a school: not found. */
    protected function shop(string $token): Shop
    {
        $shop = Shop::where('admission_token', $token)->first();

        abort_unless(AdmissionForm::isOpen($shop), 404);

        return $shop;
    }
}
