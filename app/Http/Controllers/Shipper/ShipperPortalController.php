<?php

namespace App\Http\Controllers\Shipper;

use App\Actions\ShipperAccess;
use App\Actions\ShipperBookings;
use App\Actions\ShipperInvoices;
use App\Enums\ConsignmentStatus;
use App\Enums\CourierTool;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateShipper;
use App\Models\Consignment;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\ShipperApiToken;
use App\Models\ShipperLogin;
use App\Models\ShipperPayout;
use App\Models\Shop;
use App\Services\ParcelListCsvService;
use App\Services\ShipperPayoutPdfService;
use App\Services\ShipperStatementPdfService;
use App\Support\ShipperStanding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What a shipper sees of its courier (Courier Network N3): its parcels, its
 * COD and payouts, its invoices, its keys and its password. Runs inside
 * AuthenticateShipper's courier; every query here also names the shipper,
 * so another shipper's parcel is a 404 like one that never existed.
 */
class ShipperPortalController extends Controller
{
    public const TRIES = 5;

    public const TRIES_PER_IP = 20;

    public function showLogin(Request $request): View|RedirectResponse
    {
        return $request->attributes->get('shipperLogin') !== null ? redirect()->route('shipper.parcels', $this->code($request)) : $this->page($request, 'login', []);
    }

