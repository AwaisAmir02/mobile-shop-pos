<?php

use App\Enums\DeliveryProofKind;
use App\Http\Controllers\DeliveryProofController;
use App\Http\Controllers\OrderConfirmationController;
use App\Http\Controllers\PatientLinkController;
use App\Http\Controllers\RepDeliveryController;
use App\Models\CateringEvent;
use App\Models\Student;
use App\Services\CateringBeoPdfService;
use App\Services\TranscriptPdfService;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::middleware('throttle:site')->group(function () {
    Route::get('/', function () {
        if (! auth()->check()) {
            return view('site.home');
        }

        if (Auth::user()->is_super_admin) {
            return redirect()->route('admin.dashboard');
        }

        return redirect()->route(Auth::user()->hasAccessTo('dashboard') ? 'dashboard' : 'welcome');
    })->name('home');

    Route::view('features', 'site.features')->name('site.features');
    Route::get('features/{feature}', fn (string $feature) => view('site.feature', ['slug' => $feature, 'feature' => \App\Support\SiteFeatures::find($feature)]))
        ->whereIn('feature', \App\Support\SiteFeatures::slugs())
        ->name('site.feature');
    // The mobile shop page moved from Features to its place under Shops & Retail; keep old links and rankings.
    Route::permanentRedirect('features/mobile-shop-services', '/industries/mobile-shop');
    Route::view('industries', 'site.industries')->name('site.industries');
    // Both levels share one URL shape: a group overview (/industries/online-sellers) or a business type (/industries/daraz-seller).
    Route::get('industries/{industry}', fn (string $industry) => ($group = \App\Support\SiteIndustries::findGroup($industry)) !== null
        ? view('site.industry-group', ['slug' => $industry, 'group' => $group])
        : view('site.industry', ['slug' => $industry, 'page' => \App\Support\SiteIndustries::find($industry)]))
        ->whereIn('industry', \App\Support\SiteIndustries::slugs())
        ->name('site.industry');
    // One pricing page with a business-type picker; /pricing/{group} opens it on that kind's plans.
    // Services split into Salon & Gym and Repair (2026-12-18); the old links go to the larger half.
    Route::permanentRedirect('pricing/services', '/pricing/salon-gym');
    Route::permanentRedirect('industries/service-businesses', '/industries/salon-gym-fitness');
    Route::view('pricing', 'site.pricing')->name('site.pricing');
    Route::get('pricing/{group}', fn (string $group) => view('site.pricing', ['group' => \App\Enums\BusinessGroup::fromSlug($group)]))
        ->whereIn('group', \App\Enums\BusinessGroup::slugs())
        ->name('site.pricing.group');
    Route::view('about', 'site.about')->name('site.about');
    Route::view('contact', 'site.contact')->name('site.contact');
    Route::view('terms', 'site.terms')->name('site.terms');
    Route::view('privacy', 'site.privacy')->name('site.privacy');
    // A route, not a file in public/: the live web root is a separate copy that a deploy doesn't refresh.
    Route::get('robots.txt', fn () => response(implode("
", [
        'User-agent: *',
        ...array_map(fn ($path) => 'Disallow: '.$path, ['/admin', '/api/', '/webhooks/', '/auth/', '/signup/complete', '/billing', '/support', '/ship/', '/k/', '/o/', '/r/', '/p/', '/client/']),
        '',
        'Sitemap: '.route('site.sitemap'),
    ])."
", 200, ['Content-Type' => 'text/plain; charset=UTF-8']))->name('site.robots');
    Route::get('sitemap.xml', fn () => response()->view('site.sitemap')->header('Content-Type', 'application/xml'))->name('site.sitemap');
});

// A customer's own ledger at a private link (no login), and paying it with the shop's own JazzCash.
Route::get('k/{token}', [\App\Http\Controllers\CustomerLedgerController::class, 'show'])->middleware('throttle:60,1')->name('customer-ledger.show');
// Food group P2: a table's QR ordering page. No login; the code scopes it to one table (GuestOrders).
Route::get('t/{token}', [\App\Http\Controllers\TableOrderController::class, 'show'])->where('token', '[A-Za-z0-9]{20,40}')->middleware('throttle:60,1')->name('table-order.show');
Route::post('t/{token}/order', [\App\Http\Controllers\TableOrderController::class, 'order'])->where('token', '[A-Za-z0-9]{20,40}')->middleware('throttle:10,1')->name('table-order.order');
Route::post('k/{token}/pay', [\App\Http\Controllers\CustomerLedgerController::class, 'pay'])->middleware('throttle:10,1')->name('customer-ledger.pay');
// Education group: a parent opens their child's attendance with a code sent to the family's phone (App\Support\ParentAccess).
Route::post('k/{token}/code', [\App\Http\Controllers\CustomerLedgerController::class, 'parentCode'])->middleware('throttle:5,1')->name('customer-ledger.parent-code');
Route::post('k/{token}/verify', [\App\Http\Controllers\CustomerLedgerController::class, 'parentVerify'])->middleware('throttle:10,1')->name('customer-ledger.parent-verify');
Route::get('k/{token}/report-card/{exam}/{student}', [\App\Http\Controllers\CustomerLedgerController::class, 'reportCard'])->whereNumber(['exam', 'student'])->middleware('throttle:20,1')->name('customer-ledger.report-card');
// A patient's own prescriptions and reports on their payer's link, behind a code to the patient's phone (PatientLinkController).
Route::post('k/{token}/patient/{patient}/code', [PatientLinkController::class, 'code'])
    ->whereNumber('patient')->middleware('throttle:5,1')->name('customer-ledger.patient-code');
Route::post('k/{token}/patient/{patient}/verify', [PatientLinkController::class, 'verify'])
    ->whereNumber('patient')->middleware('throttle:10,1')->name('customer-ledger.patient-verify');
Route::get('k/{token}/patient/{patient}/prescription/{record}', [PatientLinkController::class, 'prescription'])
    ->whereNumber(['patient', 'record'])->middleware('throttle:20,1')->name('customer-ledger.patient-prescription');
Route::get('k/{token}/patient/{patient}/report/{record}', [PatientLinkController::class, 'report'])
    ->whereNumber(['patient', 'record'])->middleware('throttle:20,1')->name('customer-ledger.patient-report');
// O9: the own-website API's developer docs (docs/channel-api-v1.md), public so a shop's developer can work alone.
Route::get('developers/store-api', fn () => view('developers.store-api', ['html' => \Illuminate\Support\Str::markdown(file_get_contents(base_path('docs/channel-api-v1.md')), ['html_input' => 'escape', 'allow_unsafe_links' => false])]))->name('developers.store-api');
// The developer guide's share link for one own-website connection: no token or secret on it, a test order button.
Route::get('developers/website/{token}', [\App\Http\Controllers\DeveloperGuideController::class, 'show'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1')->name('developers.website');
Route::post('developers/website/{token}/test-order', [\App\Http\Controllers\DeveloperGuideController::class, 'testOrder'])->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:3,10')->name('developers.website.test-order');
// Courier Network N3: a courier's shippers sign in at its own address with their own logins (guard shipper), and its booking API's guide.
Route::get('developers/courier-api', fn () => view('developers.store-api', ['title' => 'Courier Booking API', 'html' => \Illuminate\Support\Str::markdown(file_get_contents(base_path('docs/courier-api-v1.md')), ['html_input' => 'escape', 'allow_unsafe_links' => false])]))->name('developers.courier-api');
Route::prefix('ship/{portal}')->where(['portal' => '[a-z0-9-]{1,40}'])->name('shipper.')->controller(\App\Http\Controllers\Shipper\ShipperPortalController::class)->group(function () {
    Route::get('/', 'showLogin')->middleware('shipper.portal:guest')->name('login');
    Route::post('/', 'login')->middleware(['throttle:20,1', 'shipper.portal:guest'])->name('sign-in');
    Route::middleware(['throttle:120,1', 'shipper.portal'])->group(function () {
        Route::post('sign-out', 'logout')->name('logout');
        Route::get('parcels', 'parcels')->name('parcels');
        Route::get('parcels/{tracking}', 'parcel')->name('parcel');
        Route::get('money', 'money')->name('money');
        Route::get('money/{payout}', 'payout')->whereNumber('payout')->name('payout');
        Route::get('invoices', 'invoices')->name('invoices');
        Route::get('invoices/{sale}', 'invoice')->whereNumber('sale')->name('invoice');
        Route::get('account', 'account')->name('account');
        Route::post('account/password', 'changePassword')->middleware('throttle:10,1')->name('password');
        Route::post('account/keys', 'createToken')->name('token.create');
        Route::post('account/keys/{token}/off', 'revokeToken')->whereNumber('token')->name('token.revoke');
    });
});
// An agency's clients sign in at its own address with their own logins (guard client).
Route::prefix('client/{portal}')->where(['portal' => '[a-z0-9-]{1,40}'])->name('client.')->controller(\App\Http\Controllers\Client\ClientPortalController::class)->group(function () {
    Route::get('/', 'showLogin')->middleware('client.portal:guest')->name('login');
    Route::post('/', 'login')->middleware(['throttle:20,1', 'client.portal:guest'])->name('sign-in');
    Route::middleware(['throttle:120,1', 'client.portal'])->group(function () {
        Route::post('sign-out', 'logout')->name('logout');
        Route::get('projects', 'projects')->name('projects');
        Route::get('projects/{project}', 'project')->whereNumber('project')->name('project');
        Route::post('projects/{project}/milestones/{milestone}/approve', 'approveMilestone')->whereNumber(['project', 'milestone'])->middleware('throttle:20,1')->name('milestone.approve');
        Route::post('deliverables/{deliverable}', 'answer')->whereNumber('deliverable')->middleware('throttle:20,1')->name('answer');
        Route::get('files/{version}', 'file')->whereNumber('version')->name('file');
        Route::get('invoices', 'invoices')->name('invoices');
        Route::get('invoices/{sale}', 'invoice')->whereNumber('sale')->name('invoice');
        Route::get('account', 'account')->name('account');
        Route::post('account/password', 'changePassword')->middleware('throttle:10,1')->name('password');
    });
});
// O7: one order's JazzCash link; O8: a delivered parcel's feedback page. Token-only, like /k/.
Route::get('o/{token}', [\App\Http\Controllers\OrderPaymentController::class, 'show'])->middleware('throttle:60,1')->name('order-payment.show');
Route::post('o/{token}/pay', [\App\Http\Controllers\OrderPaymentController::class, 'pay'])->middleware('throttle:10,1')->name('order-payment.pay');
Route::get('r/{token}', [\App\Http\Controllers\ParcelReviewController::class, 'show'])->middleware('throttle:60,1')->name('parcel-review.show');
Route::post('r/{token}', [\App\Http\Controllers\ParcelReviewController::class, 'store'])->middleware('throttle:10,1')->name('parcel-review.store');
Route::get('oc/{token}', [OrderConfirmationController::class, 'show'])->middleware('throttle:60,1')->name('order-confirmation.show');
Route::post('oc/{token}', [OrderConfirmationController::class, 'store'])->middleware('throttle:10,1')->name('order-confirmation.store');
// A proposal its client accepts by typing their name (App\Actions\Proposals).
Route::get('p/{token}', [\App\Http\Controllers\ProposalController::class, 'show'])->middleware('throttle:60,1')->name('proposal.show');
Route::post('p/{token}', [\App\Http\Controllers\ProposalController::class, 'accept'])->middleware('throttle:10,1')->name('proposal.accept');
Route::post('webhooks/payments/jazzcash', [\App\Http\Controllers\CustomerLedgerController::class, 'jazzcashReturn'])->middleware('throttle:60,1')->name('payments.jazzcash.return');

Route::view('signup', 'site.signup')->middleware(['guest', 'throttle:30,1'])->name('site.signup');
Route::view('signup/complete', 'site.signup-complete')->middleware(['guest', 'throttle:30,1'])->name('site.signup.complete');

Route::middleware('throttle:20,1')->group(function () {
    Route::get('auth/{provider}/redirect', [\App\Http\Controllers\Auth\SocialLoginController::class, 'redirect'])->whereIn('provider', ['google', 'microsoft'])->name('oauth.redirect');
    Route::get('auth/{provider}/callback', [\App\Http\Controllers\Auth\SocialLoginController::class, 'callback'])->whereIn('provider', ['google', 'microsoft'])->name('oauth.callback');
});

Route::get('webhooks/whatsapp', [\App\Http\Controllers\WhatsAppWebhookController::class, 'verify'])->name('webhooks.whatsapp.verify')->middleware('throttle:60,1');
Route::post('webhooks/whatsapp', [\App\Http\Controllers\WhatsAppWebhookController::class, 'receive'])->name('webhooks.whatsapp.receive')->middleware('throttle:600,1');

Route::middleware(['auth'])->group(function () {
    Route::view('profile', 'profile')->name('profile');
    // The second sign-in step for users who can open patient records (App\Support\TwoFactor).
    Volt::route('two-factor', 'pages.auth.two-factor')->middleware('throttle:20,1')->name('two-factor');
    Volt::route('no-branch', 'no-branch.index')->name('no-branch');

    Route::middleware('shop.user')->group(function () {
        Volt::route('welcome', 'welcome.index')->name('welcome');

        Volt::route('billing', 'billing.index')->name('billing.index');
        Route::get('billing/invoices/{invoice}/pdf', function (\App\Models\SubscriptionInvoice $invoice, \App\Services\SubscriptionInvoicePdfService $pdf) {
            abort_unless(auth()->user()->is_owner && $invoice->shop_id === auth()->user()->shop_id, 404);

            return $pdf->download($invoice);
        })->name('billing.invoices.pdf');

        // No shop.access middleware on purpose: every shop user can ask for help.
        Volt::route('support', 'support.index')->name('support.index');
        Volt::route('support/new', 'support.create')->name('support.create');
        Volt::route('support/{ticket}', 'support.show')->name('support.show')->whereNumber('ticket');
        Route::get('support/attachments/{attachment}', function (int $attachment) {
            // The ticket comes back through the shop scope, so another shop's photo is a 404.
            $file = \App\Models\SupportTicketAttachment::with('message.ticket')->findOrFail($attachment);
            abort_unless($file->message?->ticket?->isVisibleTo(auth()->user()), 404);

            return $file->response();
        })->whereNumber('attachment')->name('support.attachment');

        // Shown to staff while the shop's trial or subscription has ended unpaid (owners go to Plan & Usage).
        Route::get('subscription-locked', function () {
            abort_if(auth()->user()->is_owner, 404);

            return app(\App\Services\Billing\BillingCycle::class)->locked(auth()->user()->shop) ? view('billing.locked') : redirect()->route('welcome');
        })->name('billing.locked');

        // Everything below is paused while the shop's trial or paid period has ended unpaid.
        // Plan & Usage, support, profile and the pages above stay open so the shop can pay or ask for help.
        Route::middleware('shop.paid')->group(function () {
        Volt::route('dashboard', 'dashboard.index')->name('dashboard')->middleware('shop.access:dashboard');

        Volt::route('products', 'products.index')->name('products.index')->middleware(['shop.access:products', 'shop.module:stock']);
        Volt::route('products/{product}', 'products.show')->name('products.show')->whereNumber('product')->middleware(['shop.access:products', 'shop.module:stock']);

        Volt::route('stock-ins', 'stock-ins.create')->name('stock-ins.index')->middleware('shop.access:stock-ins');
        Volt::route('stock-ins/history', 'stock-ins.history')->name('stock-ins.history')->middleware('shop.access:stock-ins');
        Volt::route('stock-ins/expiry', 'stock-ins.expiry')->name('stock-ins.expiry')->middleware('shop.access:stock-ins');
        Volt::route('stock-ins/write-offs', 'stock-ins.write-offs')->name('stock-ins.write-offs')->middleware('shop.access:stock-ins');
        Volt::route('ledger/setup', 'ledger.setup')->name('ledger.setup');
        Volt::route('ledger/trial-balance', 'ledger.trial-balance')->name('ledger.trial-balance');
        Volt::route('ledger/health', 'ledger.health')->name('ledger.health');
        Volt::route('ledger/profit-and-loss', 'ledger.profit-and-loss')->name('ledger.profit-and-loss');
        Volt::route('ledger/balance-sheet', 'ledger.balance-sheet')->name('ledger.balance-sheet');
        Volt::route('ledger/cash-book', 'ledger.cash-book')->name('ledger.cash-book');
        Volt::route('ledger/branch-profit', 'ledger.branch-profit')->name('ledger.branch-profit');
        Volt::route('ledger/owner-money', 'ledger.owner-money')->name('ledger.owner-money');
        Volt::route('ledger/accounts/{code}', 'ledger.account')->name('ledger.account');
        Volt::route('payroll/employees', 'payroll.employees')->name('payroll.employees')->middleware('shop.access:payroll');
        Volt::route('payroll/advances', 'payroll.advances')->name('payroll.advances')->middleware('shop.access:payroll');
        Volt::route('payroll/history', 'payroll.history')->name('payroll.history')->middleware('shop.access:payroll');
        Volt::route('payroll/deduction-types', 'payroll.deduction-types')->name('payroll.deduction-types')->middleware('shop.access:payroll');
        Volt::route('payroll/run', 'payroll.run')->name('payroll.run')->middleware('shop.access:payroll-run');
        // What to buy next (SharedTool::PurchaseSuggestions): for whoever buys stock, with or without purchase orders.
        Volt::route('purchase-suggestions', 'purchase-suggestions.index')->name('purchase-suggestions.index')->middleware(['shop.access:stock-ins,purchase-orders', 'shop.tool:purchase_suggestions']);
        Volt::route('purchase-orders', 'purchase-orders.index')->name('purchase-orders.index')->middleware('shop.access:purchase-orders,receive-goods,vendor-invoices,vendor-invoices-approve');
        Volt::route('purchase-orders/create', 'purchase-orders.form')->name('purchase-orders.create')->middleware('shop.access:purchase-orders');
        Volt::route('purchase-orders/invoices', 'purchase-orders.invoices')->name('purchase-orders.invoices')->middleware('shop.access:vendor-invoices,vendor-invoices-approve');
        Volt::route('purchase-orders/invoices/create', 'purchase-orders.invoice-form')->name('purchase-orders.invoices.create')->middleware('shop.access:vendor-invoices');
        Volt::route('purchase-orders/invoices/{invoice}', 'purchase-orders.invoice-show')->name('purchase-orders.invoices.show')->whereNumber('invoice')->middleware('shop.access:vendor-invoices,vendor-invoices-approve');
        Volt::route('purchase-orders/receipts', 'purchase-orders.receipts')->name('purchase-orders.receipts')->middleware('shop.access:receive-goods');
        Volt::route('purchase-orders/{order}', 'purchase-orders.show')->name('purchase-orders.show')->whereNumber('order')->middleware('shop.access:purchase-orders,receive-goods');
        Volt::route('purchase-orders/{order}/edit', 'purchase-orders.form')->name('purchase-orders.edit')->whereNumber('order')->middleware('shop.access:purchase-orders');
        Volt::route('purchase-orders/{order}/receive', 'purchase-orders.receive')->name('purchase-orders.receive')->whereNumber('order')->middleware('shop.access:receive-goods');
        // An importer's shipments (Company group P2).
        Volt::route('import-shipments', 'import-shipments.index')->name('import-shipments.index')->middleware(['shop.access:purchase-orders,receive-goods', 'shop.tool:imports']);
        Volt::route('import-shipments/{shipment}', 'import-shipments.show')->name('import-shipments.show')->whereNumber('shipment')->middleware(['shop.access:purchase-orders,receive-goods', 'shop.tool:imports']);

        Volt::route('vendors', 'vendors.index')->name('vendors.index')->middleware('shop.access:vendors');
        Volt::route('vendors/{vendor}', 'vendors.show')->name('vendors.show')->middleware('shop.access:vendors');

        Volt::route('customers', 'customers.index')->name('customers.index')->middleware('shop.access:customers');
        Volt::route('customers/{customer}', 'customers.show')->name('customers.show')->middleware('shop.access:customers');

        Volt::route('sales', 'sales.create')->name('sales.index')->middleware(['shop.access:sales', 'shop.module:sales']);
        Volt::route('sales/history', 'sales.history')->name('sales.history')->middleware('shop.access:sales');
        Volt::route('shipments', 'shipments.index')->name('shipments.index')->middleware('shop.access:sales');
        Volt::route('shipments/book/{sale}', 'shipments.book')->name('shipments.book')->middleware('shop.access:sales');
        Route::get('shipments/{shipment}/label', \App\Http\Controllers\ShipmentLabelController::class)->name('shipments.label')->middleware('shop.access:sales');
        Volt::route('sales/warranty', 'sales.warranty')->name('sales.warranty')->middleware('shop.access:sales');
        Volt::route('sales/installments', 'sales.installments')->name('sales.installments')->middleware('shop.access:sales');
        Volt::route('sales/{sale}', 'sales.show')->name('sales.show')->middleware('shop.access:sales');
        Volt::route('sales/{sale}/edit', 'sales.edit')->name('sales.edit')->middleware('shop.access:sales-edit-cancel');
        Volt::route('sales/{sale}/return', 'sales.return')->name('sales.return')->middleware('shop.access:sales-returns');
        // A prescription photo: private, only for the shop's own signed-in users who can open sales.
        Route::get('prescriptions/{prescription}/photo', function (\App\Models\SalePrescription $prescription, \Illuminate\Http\Request $request) {
            // Route binding already limits {prescription} to the viewer's shop; checked again here.
            abort_unless($prescription->shop_id === auth()->user()->shop_id, 404);
            $disk = \Illuminate\Support\Facades\Storage::disk(\App\Actions\Prescriptions::DISK);
            abort_if($prescription->photo_path === null || ! $disk->exists($prescription->photo_path), 404);

            $name = 'prescription-'.$prescription->serial_number.'.'.pathinfo($prescription->photo_path, PATHINFO_EXTENSION);
            $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];

            return $request->boolean('download')
                ? $disk->download($prescription->photo_path, $name, $headers)
                : $disk->response($prescription->photo_path, $name, $headers);
        })->name('prescriptions.photo')->whereNumber('prescription')->middleware('shop.access:sales');
        Volt::route('promotions', 'promotions.index')->name('promotions.index')->middleware('shop.access:promotions');

        Volt::route('sim-sales', 'sim-sales.create')->name('sim-sales.index')->middleware('shop.access:sim-sales');
        Volt::route('sim-sales/history', 'sim-sales.history')->name('sim-sales.history')->middleware('shop.access:sim-sales');

        Volt::route('udhaar', 'udhaar.index')->name('udhaar.index')->middleware('shop.access:udhaar');
        Volt::route('udhaar/{customer}', 'udhaar.show')->name('udhaar.show')->middleware('shop.access:udhaar');
        Volt::route('dues-aging', 'dues-aging.index')->name('dues-aging.index')->middleware('shop.access:udhaar');
        // Wholesale P2: shop.tool 404s unless the shop's trade uses that tool (App\Enums\WholesaleTool).
        Volt::route('cheques', 'cheques.index')->name('cheques.index')->middleware(['shop.access:udhaar', 'shop.tool:cheques']);
        Volt::route('purchase-returns', 'purchase-returns.index')->name('purchase-returns.index')->middleware(['shop.access:stock-ins', 'shop.tool:returns']);
        Volt::route('purchase-returns/create', 'purchase-returns.create')->name('purchase-returns.create')->middleware(['shop.access:stock-ins', 'shop.tool:returns']);
        Volt::route('schemes', 'schemes.index')->name('schemes.index')->middleware(['shop.access:sales', 'shop.tool:schemes']);
        Volt::route('delivery-routes', 'delivery-routes.index')->name('delivery-routes.index')->middleware(['shop.access:customers', 'shop.tool:routes']);
        Volt::route('sales-orders', 'sales-orders.index')->name('sales-orders.index')->middleware(['shop.access:sales', 'shop.tool:orders']);
        Volt::route('sales-orders/create', 'sales-orders.form')->name('sales-orders.create')->middleware(['shop.access:sales', 'shop.tool:orders']);
        Volt::route('sales-orders/{order}/edit', 'sales-orders.form')->name('sales-orders.edit')->whereNumber('order')->middleware(['shop.access:sales', 'shop.tool:orders']);
        Volt::route('sales-orders/{order}', 'sales-orders.show')->name('sales-orders.show')->whereNumber('order')->middleware(['shop.access:sales', 'shop.tool:orders']);
        // Proof of delivery is on the private disk: opened only by whoever may see the order.
        Route::get('sales-orders/{order}/proof/{kind}', DeliveryProofController::class)
            ->name('sales-orders.proof')->whereNumber('order')->whereIn('kind', array_column(DeliveryProofKind::cases(), 'value'))
            ->middleware(['shop.access:sales', 'shop.tool:orders']);
        // The order booker's and van salesman's phone: their route's customers to book, and their van's stops to deliver.
        Volt::route('my-route', 'my-route.index')->name('my-route.index')->middleware(['shop.access:sales', 'shop.tool:orders', 'shop.tool:routes']);
        Route::post('my-route/orders/{order}/delivered', RepDeliveryController::class)
            ->name('my-route.deliver')->whereNumber('order')
            ->middleware(['shop.access:sales', 'shop.tool:orders', 'shop.tool:routes', 'throttle:120,1']);
        Volt::route('load-sheets', 'load-sheets.index')->name('load-sheets.index')->middleware(['shop.access:sales', 'shop.tool:orders']);
        Volt::route('load-sheets/{sheet}', 'load-sheets.show')->name('load-sheets.show')->whereNumber('sheet')->middleware(['shop.access:sales', 'shop.tool:orders']);
        Volt::route('sales-performance', 'sales-performance.index')->name('sales-performance.index')->middleware(['shop.access:reports', 'shop.tool:routes']);

        // Online P1: shop.tool 404s unless the shop's trade uses that tool (App\Enums\OnlineTool).
        Volt::route('courier-settlements', 'courier-settlements.index')->name('courier-settlements.index')->middleware(['shop.access:sales', 'shop.tool:settlements']);
        Volt::route('courier-settlements/create', 'courier-settlements.create')->name('courier-settlements.create')->middleware(['shop.access:sales', 'shop.tool:settlements']);
        Volt::route('courier-settlements/{settlement}', 'courier-settlements.show')->name('courier-settlements.show')->whereNumber('settlement')->middleware(['shop.access:sales', 'shop.tool:settlements']);

        // Services group: shop.tool 404s unless the shop's trade uses that tool (App\Enums\ServiceTradeTool).
        Volt::route('service-menu', 'service-menu.index')->name('service-menu.index')->middleware(['shop.access:products', 'shop.tool:service_menu']);
        // An agency lists its staff here too, for its projects, with or without the payroll plan.
        Volt::route('staff', 'staff.index')->name('staff.index')->middleware(['shop.access:users', 'shop.tool:commission,projects']);
        Volt::route('staff-earnings', 'staff-earnings.index')->name('staff-earnings.index')->middleware(['shop.access:users', 'shop.tool:commission']);
        // Staff leave (App\Actions\Leaves): managed by whoever runs staff or payroll; each staff member asks for their own.
        Volt::route('leave', 'leave.index')->name('leave.index')->middleware(['shop.access:users,payroll', 'shop.tool:staff_leave']);
        Volt::route('my-leave', 'leave.mine')->name('leave.mine')->middleware('shop.tool:staff_leave');
        Volt::route('staff-attendance', 'staff-attendance.index')->name('staff-attendance.index')->middleware(['shop.access:users', 'shop.tool:attendance']);
        Volt::route('appointments', 'appointments.index')->name('appointments.index')->middleware(['shop.access:sales', 'shop.tool:appointments']);
        Volt::route('online-booking', 'online-booking.index')->name('online-booking.index')->middleware(['shop.access:sales', 'shop.tool:online_booking']);
        Volt::route('online-booking/setup', 'online-booking.setup')->name('online-booking.setup')->middleware(['shop.access:settings', 'shop.tool:online_booking']);
        Volt::route('memberships', 'memberships.index')->name('memberships.index')->middleware(['shop.access:customers', 'shop.tool:memberships']);
        Volt::route('check-ins', 'check-ins.index')->name('check-ins.index')->middleware(['shop.access:customers', 'shop.tool:check_ins']);
        Volt::route('biometric-devices', 'biometric-devices.index')->name('biometric-devices.index')->middleware(['shop.access:settings', 'shop.tool:biometric']);
        Volt::route('gift-vouchers', 'gift-vouchers.index')->name('gift-vouchers.index')->middleware(['shop.access:sales', 'shop.tool:vouchers']);
        Volt::route('broadcasts', 'broadcasts.index')->name('broadcasts.index')->middleware(['shop.access:customers', 'shop.tool:broadcasts']);
        Volt::route('job-cards', 'job-cards.index')->name('job-cards.index')->middleware(['shop.access:sales', 'shop.tool:job_cards']);
        Volt::route('job-cards/create', 'job-cards.create')->name('job-cards.create')->middleware(['shop.access:sales', 'shop.tool:job_cards']);
        Volt::route('job-cards/history', 'job-cards.history')->name('job-cards.history')->middleware(['shop.access:sales', 'shop.tool:job_cards']);
        Volt::route('job-cards/{jobCard}', 'job-cards.show')->name('job-cards.show')->whereNumber('jobCard')->middleware(['shop.access:sales', 'shop.tool:job_cards']);
        // A job card photo: private, shown in the page to the shop's own users who can open sales.
        Route::get('job-cards/photos/{photo}', fn (\App\Models\JobCardPhoto $photo) => \App\Actions\JobCardPhotos::response($photo))
            ->name('job-cards.photo')->whereNumber('photo')->middleware(['shop.access:sales', 'shop.tool:job_cards']);
        Volt::route('amc-contracts', 'amc-contracts.index')->name('amc-contracts.index')->middleware(['shop.access:sales', 'shop.tool:amc']);
        Volt::route('amc-contracts/create', 'amc-contracts.form')->name('amc-contracts.create')->middleware(['shop.access:sales', 'shop.tool:amc']);
        Volt::route('amc-contracts/{contract}', 'amc-contracts.show')->name('amc-contracts.show')->whereNumber('contract')->middleware(['shop.access:sales', 'shop.tool:amc']);

        // Hospitals & Clinics: patients, OPD, records, lab, dispensary, beds, theatre, claims (App\Enums\HealthTool).
        require __DIR__.'/health.php';

        // Education group: shop.tool 404s unless the shop is a school, college or academy (App\Enums\EducationTool).
        // A teacher limited to their own classes is narrowed further inside each screen (App\Support\ClassScope).
        Volt::route('students', 'students.index')->name('students.index')->middleware(['shop.access:students', 'shop.tool:students']);
        Volt::route('students/{student}', 'students.show')->name('students.show')->whereNumber('student')->middleware(['shop.access:students', 'shop.tool:students']);
        Volt::route('classes', 'classes.index')->name('classes.index')->middleware(['shop.access:students', 'shop.tool:students']);
        Volt::route('families/{customer}', 'families.show')->name('families.show')->whereNumber('customer')->middleware(['shop.access:students,fee-vouchers,fee-setup', 'shop.tool:students']);
        Volt::route('student-attendance', 'student-attendance.index')->name('student-attendance.index')->middleware(['shop.access:student-attendance', 'shop.tool:student_attendance']);
        Volt::route('fee-vouchers', 'fee-vouchers.index')->name('fee-vouchers.index')->middleware(['shop.access:fee-vouchers,fee-setup', 'shop.tool:fees']);
        Volt::route('fee-vouchers/{voucher}', 'fee-vouchers.show')->name('fee-vouchers.show')->whereNumber('voucher')->middleware(['shop.access:fee-vouchers,fee-setup', 'shop.tool:fees']);
        Volt::route('fee-setup', 'fee-setup.index')->name('fee-setup.index')->middleware(['shop.access:fee-setup', 'shop.tool:fees']);
        // A student's photo: private (the local disk), only for the school's own staff who may see that student.
        Route::get('students/{student}/photo', function (\App\Models\Student $student) {
            abort_unless($student->shop_id === auth()->user()->shop_id && \App\Support\ClassScope::allows(auth()->user(), $student->class_section_id), 404);
            $disk = \Illuminate\Support\Facades\Storage::disk(\App\Actions\Students::PHOTO_DISK);
            abort_if($student->photo_path === null || ! $disk->exists($student->photo_path), 404);

            return $disk->response($student->photo_path, 'student-'.$student->admission_no.'.'.pathinfo($student->photo_path, PATHINFO_EXTENSION), ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
        })->name('students.photo')->whereNumber('student')->middleware(['shop.access:students', 'shop.tool:students']);
        // Education P2: ID cards and certificates (PDFs, App\Services\*PdfService), exams, timetable, transport, batches.
        Route::get('students/{student}/id-card', function (\App\Models\Student $student, \App\Services\StudentCardPdfService $cards) {
            abort_unless($student->shop_id === auth()->user()->shop_id && \App\Support\ClassScope::allows(auth()->user(), $student->class_section_id), 404);

            return $cards->download($student);
        })->name('students.id-card')->whereNumber('student')->middleware(['shop.access:students', 'shop.tool:students']);
        Route::get('student-certificates/{certificate}', function (\App\Models\StudentCertificate $certificate, \App\Services\StudentCertificatePdfService $pdf) {
            abort_unless($certificate->shop_id === auth()->user()->shop_id, 404);
            abort_if(\App\Support\ClassScope::limited(auth()->user()), 403);

            return $pdf->download($certificate);
        })->name('students.certificate')->whereNumber('certificate')->middleware(['shop.access:students', 'shop.tool:students']);
        Volt::route('exams', 'exams.index')->name('exams.index')->middleware(['shop.access:exams', 'shop.tool:exams']);
        Volt::route('exams/{exam}', 'exams.show')->name('exams.show')->whereNumber('exam')->middleware(['shop.access:exams', 'shop.tool:exams']);
        // A college's semesters (classes taught in semesters): courses, marks, GPA, semester fees; the transcript PDF.
        Volt::route('semesters', 'semesters.index')->name('semesters.index')->middleware(['shop.access:exams', 'shop.tool:semesters']);
        Volt::route('semesters/{semester}', 'semesters.show')->name('semesters.show')->whereNumber('semester')
            ->middleware(['shop.access:exams', 'shop.tool:semesters']);
        Route::get('students/{student}/transcript', function (Student $student, TranscriptPdfService $pdf) {
            abort_unless($student->shop_id === auth()->user()->shop_id && ClassScope::allows(auth()->user(), $student->class_section_id), 404);

            return $pdf->download($student);
        })->name('students.transcript')->whereNumber('student')->middleware(['shop.access:students,exams', 'shop.tool:semesters']);
        Volt::route('timetable', 'timetable.index')->name('timetable.index')->middleware(['shop.access:timetable', 'shop.tool:timetable']);
        Volt::route('transport', 'transport.index')->name('transport.index')->middleware(['shop.access:transport', 'shop.tool:transport']);
        Volt::route('batches', 'batches.index')->name('batches.index')->middleware(['shop.access:batches', 'shop.tool:batches']);
        // The homework diary, and the library: loans, the catalogue, and the owner's rules (loan days, late fines).
        Volt::route('homework', 'homework.index')->name('homework.index')->middleware(['shop.access:homework', 'shop.tool:homework']);
        Volt::route('library', 'library.index')->name('library.index')->middleware(['shop.access:library', 'shop.tool:library']);
        Volt::route('library/books', 'library.books')->name('library.books')->middleware(['shop.access:library', 'shop.tool:library']);
        Volt::route('library/rules', 'library.rules')->name('library.rules')->middleware(['shop.access:settings', 'shop.tool:library']);

        // Food group P1: orders and the floor, the kitchen, the menu, setup, riders, bakery production and cake orders.
        Volt::route('food-orders', 'food-orders.index')->name('food-orders.index')->middleware(['shop.access:food-orders', 'shop.tool:food_orders']);
        Volt::route('food-orders/{order}', 'food-orders.show')->name('food-orders.show')->whereNumber('order')->middleware(['shop.access:food-orders', 'shop.tool:food_orders']);
        // Printed from the browser (App\Services\FoodPrintService): a kitchen ticket and an 80mm bill.
        Route::get('food-orders/{order}/kot/{kot}', fn (\App\Models\FoodOrder $order, int $kot, \App\Services\FoodPrintService $print) => $print->kot($order, $kot))
            ->name('food-orders.kot')->whereNumber(['order', 'kot'])->middleware(['shop.access:food-orders,kitchen', 'shop.tool:food_orders']);
        Route::get('food-orders/receipt/{sale}', fn (\App\Models\Sale $sale, \App\Services\FoodPrintService $print) => $print->receipt($sale))
            ->name('food-orders.receipt')->whereNumber('sale')->middleware(['shop.access:food-orders', 'shop.tool:food_orders']);
        Volt::route('kitchen', 'kitchen.index')->name('kitchen.index')->middleware(['shop.access:kitchen', 'shop.tool:kitchen']);
        Volt::route('menu', 'menu.index')->name('menu.index')->middleware(['shop.access:menu', 'shop.tool:menu']);
        Volt::route('food-setup', 'food-setup.index')->name('food-setup.index')->middleware(['shop.access:settings', 'shop.tool:food_orders']);
        Volt::route('food-setup/floor', 'food-setup.floor')->name('food-setup.floor')->middleware(['shop.access:settings', 'shop.tool:tables']);
        Volt::route('riders', 'riders.index')->name('riders.index')->middleware(['shop.access:food-orders', 'shop.tool:riders']);
        Volt::route('production', 'production.index')->name('production.index')->middleware(['shop.access:production', 'shop.tool:production,manufacturing']);
        // Company group P2: a factory's work orders (in-house or job work).
        Volt::route('work-orders', 'work-orders.index')->name('work-orders.index')->middleware(['shop.access:production', 'shop.tool:manufacturing']);
        // Parts planned down every level, a plan row of its own.
        Volt::route('work-orders/plan', 'work-orders.plan')->name('work-orders.plan')->middleware(['shop.access:production', 'shop.tool:manufacturing', 'shop.tool:production_planning']);
        // Bins, stock counts and branch restock levels.
        Route::prefix('warehouse')->name('warehouse.')->middleware(['shop.access:warehouse', 'shop.tool:warehouse'])->group(function () {
            Volt::route('/', 'warehouse.index')->name('index');
            Volt::route('bins/{location}', 'warehouse.bin')->name('bin')->whereNumber('location');
            Volt::route('counts', 'warehouse.counts')->name('counts');
            Volt::route('counts/{count}', 'warehouse.count')->name('count')->whereNumber('count');
            Volt::route('levels', 'warehouse.levels')->name('levels');
        });
        // Inspections, inspection plans and the quality problem log.
        Route::prefix('quality')->name('quality.')->middleware(['shop.access:quality', 'shop.tool:quality'])->group(function () {
            Volt::route('/', 'quality.index')->name('index');
            Volt::route('inspections/{inspection}', 'quality.inspection')->name('inspection')->whereNumber('inspection');
            Volt::route('plans', 'quality.plans')->name('plans');
            Volt::route('problems', 'quality.issues')->name('issues');
            Volt::route('defect-rates', 'quality.rates')->name('rates');
        });
        // Work centres, routings and load against capacity, on top of the production schedule.
        Route::prefix('capacity')->name('capacity.')->middleware(['shop.access:production', 'shop.tool:manufacturing', 'shop.tool:production_planning', 'shop.tool:capacity'])->group(function () {
            Volt::route('/', 'capacity.index')->name('index');
            Volt::route('routings', 'capacity.routings')->name('routings');
        });
        // The machine register, shared by capacity and maintenance: either opens it (the screen checks capacity's own needs).
        Volt::route('work-centres', 'work-centres.index')->name('work-centres.index')->middleware(['shop.access:production', 'shop.tool:manufacturing', 'shop.tool:capacity,maintenance']);
        Route::prefix('maintenance')->name('maintenance.')->middleware(['shop.access:production', 'shop.tool:manufacturing', 'shop.tool:maintenance'])->group(function () {
            Volt::route('/', 'maintenance.index')->name('index');
            Volt::route('jobs', 'maintenance.jobs')->name('jobs');
            Volt::route('jobs/{job}', 'maintenance.job')->name('job')->whereNumber('job');
        });
        Volt::route('work-orders/{workOrder}', 'work-orders.show')->name('work-orders.show')->whereNumber('workOrder')->middleware(['shop.access:production', 'shop.tool:manufacturing']);
        Volt::route('cake-orders', 'cake-orders.index')->name('cake-orders.index')->middleware(['shop.access:food-orders', 'shop.tool:cake_orders']);
        Volt::route('meal-plans', 'meal-plans.index')->name('meal-plans.index')->middleware(['shop.access:food-orders', 'shop.tool:meal_plans']);
        Volt::route('food-reports', 'food-reports.index')->name('food-reports.index')->middleware(['shop.access:reports', 'shop.tool:food_orders']);

        // Food group P2: catering, reservations, printers, delivery platforms, the table QR posters.
        Volt::route('catering', 'catering.index')->name('catering.index')->middleware(['shop.access:catering', 'shop.tool:catering']);
        Volt::route('catering/{event}', 'catering.show')->name('catering.show')->whereNumber('event')->middleware(['shop.access:catering', 'shop.tool:catering']);
        Route::get('catering/{event}/quote', fn (\App\Models\CateringEvent $event, \App\Services\CateringQuotePdfService $quotes) => $quotes->download($event))
            ->name('catering.quote')->whereNumber('event')->middleware(['shop.access:catering', 'shop.tool:catering']);
        Route::get('catering/{event}/sheet', fn (CateringEvent $event, CateringBeoPdfService $sheets) => $sheets->download($event))
            ->name('catering.beo')->whereNumber('event')->middleware(['shop.access:catering', 'shop.tool:catering']);
        Volt::route('reservations', 'reservations.index')->name('reservations.index')->middleware(['shop.access:food-orders', 'shop.tool:reservations']);
        Volt::route('printers', 'printers.index')->name('printers.index')->middleware(['shop.access:settings', 'shop.tool:food_orders']);
        Volt::route('platform-orders', 'platform-orders.index')->name('platform-orders.index')->middleware(['shop.access:food-orders', 'shop.tool:platforms']);
        Route::get('food-setup/tables/{table}/qr', fn (\App\Models\DiningTable $table, \App\Services\TableQrPdfService $posters) => $posters->download($table))
            ->name('food-setup.table-qr')->whereNumber('table')->middleware(['shop.access:settings', 'shop.tool:qr_ordering']);

        // Enquiries (shared tool): companies, schools, distributors, and gyms or trainers that switch it on.
        Volt::route('enquiries', 'enquiries.index')->name('enquiries.index')->middleware(['shop.access:customers', 'shop.tool:enquiries']);

        // Courier & Logistics group.
        Volt::route('parcels', 'parcels.index')->name('parcels.index')->middleware(['shop.access:parcels', 'shop.tool:parcels']);
        Volt::route('parcels/create', 'parcels.form')->name('parcels.create')->middleware(['shop.access:parcels', 'shop.tool:parcels']);
        Volt::route('parcels/import', 'parcels.import')->name('parcels.import')->middleware(['shop.access:parcels', 'shop.tool:parcels']);
        Volt::route('parcels/{parcel}', 'parcels.show')->name('parcels.show')->whereNumber('parcel')->middleware(['shop.access:parcels', 'shop.tool:parcels']);
        Volt::route('parcels/{parcel}/edit', 'parcels.form')->name('parcels.edit')->whereNumber('parcel')->middleware(['shop.access:parcels', 'shop.tool:parcels']);
        Route::get('parcels/{parcel}/label', fn (\App\Models\Consignment $parcel, \App\Services\ParcelLabelPdfService $labels) => $labels->download(auth()->user()->shop, collect([$parcel]), \App\Services\ParcelLabelPdfService::LAYOUT_STICKER))
            ->name('parcels.label')->whereNumber('parcel')->middleware(['shop.access:parcels', 'shop.tool:parcels']);
        // Proof of delivery is on the private disk: opened only by whoever may see the parcel.
        Route::get('parcels/{parcel}/photo', function (\App\Models\Consignment $parcel) {
            $disk = \Illuminate\Support\Facades\Storage::disk(\App\Actions\ParcelDeliveries::PHOTO_DISK);
            abort_unless($parcel->delivery_photo_path !== null && $disk->exists($parcel->delivery_photo_path), 404);

            return $disk->response($parcel->delivery_photo_path, null, ['Cache-Control' => 'private, max-age=3600']);
        })->name('parcels.photo')->whereNumber('parcel')->middleware(['shop.access:parcels', 'shop.tool:parcels']);
        Volt::route('pickups', 'pickups.index')->name('pickups.index')->middleware(['shop.access:parcel-dispatch', 'shop.tool:pickups']);
        Volt::route('run-sheets', 'run-sheets.index')->name('run-sheets.index')->middleware(['shop.access:parcel-dispatch', 'shop.tool:courier_riders']);
        Volt::route('run-sheets/{sheet}', 'run-sheets.show')->name('run-sheets.show')->whereNumber('sheet')->middleware(['shop.access:parcel-dispatch', 'shop.tool:courier_riders']);
        Volt::route('courier-riders', 'courier-riders.index')->name('courier-riders.index')->middleware(['shop.access:parcel-dispatch', 'shop.tool:courier_riders']);
        // The rider's phone. No shop.access: whoever is an active rider (CourierRider::forUser) sees their own parcels, and nothing else.
        Volt::route('my-parcels', 'rider.home')->name('rider.home')->middleware('shop.tool:courier_riders');
        Route::controller(\App\Http\Controllers\RiderController::class)->prefix('my-parcels')->name('rider.')->middleware(['shop.tool:courier_riders', 'throttle:120,1'])->group(function () {
            Route::post('{parcel}/delivered', 'deliver')->whereNumber('parcel')->name('deliver');
            Route::post('{parcel}/not-delivered', 'fail')->whereNumber('parcel')->name('fail');
            Route::post('{parcel}/handed-back', 'handBack')->whereNumber('parcel')->name('hand-back');
            Route::post('{parcel}/try-again', 'tryAgain')->whereNumber('parcel')->name('try-again');
            Route::post('{parcel}/code', 'sendCode')->whereNumber('parcel')->name('code');
            Route::post('pickups/{pickup}/collected', 'collect')->whereNumber('pickup')->name('collect');
        });
        // Courier Network: bags and trips between branches.
        Volt::route('hubs', 'parcel-hubs.index')->name('parcel-hubs.index')->middleware(['shop.access:parcel-hubs', 'shop.tool:parcel_hubs']);
        Volt::route('hubs/bags/{bag}', 'parcel-hubs.bag')->name('parcel-hubs.bag')->whereNumber('bag')->middleware(['shop.access:parcel-hubs', 'shop.tool:parcel_hubs']);
        Volt::route('franchises', 'franchises.index')->name('franchises.index')->middleware(['shop.access:franchises', 'shop.tool:parcel_franchises']);
        Volt::route('franchises/{franchise}', 'franchises.show')->name('franchises.show')->whereNumber('franchise')->middleware(['shop.access:franchises', 'shop.tool:parcel_franchises']);
        Volt::route('hubs/trips/{manifest}', 'parcel-hubs.trip')->name('parcel-hubs.trip')->whereNumber('manifest')->middleware(['shop.access:parcel-hubs', 'shop.tool:parcel_hubs']);
        Volt::route('cod-cash', 'cod.index')->name('cod.index')->middleware(['shop.access:cod-cash', 'shop.tool:cod_payouts']);
        Volt::route('cod-cash/pay/{customer}', 'cod.pay')->name('cod.pay')->whereNumber('customer')->middleware(['shop.access:cod-cash', 'shop.tool:cod_payouts', 'courier.office']);
        Volt::route('cod-cash/payouts/{payout}', 'cod.payout')->name('cod.payout')->whereNumber('payout')->middleware(['shop.access:cod-cash', 'shop.tool:cod_payouts', 'courier.office']);
        Volt::route('partner-couriers', 'parcel-forwards.index')->name('parcel-forwards.index')->middleware(['shop.access:parcel-dispatch', 'shop.tool:parcel_forwarding']);
        Route::get('parcels/{parcel}/partner-label', \App\Http\Controllers\PartnerLabelController::class)->name('parcel-forwards.label')->whereNumber('parcel')->middleware(['shop.access:parcel-dispatch', 'shop.tool:parcel_forwarding']);
        Volt::route('shipper-invoices', 'shipper-invoices.index')->name('shipper-invoices.index')->middleware(['shop.access:cod-cash', 'shop.tool:shipper_invoices', 'courier.office']);
        Route::get('shipper-invoices/{sale}/parcels', function (\App\Models\Sale $sale, \App\Services\ShipperStatementPdfService $statements) {
            abort_unless(\App\Actions\ShipperInvoices::made(auth()->user()->shop_id)->whereKey($sale->id)->exists(), 404);

            return request()->query('as') === 'csv' ? app(\App\Services\ParcelListCsvService::class)->invoice($sale) : $statements->download($sale);
        })->name('shipper-invoices.statement')->whereNumber('sale')->middleware(['shop.access:cod-cash', 'shop.tool:shipper_invoices', 'courier.office']);
        Volt::route('courier-setup', 'courier-setup.index')->name('courier-setup.index')->middleware(['shop.access:parcel-setup', 'shop.tool:parcels']);

        // Company group P1: quotations and proforma invoices (another shop's are out of scope, so 404).
        Volt::route('quotations', 'quotations.index')->name('quotations.index')->middleware(['shop.access:sales', 'shop.tool:quotations']);
        Route::get('quotations/{quotation}/pdf', fn (\App\Models\Quotation $quotation, \App\Services\QuotationPdfService $pdf) => $pdf->download($quotation))
            ->name('quotations.pdf')->whereNumber('quotation')->middleware(['shop.access:sales', 'shop.tool:quotations']);
        // Company group P1, agencies: projects billed by milestone, retainers that bill themselves.
        Volt::route('proposals', 'proposals.index')->name('proposals.index')->middleware(['shop.access:sales', 'shop.tool:proposals']);
        // Projects access shows the work; the amounts and billing on them need Sales (App\Support\ProjectScope).
        Volt::route('projects', 'projects.index')->name('projects.index')->middleware(['shop.access:projects,sales', 'shop.tool:projects']);
        Volt::route('projects/{project}', 'projects.show')->name('projects.show')->whereNumber('project')->middleware(['shop.access:projects,sales', 'shop.tool:projects']);
        // A file handed over on a project.
        Route::get('project-files/{version}', function (\App\Models\DeliverableVersion $version) {
            abort_unless(\App\Support\ProjectScope::allows(auth()->user(), $version->load('deliverable')->deliverable->project_id), 404);

            return $version->download();
        })->name('projects.file')->whereNumber('version')->middleware(['shop.access:projects,sales', 'shop.tool:projects', 'shop.tool:deliverables']);
        // The task board, a plan row of its own on top of projects.
        Volt::route('tasks', 'tasks.index')->name('tasks.index')->middleware(['shop.access:projects,sales', 'shop.tool:projects', 'shop.tool:project_tasks']);
        // Company group P2: hours on projects; anyone who can see projects logs their own.
        Volt::route('timesheets', 'timesheets.index')->name('timesheets.index')->middleware(['shop.access:projects,sales', 'shop.tool:projects']);
        Volt::route('retainers', 'retainers.index')->name('retainers.index')->middleware(['shop.access:sales', 'shop.tool:retainers']);

        Volt::route('balance-loads', 'balance-loads.create')->name('balance-loads.index')->middleware('shop.access:balance-loads');
        Volt::route('balance-loads/history', 'balance-loads.history')->name('balance-loads.history')->middleware('shop.access:balance-loads');

        Volt::route('wallet-loads', 'wallet-loads.create')->name('wallet-loads.index')->middleware('shop.access:wallet-loads');
        Volt::route('wallet-loads/history', 'wallet-loads.history')->name('wallet-loads.history')->middleware('shop.access:wallet-loads');

        Volt::route('bills', 'bills.create')->name('bills.index')->middleware('shop.access:bills');
        Volt::route('bills/history', 'bills.history')->name('bills.history')->middleware('shop.access:bills');

        Volt::route('repairs', 'repairs.create')->name('repairs.index')->middleware('shop.access:repairs');
        Volt::route('repairs/history', 'repairs.history')->name('repairs.history')->middleware('shop.access:repairs');

        Volt::route('buybacks', 'buybacks.index')->name('buybacks.index')->middleware('shop.access:buybacks');

        Volt::route('services', 'services.create')->name('services.index')->middleware('shop.access:services');
        Volt::route('services/history', 'services.history')->name('services.history')->middleware('shop.access:services');

        Volt::route('online-orders', 'online-orders.index')->name('online-orders.index')->middleware('shop.access:online-orders');
        Volt::route('online-orders/{order}', 'online-orders.show')->name('online-orders.show')->whereNumber('order')->middleware('shop.access:online-orders');
        Volt::route('whatsapp-orders', 'whatsapp-orders.index')->name('whatsapp-orders.index')->middleware('shop.access:whatsapp-orders');
        Volt::route('whatsapp-orders/{order}', 'whatsapp-orders.show')->name('whatsapp-orders.show')->middleware('shop.access:whatsapp-orders');
        Route::get('whatsapp-orders/{order}/slip', function (\App\Models\WhatsAppOrder $order, \Illuminate\Http\Request $request) {
            // Route binding already limits {order} to the viewer's shop; checked again here.
            abort_unless(auth()->user()->shop?->whatsapp_ordering_enabled, 403);
            abort_unless($order->shop_id === auth()->user()->shop_id, 404);
            $disk = \Illuminate\Support\Facades\Storage::disk(\App\Services\WhatsApp\WhatsAppChatbot::SLIP_DISK);
            abort_if($order->payment_slip_path === null || ! $disk->exists($order->payment_slip_path), 404);

            $name = $order->orderNumber().'-payment.'.pathinfo($order->payment_slip_path, PATHINFO_EXTENSION);
            $headers = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];

            return $request->boolean('download')
                ? $disk->download($order->payment_slip_path, $name, $headers)
                : $disk->response($order->payment_slip_path, $name, $headers);
        })->name('whatsapp-orders.slip')->middleware('shop.access:whatsapp-orders');
        Volt::route('customer-messages', 'whatsapp-messages.index')->name('whatsapp-messages.index')->middleware('shop.access:whatsapp-messages');

        Volt::route('marketing', 'marketing.index')->name('marketing.index')->middleware('shop.access:marketing-analytics');
        Volt::route('marketing/posts', 'marketing.posts')->name('marketing.posts')->middleware('shop.access:marketing');
        Volt::route('marketing/posts/{post}', 'marketing.post')->name('marketing.posts.show')->middleware('shop.access:marketing');
        Volt::route('marketing/reviews', 'marketing.reviews')->name('marketing.reviews')->middleware('shop.access:marketing');
        Volt::route('marketing/qr', 'marketing.qr')->name('marketing.qr')->middleware('shop.access:marketing');
        Volt::route('marketing/ads', 'marketing.ads')->name('marketing.ads')->middleware('shop.access:marketing-ads');
        Volt::route('marketing/ads/new', 'marketing.ad-create')->name('marketing.ads.create')->middleware('shop.access:marketing-ads');
        Volt::route('marketing/ads/{campaign}', 'marketing.ad')->name('marketing.ads.show')->middleware('shop.access:marketing-ads');
        Route::get('marketing/qr/{post}/{format}', function (\App\Models\MarketingPost $post, string $format, \App\Services\Marketing\QrCodeService $qrCodes) {
            $shop = auth()->user()->shop;
            abort_unless(($shop->usesWhatsApp() || $shop->social_enabled) && $post->kind === \App\Enums\PostKind::QrCode && in_array($format, ['png', 'pdf'], true), 404);
            $filename = \Illuminate\Support\Str::slug($post->title).'-qr.'.$format;

            if ($format === 'pdf') {
                return response($qrCodes->posterPdf($shop, $post), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$filename.'"']);
            }

            $link = $qrCodes->link($shop, $post);
            abort_if($link === null, 404);

            return response($qrCodes->png($link, 16), 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment; filename="'.$filename.'"']);
        })->name('marketing.qr.download')->middleware('shop.access:marketing');

        Volt::route('nadra-verifications', 'nadra-verifications.create')->name('nadra-verifications.index')->middleware('shop.access:nadra-verifications');
        Volt::route('nadra-verifications/history', 'nadra-verifications.history')->name('nadra-verifications.history')->middleware('shop.access:nadra-verifications');

        Volt::route('expenses', 'expenses.index')->name('expenses.index')->middleware('shop.access:expenses');

        Volt::route('reports', 'reports.hub')->name('reports.index')->middleware('shop.access:reports');
        Volt::route('reports/screens', 'reports.index')->name('reports.screens')->middleware('shop.access:reports');
        Volt::route('gross-profit', 'reports.profit')->name('profit.index')->middleware('shop.access:reports');
        // Reports on the hub (App\Support\ReportCards): the reports permission, plus the screen each one reads.
        Volt::route('reports/sales', 'reports.sales')->name('reports.sales')->middleware(['shop.access:reports', 'shop.access:sales']);
        Volt::route('reports/purchases', 'reports.purchases')->name('reports.purchases')->middleware(['shop.access:reports', 'shop.access:stock-ins']);
        Volt::route('reports/sales-tax', 'reports.sales-tax')->name('reports.sales-tax')->middleware(['shop.access:reports', 'shop.access:sales']);
        Volt::route('reports/sales-returns', 'reports.sales-returns')->name('reports.sales-returns')->middleware(['shop.access:reports', 'shop.access:sales-returns']);
        Volt::route('reports/stock', 'reports.stock')->name('reports.stock')->middleware(['shop.access:reports', 'shop.access:products', 'shop.module:stock']);
        Volt::route('reports/stock-movements', 'reports.stock-movements')->name('reports.stock-movements')->middleware(['shop.access:reports', 'shop.access:products', 'shop.module:stock']);
        Volt::route('reports/promotions', 'reports.promotions')->name('reports.promotions')->middleware(['shop.access:reports', 'shop.access:promotions']);
        Volt::route('reports/client-visits', 'reports.client-visits')->name('reports.client-visits')->middleware(['shop.access:reports', 'shop.access:customers', 'shop.tool:client_notes']);
        Volt::route('reports/appointments', 'reports.appointments')->name('reports.appointments')->middleware(['shop.access:reports', 'shop.access:sales', 'shop.tool:appointments']);
        Volt::route('reports/job-cards', 'reports.job-cards')->name('reports.job-cards')->middleware(['shop.access:reports', 'shop.access:sales', 'shop.tool:job_cards']);
        Volt::route('reports/production', 'reports.production')->name('reports.production')->middleware(['shop.access:reports', 'shop.access:production', 'shop.tool:production,manufacturing']);
        Volt::route('reports/staff-utilisation', 'reports.staff-utilisation')->name('reports.staff-utilisation')
            ->middleware(['shop.access:reports', 'shop.access:projects', 'shop.tool:projects']);
        Volt::route('reports/project-profit', 'reports.project-profit')->name('reports.project-profit')->middleware(['shop.access:reports', 'shop.access:sales', 'shop.access:payroll', 'shop.tool:projects']);
        Volt::route('reports/manufacturing', 'reports.manufacturing')->name('reports.manufacturing')->middleware(['shop.access:reports', 'shop.access:production', 'shop.tool:manufacturing']);
        Volt::route('reports/network', 'reports.courier-network')->name('reports.courier-network')->middleware(['shop.access:reports', 'shop.access:parcels', 'shop.tool:parcel_hubs', 'courier.office']);
        Volt::route('reports/parcels', 'reports.courier')->name('reports.courier')->middleware(['shop.access:reports', 'shop.access:parcels', 'shop.tool:parcels']);
        Volt::route('reports/catering', 'reports.catering')->name('reports.catering')->middleware(['shop.access:reports', 'shop.access:catering', 'shop.tool:catering']);
        Volt::route('store-credit', 'store-credit.index')->name('store-credit.index')->middleware('shop.access:reports');
        Volt::route('prescriptions', 'prescriptions.index')->name('prescriptions.index')->middleware('shop.access:reports');

        Volt::route('party-ledger', 'party-ledger.index')->name('party-ledger.index')->middleware('shop.access:party-ledger');
        Volt::route('cash-balances', 'cash-balances.index')->name('cash-balances.index')->middleware('shop.access:cash-balances');
        // Retail: a cashier's own shift, opened with a float and closed with a count.
        Volt::route('cash-shifts', 'cash-shifts.index')->name('cash-shifts.index')->middleware(['shop.access:sales', 'shop.tool:cash_shifts']);
        // Clothing: alterations with pickup dates, and items held on layaway against a deposit.
        Volt::route('alterations', 'alterations.index')->name('alterations.index')->middleware(['shop.access:sales', 'shop.tool:alterations']);
        Volt::route('layaways', 'layaways.index')->name('layaways.index')->middleware(['shop.access:sales', 'shop.tool:layaway']);
        Volt::route('layaways/{layaway}', 'layaways.show')->name('layaways.show')->whereNumber('layaway')->middleware(['shop.access:sales', 'shop.tool:layaway']);

        Volt::route('settings', 'settings.index')->name('settings.index')->middleware('shop.access:settings,users,shop-accounts,settings-categories,settings-networks,settings-bill-config,settings-percentage,settings-brands,settings-branding,settings-services,settings-integrations');

        // Online P2: back from Shopify's or WooCommerce's approval page (O9), Daraz files (O6), website requests (O9).
        Route::get('storefronts/shopify/callback', [\App\Http\Controllers\Store\StorefrontConnectController::class, 'shopify'])->name('storefronts.shopify.callback')->middleware(['shop.access:settings-integrations', 'shop.tool:storefronts']);
        Route::get('storefronts/woocommerce/return', [\App\Http\Controllers\Store\StorefrontConnectController::class, 'wooCommerce'])->name('storefronts.woocommerce.return')->middleware(['shop.access:settings-integrations', 'shop.tool:storefronts']);
        Volt::route('daraz', 'daraz.index')->name('daraz.index')->middleware(['shop.access:sales', 'shop.tool:marketplace']);
        Volt::route('website-request', 'website-requests.index')->name('website-requests.index')->middleware(['shop.access:settings', 'shop.tool:website']);

        Volt::route('users', 'users.index')->name('users.index')->middleware('shop.access:users');
        Volt::route('branches', 'branches.index')->name('branches.index')->middleware('shop.access:branches');
        // Round B, B2: stock moved between branches.
        Volt::route('stock-transfers', 'stock-transfers.index')->name('stock-transfers.index')->middleware('shop.access:stock-transfers');
        Volt::route('stock-transfers/create', 'stock-transfers.form')->name('stock-transfers.create')->middleware('shop.access:stock-transfers');
        Volt::route('stock-transfers/{transfer}/edit', 'stock-transfers.form')->name('stock-transfers.edit')->whereNumber('transfer')->middleware('shop.access:stock-transfers');
        Volt::route('stock-transfers/{transfer}', 'stock-transfers.show')->name('stock-transfers.show')->whereNumber('transfer')->middleware('shop.access:stock-transfers');
        });
    });

    Route::middleware('super.admin')->prefix('admin')->name('admin.')->group(function () {
        Volt::route('/', 'admin.dashboard')->name('dashboard');
        Volt::route('integrations', 'admin.integrations')->name('integrations');
        Volt::route('plans', 'admin.plans')->name('plans');
        Volt::route('plan-moves', 'admin.plan-moves')->name('plan-moves');
        Volt::route('addons', 'admin.addons')->name('addons');
        Volt::route('backups', 'admin.backups')->name('backups');
        Route::get('backups/{run}/download', function (\App\Models\BackupRun $run) {
            $local = \Illuminate\Support\Facades\Storage::disk(config('backup.local_disk'));

            if ($run->local_path && $local->exists($run->local_path)) {
                return $local->download($run->local_path, $run->archive_name);
            }

            abort_unless($run->remote_path, 404);

            return redirect()->away(\Illuminate\Support\Facades\Storage::disk(config('backup.remote_disk'))->temporaryUrl($run->remote_path, now()->addMinutes(10)));
        })->name('backups.download');
        Volt::route('payments', 'admin.payments')->name('payments');
        Volt::route('payment-accounts', 'admin.payment-accounts')->name('payment-accounts');
        Volt::route('website-requests', 'admin.website-requests.index')->name('website-requests');
        Volt::route('website-requests/{websiteRequest}', 'admin.website-requests.show')->name('website-requests.show')->whereNumber('websiteRequest');
        Volt::route('support', 'admin.support.index')->name('support');
        Volt::route('support/{ticket}', 'admin.support.show')->name('support.show')->whereNumber('ticket');
        Route::get('support/attachments/{attachment}', fn (\App\Models\SupportTicketAttachment $attachment) => $attachment->response())
            ->whereNumber('attachment')->name('support.attachment');
        Route::get('payments/{payment}/proof', function (\App\Models\SubscriptionPayment $payment) {
            abort_unless($payment->proof_path && \Illuminate\Support\Facades\Storage::disk(\App\Services\Billing\SubscriptionPaymentService::PROOF_DISK)->exists($payment->proof_path), 404);

            return \Illuminate\Support\Facades\Storage::disk(\App\Services\Billing\SubscriptionPaymentService::PROOF_DISK)->response($payment->proof_path, null, ['X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; img-src 'self'"]);
        })->name('payments.proof');
        Volt::route('shops/create', 'admin.shops.create')->name('shops.create');
        Volt::route('shops/{shop}', 'admin.shops.show')->name('shops.show');

        Route::get('shops/{shop}/billing/invoices/{invoice}/pdf', function (\App\Models\Shop $shop, int $invoice, \App\Services\SubscriptionInvoicePdfService $pdf) {
            return $pdf->download(\App\Models\SubscriptionInvoice::where('shop_id', $shop->id)->findOrFail($invoice));
        })->name('shops.billing.invoices.pdf');
    });
});

require __DIR__.'/auth.php';
