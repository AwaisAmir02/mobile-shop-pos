<?php

namespace App\Http\Controllers;

use App\Actions\Proposals;
use App\Enums\CompanyTool;
use App\Models\Proposal;
use App\Models\Shop;
use App\Support\ApiShopContext;
use App\Support\SalesTax;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An agency's proposal at its private link: the client
 * reads it and accepts it by typing their name. No login and no code, like
 * /k/ and /r/; read and written as that business (ApiShopContext). What is
 * recorded is in App\Actions\Proposals::accept.
 */
class ProposalController extends Controller
{
    public function show(string $token): Response
    {
        return $this->in($token, fn (Proposal $proposal, Shop $shop) => response()->view('proposal.show', [
            'proposal' => $proposal,
            'shop' => $shop,
            // Rupee work carries the shop's sales tax on each bill; foreign work carries none.
            'tax' => $proposal->currency === null ? SalesTax::compute($shop, $proposal->total(), null, null) : SalesTax::none(),
        ])->header('Cache-Control', 'no-store, private'));
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'agree' => ['accepted'],
            'version' => ['required', 'string', 'size:64'],
        ], ['name.required' => 'Type your full name to accept.', 'agree.accepted' => 'Tick the box to say you agree.']);

        return $this->in($token, function (Proposal $proposal) use ($request, $data, $token) {
            // Already accepted (the button pressed twice) or withdrawn: the page says so.
            if ($proposal->isOpen()) {
                Proposals::accept($proposal, $data['name'], $data['version'], $request->ip());
            }

            return redirect()->route('proposal.show', $token);
        });
    }

    /**
     * @template T
     *
     * @param  Closure(Proposal, Shop): T  $do
     * @return T
     */
    protected function in(string $token, Closure $do): mixed
    {
        abort_unless(strlen($token) === 40 && ctype_alnum($token), 404);

        $proposal = Proposal::withoutGlobalScopes()->where('token', $token)->firstOrFail();
        Shop::abortIfClosed($proposal->shop_id);
        $shop = Shop::findOrFail($proposal->shop_id);
        abort_unless($shop->usesTool(CompanyTool::Proposals), 404);

        return ApiShopContext::current()->run($shop->id, fn () => $do($proposal->load('sections'), $shop));
    }
}
