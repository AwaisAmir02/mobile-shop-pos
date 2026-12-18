<?php

namespace App\Support;

use App\Enums\BusinessGroup;
use App\Enums\FeatureKey;
use App\Models\Plan;
use Illuminate\Support\Collection;

/**
 * The pricing page's copy (one page with a business-type dropdown, 2026-12-18;
 * /pricing/{group} opens it on that type). Plans come from Plan::availableTo():
 * every group sells only its own plans, so a group with no active plans shows
 * none. What a plan includes is its own lines (Plan::pricingLines): every
 * feature and tool of its group, the ones it leaves out struck through. Copy
 * here says only what is built.
 */
class SitePricing
{
    /** @return list<string> what every plan includes, whatever the business */
    public static function includedEverywhere(): array
    {
        return [
            'Sales, invoices & receipts',
            'Returns with credit notes, refunds or store credit',
            'One-step exchanges',
            'Promotions with start and end dates',
            'Inventory with FIFO batch costing',
            'Cartons, packs & pieces',
            'Udhaar & customer ledger',
            'Vendors & party ledger statements',
            'Cash & Balances: cash, JazzCash, Easypaisa & bank',
            'Expenses',
            'Gross profit & reports with Excel / PDF export',
            'Stock write-offs',
            'Staff roles & permissions',
            'Guide on every screen in Roman Urdu & English',
            'Help & support tickets',
        ];
    }

    /** The cheapest plan this group can sign up to (its "From Rs …" on /pricing), or null with no plans. */
    public static function cheapestPlan(BusinessGroup $group): ?Plan
    {
        return Plan::availableTo($group)->sortBy(fn (Plan $plan) => (float) $plan->price)->first();
    }

    /** Questions every pricing page answers. @return list<array{0: string, 1: string}> */
    public static function commonFaqs(): array
    {
        return [
            ['Do I need to install anything?', 'No. HisabOKitab runs in your browser on a phone, tablet or computer. Log in and start selling.'],
            ['Who pays for Meta ads?', 'Ads are billed by Meta directly to your own ad account. HisabOKitab never charges you for ad spend, and you confirm the maximum spend before any ad goes live.'],
            ['Can I run more than one branch?', 'Yes. Each plan includes a set number of branches, and you can add more with a monthly or yearly branch add-on. Products and customers are shared by every branch; each branch records its own sales, stock-ins, udhaar and expenses, and you see them side by side. Stock is one shared pool until you switch on stock per branch in Settings: then each branch sells only what it holds, and stock moves between branches on transfers.'],
            ['Can I keep using WhatsApp Business on my phone?', 'Yes. Your number stays usable in the WhatsApp Business app while HisabOKitab handles chatbot orders and messages.'],
            ['Is my shop’s data private?', 'Yes. Every shop’s records are isolated from every other shop, and staff only see the screens you allow.'],
        ];
    }

    /** The /pricing page's own question about plans per kind of business. */
    public static function perTypeFaq(): array
    {
        return ['Do prices depend on my kind of business?', 'Yes. Choose your kind of business to see its own plans. Each plan lists every feature and tool that kind of business uses: the ones it includes are ticked, with any limit beside them, and the ones it doesn’t are crossed out, so you can see exactly what moving up a plan adds.'];
    }

    /**
     * A group page's questions: its tools, whether these plans are its own,
     * and which of its plans include purchase orders and payroll (from the
     * plan data, and only for features this group's plans can sell).
     *
     * @param  Collection<int, Plan>  $plans
     * @return list<array{0: string, 1: string}>
     */
    public static function groupFaqs(BusinessGroup $group, Collection $plans): array
    {
        $faqs = [
            ['Do returns, store credit and promotions cost extra?', 'No. Returns with credit notes, store credit, exchanges, promotions and pack selling are part of every plan, whichever kind of business you run.'],
            ['What do the crossed-out lines mean?', 'A crossed-out line is a feature or tool that plan doesn’t include. A line with “for restaurants” or “for gyms” after it is only for that kind of business; every other line is for all of them.'],
            ['Are these plans made for '.$group->inSentence().'?', 'Yes. These plans are made for '.$group->inSentence().': each one lists only the features your kind of business uses, priced for it.'],
        ];

        if ($plans->isNotEmpty() && ($answer = self::addonsAnswer($group, $plans)) !== '') {
            $faqs[] = [self::addonsQuestion($group), $answer];
        }

        return [...self::commonFaqs(), ...$faqs];
    }

    /** @return list<FeatureKey> purchase orders and payroll, as far as this group's plans can sell them */
    protected static function addonFeatures(BusinessGroup $group): array
    {
        return array_values(array_filter([FeatureKey::PurchaseOrders, FeatureKey::Payroll], fn (FeatureKey $feature) => in_array($feature, $group->planFeatures(), true)));
    }

    protected static function addonsQuestion(BusinessGroup $group): string
    {
        return count(self::addonFeatures($group)) === 2 ? 'Do purchase orders and payroll cost extra?' : 'Does payroll cost extra?';
    }

    /** Which plans include purchase orders and payroll, said from the plan data so the answer can't go stale. */
    protected static function addonsAnswer(BusinessGroup $group, Collection $plans): string
    {
        $features = self::addonFeatures($group);

        if ($features === []) {
            return '';
        }

        $sentence = function (FeatureKey $feature) use ($plans): string {
            $names = $plans->filter(fn (Plan $plan) => $plan->includes($feature))->pluck('name');
            $what = ucfirst($feature === FeatureKey::PurchaseOrders ? 'purchase orders are' : 'payroll is');

            return match (true) {
                $names->count() === $plans->count() => $what.' included in every plan.',
                $names->isEmpty() => $what.' a monthly add-on on every plan.',
                default => $what.' included in '.$names->join(', ', ' and ').'.',
            };
        };

        $inEveryPlan = $plans->every(fn (Plan $plan) => collect($features)->every(fn (FeatureKey $feature) => $plan->includes($feature)));

        return implode(' ', array_map($sentence, $features)).($inEveryPlan
            ? ' Extra branches and product packs are available as add-ons from Billing inside the app.'
            : ' On a plan without one, add it as a monthly add-on from Billing inside the app, along with extra branches and product packs.');
    }
}