    public function login(Request $request): RedirectResponse
    {
        $request->validate(['login' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:255']]);
        $shop = $this->shop($request);
        $typed = ShipperAccess::normalLogin($request->string('login')->value());
        $keys = ['shipper-login|'.$shop->id.'|'.$typed.'|'.$request->ip() => self::TRIES, 'shipper-login-ip|'.$request->ip() => self::TRIES_PER_IP];

        foreach ($keys as $key => $tries) {
            if (RateLimiter::tooManyAttempts($key, $tries)) {
                throw ValidationException::withMessages(['login' => 'Too many tries. Wait '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' min and try again.']);
            }
        }

        $login = ShipperLogin::query()->where('login', $typed)->where('is_active', true)->first();

        // Checked against something either way, so the time taken doesn't say whether the login exists.
        if (! Hash::check($request->string('password')->value(), $login?->password ?? Hash::make('nobody')) || $login === null) {
            foreach (array_keys($keys) as $key) {
                RateLimiter::hit($key, 900);
            }

            throw ValidationException::withMessages(['login' => 'That login or password isn\'t right.']);
        }

        RateLimiter::clear(array_key_first($keys));
        Auth::guard('shipper')->login($login);
        $request->session()->regenerate();
        $request->session()->put(AuthenticateShipper::PASSWORD_KEY, AuthenticateShipper::mark($login));
        $login->forceFill(['last_login_at' => now()])->saveQuietly();

        return redirect()->route('shipper.parcels', $this->code($request));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('shipper')->logout();
        $request->session()->forget(AuthenticateShipper::PASSWORD_KEY);
        $request->session()->regenerateToken();

        return redirect()->route('shipper.login', $this->code($request));
    }

    public function parcels(Request $request): View
    {
        $status = ConsignmentStatus::tryFrom($request->string('status')->value());
        $search = mb_substr(trim($request->string('q')->value()), 0, 100);
        $tracking = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $search));

        return $this->page($request, 'parcels', [
            'tab' => 'parcels', 'status' => $status, 'search' => $search,
            'counts' => $this->own($request)->selectRaw('status, COUNT(*) as parcels')->groupBy('status')->toBase()->pluck('parcels', 'status'),
            'parcels' => $this->own($request)->when($status, fn (Builder $q) => $q->where('status', $status->value))
                ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('reference', $search)->orWhere('receiver_name', 'like', '%'.addcslashes($search, '%_\\').'%')->when($tracking !== '', fn (Builder $q) => $q->orWhere('tracking_number', $tracking))))
                ->latest('id')->paginate(50)->withQueryString(),
        ]);
    }

    public function parcel(Request $request, string $tracking): View
    {
        $parcel = ShipperBookings::find($this->shipper($request), $tracking) ?? abort(404);

        // The courier's own notes can name riders and other branches' business; the shipper gets the steps, and the reason a delivery failed.
        return $this->page($request, 'parcel', ['tab' => 'parcels', 'parcel' => $parcel, 'steps' => ShipperStanding::steps($parcel)]);
    }

    public function money(Request $request): View
    {
        $shipper = $this->shipper($request);

        return $this->page($request, 'money', [
            'tab' => 'money', 'standing' => ShipperStanding::cod($shipper),
            'payouts' => ShipperPayout::withoutGlobalScopes()->where('customer_id', $shipper->id)->with('shopAccount')->latest('id')->paginate(30),
        ]);
    }

    public function payout(Request $request, int $payout, ShipperPayoutPdfService $pdf): StreamedResponse
    {
        $payout = ShipperPayout::withoutGlobalScopes()->where('customer_id', $this->shipper($request)->id)->findOrFail($payout);

        return $request->query('as') === 'csv' ? app(ParcelListCsvService::class)->payout($payout) : $pdf->download($payout);
    }

    public function invoices(Request $request): View
    {
        $shipper = $this->shipper($request);

        return $this->page($request, 'invoices', [
            'tab' => 'invoices',
            'invoices' => ShipperInvoices::made($shipper->shop_id)->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->where('customer_id', $shipper->id)->with('payments')->latest('id')->paginate(30),
        ]);
    }

    public function invoice(Request $request, int $sale, ShipperStatementPdfService $pdf): StreamedResponse
    {
        $shipper = $this->shipper($request);

        $sale = ShipperInvoices::made($shipper->shop_id)->withoutGlobalScope(\App\Models\Scopes\BranchScope::class)->where('customer_id', $shipper->id)->findOrFail($sale);

        return $request->query('as') === 'csv' ? app(ParcelListCsvService::class)->invoice($sale) : $pdf->download($sale);
    }

    public function account(Request $request): View
    {
        $api = $this->shop($request)->usesTool(CourierTool::ShipperApi);

        return $this->page($request, 'account', [
            'tab' => 'account', 'api' => $api,
            'tokens' => $api ? ShipperApiToken::query()->where('customer_id', $this->shipper($request)->id)->whereNull('revoked_at')->latest('id')->get() : collect(),
        ]);
    }

    public function changePassword(Request $request): RedirectResponse
    {
        $request->validate(['current' => ['required', 'string'], 'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed']], ['password.min' => 'At least 8 characters.', 'password.confirmed' => 'The two new passwords aren\'t the same.']);
        /** @var ShipperLogin $login */
        $login = $request->attributes->get('shipperLogin');

        if (! Hash::check($request->string('current')->value(), $login->password)) {
            throw ValidationException::withMessages(['current' => 'That isn\'t your password now.']);
        }

        $login->update(['password' => $request->string('password')->value()]);
        // Every other session of this login ends here.
        $request->session()->put(AuthenticateShipper::PASSWORD_KEY, AuthenticateShipper::mark($login->fresh()));

        return back()->with('done', 'Password changed.');
    }

    public function createToken(Request $request): RedirectResponse
    {
        abort_unless($this->shop($request)->usesTool(CourierTool::ShipperApi), 404);
        $request->validate(['tokenName' => ['nullable', 'string', 'max:60']]);

        return back()->with('token', ShipperAccess::createToken($this->shipper($request), $request->string('tokenName')->value()));
    }

    public function revokeToken(Request $request, int $token): RedirectResponse
    {
        ShipperAccess::revokeToken(ShipperApiToken::query()->where('customer_id', $this->shipper($request)->id)->findOrFail($token));

        return back()->with('done', 'Key turned off.');
    }

    /** @return Builder<Consignment> */
    protected function own(Request $request): Builder
    {
        return Consignment::withoutGlobalScopes()->where('shop_id', $this->shop($request)->id)->where('customer_id', $this->shipper($request)->id);
    }

    protected function shop(Request $request): Shop
    {
        return $request->attributes->get('courier');
    }

    protected function shipper(Request $request): Customer
    {
        return $request->attributes->get('shipperLogin')->customer;
    }

    protected function code(Request $request): string
    {
        return ShipperAccess::portalCode($this->shop($request));
    }

    /** @param  array<string, mixed>  $data */
    protected function page(Request $request, string $view, array $data): View
    {
        $login = $request->attributes->get('shipperLogin');

        return view('shipper-portal.'.$view, $data + ['shop' => $this->shop($request), 'code' => $this->code($request), 'login' => $login, 'shipper' => $login?->customer, 'tab' => null]);
    }
}
