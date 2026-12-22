<?php

namespace App\Http\Controllers\Client;

use App\Actions\ClientAccess;
use App\Actions\Deliverables;
use App\Enums\CompanyTool;
use App\Enums\DeliverableStatus;
use App\Enums\SaleStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateClient;
use App\Models\ClientLogin;
use App\Models\Customer;
use App\Models\Deliverable;
use App\Models\DeliverableVersion;
use App\Models\Project;
use App\Models\Sale;
use App\Models\Scopes\BranchScope;
use App\Models\Shop;
use App\Services\InvoicePdfService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What a client sees of its agency: its projects and how
 * far each has come, what was handed over, its invoices and its password; and
 * it approves a deliverable, asks for changes, or approves a milestone. Runs
 * inside AuthenticateClient's agency; every query here also names the client,
 * so another client's project is a 404 like one that never existed. Tasks,
 * hours, the team, costs and the project's own note are the agency's and are
 * never shown.
 */
class ClientPortalController extends Controller
{
    public const TRIES = 5;

    public const TRIES_PER_IP = 20;

    public function showLogin(Request $request): View|RedirectResponse
    {
        return $request->attributes->get('clientLogin') !== null ? redirect()->route('client.projects', $this->code($request)) : $this->page($request, 'login', []);
    }

    public function login(Request $request): RedirectResponse
    {
        $request->validate(['login' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:255']]);
        $shop = $this->shop($request);
        $typed = ClientAccess::normalLogin($request->string('login')->value());
        $keys = ['client-login|'.$shop->id.'|'.$typed.'|'.$request->ip() => self::TRIES, 'client-login-ip|'.$request->ip() => self::TRIES_PER_IP];

        foreach ($keys as $key => $tries) {
            if (RateLimiter::tooManyAttempts($key, $tries)) {
                throw ValidationException::withMessages(['login' => 'Too many tries. Wait '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' min and try again.']);
            }
        }

        $login = ClientLogin::query()->where('login', $typed)->where('is_active', true)->first();

        // Checked against something either way, so the time taken doesn't say whether the login exists.
        if (! Hash::check($request->string('password')->value(), $login?->password ?? Hash::make('nobody')) || $login === null) {
            foreach (array_keys($keys) as $key) {
                RateLimiter::hit($key, 900);
            }

            throw ValidationException::withMessages(['login' => 'That login or password isn\'t right.']);
        }

        RateLimiter::clear(array_key_first($keys));
        Auth::guard('client')->login($login);
        $request->session()->regenerate();
        $request->session()->put(AuthenticateClient::PASSWORD_KEY, AuthenticateClient::mark($login));
        $login->forceFill(['last_login_at' => now()])->saveQuietly();

        return redirect()->route('client.projects', $this->code($request));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('client')->logout();
        $request->session()->forget(AuthenticateClient::PASSWORD_KEY);
        $request->session()->regenerateToken();

        return redirect()->route('client.login', $this->code($request));
    }

    public function projects(Request $request): View
    {
        return $this->page($request, 'projects', [
            'tab' => 'projects', 'handsOver' => $this->handsOver($request),
            'projects' => $this->ownProjects($request)->with('milestones.deliverables')
                ->withCount(['deliverables as waiting_count' => fn (Builder $q) => $q->where('status', DeliverableStatus::Waiting->value)])
                ->orderByRaw("status = 'active' desc")->latest('id')->paginate(30),
        ]);
    }

    public function project(Request $request, int $project): View
    {
        $handsOver = $this->handsOver($request);
        $project = $this->ownProjects($request)->with(['milestones.sale', 'milestones.deliverables'])->findOrFail($project);

        return $this->page($request, 'project', [
            'tab' => 'projects', 'project' => $project, 'handsOver' => $handsOver, 'needsApproval' => Deliverables::needsApproval($project),
            'deliverables' => $handsOver ? Deliverable::query()->where('project_id', $project->id)->with(['versions', 'milestone'])->latest('id')->get() : collect(),
        ]);
    }

    /** Always a download, as for staff: it can be any kind of file. */
    public function file(Request $request, int $version): StreamedResponse
    {
        abort_unless($this->handsOver($request), 404);
        $version = DeliverableVersion::query()->whereIn('deliverable_id', $this->ownDeliverables($request)->select('id'))->whereNotNull('path')->findOrFail($version);

        return $version->download();
    }

    /** The client's answer on the version they were looking at. */
    public function answer(Request $request, int $deliverable): RedirectResponse
    {
        abort_unless($this->handsOver($request), 404);
        $deliverable = $this->ownDeliverables($request)->findOrFail($deliverable);
        $data = $request->validate(['version' => ['required', 'integer'], 'answer' => ['required', 'in:approve,changes'], 'feedback' => ['nullable', 'string', 'max:2000']]);
        $login = $this->signedIn($request);

        if ($data['answer'] === 'approve') {
            Deliverables::approve($deliverable, (int) $data['version'], $login->name, null, $login, $data['feedback'] ?? null);
        } else {
            Deliverables::requestChanges($deliverable, (int) $data['version'], $login->name, (string) ($data['feedback'] ?? ''), null, $login);
        }

        return $this->toProject($request, $deliverable->project_id, $data['answer'] === 'approve' ? 'Approved. Thank you.' : 'Sent. You will see a new version here when it is ready.');
    }

    /** A milestone with nothing handed over on it, on a project that waits for the client. */
    public function approveMilestone(Request $request, int $project, int $milestone): RedirectResponse
    {
        $project = $this->ownProjects($request)->findOrFail($project);
        abort_unless(Deliverables::needsApproval($project), 404);
        $login = $this->signedIn($request);
        Deliverables::approveMilestone($project->milestones()->whereNull('sale_id')->findOrFail($milestone), $login->name, null, $login);

        return $this->toProject($request, $project->id, 'Approved. Thank you.');
    }

    public function invoices(Request $request): View
    {
        return $this->page($request, 'invoices', ['tab' => 'invoices', 'invoices' => $this->ownInvoices($request)->with('payments')->latest('id')->paginate(30)]);
    }

    public function invoice(Request $request, int $sale, InvoicePdfService $pdf): StreamedResponse
    {
        return $pdf->download($this->ownInvoices($request)->findOrFail($sale));
    }

    public function account(Request $request): View
    {
        return $this->page($request, 'account', ['tab' => 'account']);
    }

    public function changePassword(Request $request): RedirectResponse
    {
        $request->validate(
            ['current' => ['required', 'string'], 'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed']],
            ['password.min' => 'At least 8 characters.', 'password.confirmed' => 'The two new passwords aren\'t the same.'],
        );
        $login = $this->signedIn($request);

        if (! Hash::check($request->string('current')->value(), $login->password)) {
            throw ValidationException::withMessages(['current' => 'That isn\'t your password now.']);
        }

        $login->update(['password' => $request->string('password')->value()]);
        // Every other session of this login ends here.
        $request->session()->put(AuthenticateClient::PASSWORD_KEY, AuthenticateClient::mark($login->fresh()));

        return back()->with('done', 'Password changed.');
    }

    protected function toProject(Request $request, int $projectId, string $done): RedirectResponse
    {
        return redirect()->route('client.project', [$this->code($request), $projectId])->with('done', $done);
    }

    protected function ownProjects(Request $request): Builder
    {
        return Project::query()->where('customer_id', $this->signedIn($request)->customer_id);
    }

    protected function ownDeliverables(Request $request): Builder
    {
        return Deliverable::query()->whereIn('project_id', $this->ownProjects($request)->select('id'));
    }

    protected function ownInvoices(Request $request): Builder
    {
        return Sale::query()->withoutGlobalScope(BranchScope::class)->where('customer_id', $this->signedIn($request)->customer_id)->where('status', '!=', SaleStatus::Cancelled->value);
    }

    protected function handsOver(Request $request): bool
    {
        return $this->shop($request)->usesTool(CompanyTool::Deliverables);
    }

    protected function signedIn(Request $request): ClientLogin
    {
        return $request->attributes->get('clientLogin');
    }

    protected function shop(Request $request): Shop
    {
        return $request->attributes->get('agency');
    }

    protected function code(Request $request): string
    {
        return $this->shop($request)->client_portal_code;
    }

    protected function page(Request $request, string $view, array $data): View
    {
        /** @var ClientLogin|null $login */
        $login = $request->attributes->get('clientLogin');
        /** @var Customer|null $client */
        $client = $login?->customer;

        return view('client-portal.'.$view, $data + ['shop' => $this->shop($request), 'code' => $this->code($request), 'login' => $login, 'client' => $client, 'tab' => null]);
    }
}
