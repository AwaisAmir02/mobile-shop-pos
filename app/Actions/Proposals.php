<?php

namespace App\Actions;

use App\Enums\CompanyTool;
use App\Enums\EnquiryOutcome;
use App\Enums\ProposalStatus;
use App\Models\Customer;
use App\Models\Enquiry;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\ForeignMoney;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Proposals, or scopes of work (CompanyTool::Proposals).
 *
 * While open one can be changed or withdrawn. The client accepts it on its
 * private link (ProposalController) by typing their name; that name, the day,
 * their IP address and the time are kept as the record, and from then on
 * nothing on it changes. No code is sent to a phone.
 *
 * Someone who isn't a customer yet becomes one only when the project starts:
 * an unanswered proposal adds nobody to the customer list. An enquiry it was
 * made from is won when it is accepted.
 */
class Proposals
{
    /**
     * Saves a new proposal, or an open one.
     *
     * @param  array{title?: mixed, customerId?: mixed, enquiryId?: mixed, clientName?: mixed, clientBusiness?: mixed, clientPhone?: mixed, clientEmail?: mixed, intro?: mixed, terms?: mixed, currency?: mixed, dueOn?: mixed, validUntil?: mixed, sections?: list<array{title?: mixed, body?: mixed, amount?: mixed}>}  $data
     */
    public static function save(?Proposal $proposal, int $shopId, array $data, ?int $userId): Proposal
    {
        $text = fn (string $key, int $max) => ($value = trim((string) ($data[$key] ?? ''))) === '' ? null : mb_substr($value, 0, $max);
        $title = $text('title', 150) ?? throw ValidationException::withMessages(['title' => 'Give the proposal a title: what the work is.']);
        $dates = [];

        foreach (['dueOn' => 'Enter the day the work is due, or leave it blank.', 'validUntil' => 'Enter the last day it can be accepted, or leave it blank.'] as $key => $message) {
            $dates[$key] = filled($data[$key] ?? null) ? (string) $data[$key] : null;

            if ($dates[$key] !== null && (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dates[$key], $d) || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1]))) {
                throw ValidationException::withMessages([$key => $message]);
            }
        }

        $attributes = [
            'title' => $title,
            'intro' => $text('intro', 5000),
            'terms' => $text('terms', 5000),
            'currency' => ForeignMoney::currency($data['currency'] ?? null),
            'due_on' => $dates['dueOn'],
            'valid_until' => $dates['validUntil'],
        ] + self::client($shopId, $data, $text);
        $sections = self::sectionRows($data['sections'] ?? []);

        return DB::transaction(function () use ($proposal, $shopId, $data, $attributes, $sections, $userId) {
            if ($proposal === null) {
                $enquiry = filled($data['enquiryId'] ?? null) ? Enquiry::withoutGlobalScopes()->where('shop_id', $shopId)->find((int) $data['enquiryId']) : null;
                $number = (int) Proposal::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->max('number') + 1;
                $proposal = Proposal::create($attributes + ['shop_id' => $shopId, 'number' => $number, 'status' => ProposalStatus::Open, 'token' => Str::random(40), 'enquiry_id' => $enquiry?->id, 'user_id' => $userId]);
            } else {
                $proposal = self::lockOpen($proposal);
                $proposal->update($attributes);
                $proposal->sections()->delete();
            }

            foreach ($sections as $position => $row) {
                $proposal->sections()->create($row + ['shop_id' => $shopId, 'position' => $position]);
            }

            return $proposal->fresh('sections');
        });
    }

    /** Taken back: its link says so, and it can't be accepted. */
    public static function withdraw(Proposal $proposal): void
    {
        DB::transaction(fn () => self::lockOpen($proposal)->update(['status' => ProposalStatus::Withdrawn, 'withdrawn_at' => now()]));
    }

    /**
     * The client accepts on the private link. $version is what they were
     * shown (Proposal::version): if it was changed since, they read it again.
     */
    public static function accept(Proposal $proposal, string $name, string $version, ?string $ip): void
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        // A name, not a tick or a dot.
        if (preg_match_all('/\pL/u', $name) < 2 || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'Type your full name to accept.']);
        }

        DB::transaction(function () use ($proposal, $name, $version, $ip) {
            $proposal = self::lockOpen($proposal, 'name');

            if ($proposal->isExpired()) {
                throw ValidationException::withMessages(['name' => 'This proposal was open until '.$proposal->valid_until->format('d M Y').'. Ask for a new date.']);
            }

            if (! hash_equals($proposal->version(), $version)) {
                throw ValidationException::withMessages(['name' => 'This proposal was changed after you opened it. Read it again, then accept.']);
            }

            $proposal->update([
                'status' => ProposalStatus::Accepted,
                'accepted_name' => $name,
                'accepted_on' => BatchExpiry::today(),
                'accepted_ip' => $ip,
                'accepted_at' => now(),
            ]);

            $enquiry = $proposal->enquiry_id !== null ? Enquiry::withoutGlobalScopes()->find($proposal->enquiry_id) : null;

            if ($enquiry?->isOpen()) {
                Enquiries::convert($enquiry, EnquiryOutcome::Proposal, fn () => $proposal);
            }
        });
    }

    /**
     * Accepted, so the work starts: a project with one milestone for each
     * priced section, due when the proposal said. $exchangeRate is what the
     * currency is expected to be worth, for a proposal not in rupees.
     */
    public static function toProject(Proposal $proposal, ?string $name, mixed $exchangeRate, ?int $userId): Project
    {
        if (! Shop::findOrFail($proposal->shop_id)->usesTool(CompanyTool::Projects)) {
            throw ValidationException::withMessages(['convert' => 'This business doesn\'t run projects.']);
        }

        return DB::transaction(function () use ($proposal, $name, $exchangeRate, $userId) {
            $proposal = Proposal::withoutGlobalScopes()->with('sections')->whereKey($proposal->id)->lockForUpdate()->firstOrFail();

            if ($proposal->status !== ProposalStatus::Accepted) {
                throw ValidationException::withMessages(['convert' => 'A project starts once the client has accepted the proposal.']);
            }

            if ($proposal->project_id !== null) {
                throw ValidationException::withMessages(['convert' => 'This proposal is already a project.']);
            }

            $customer = self::customerFor($proposal);
            $project = Projects::create(
                $proposal->shop_id, $customer->id, filled($name) ? $name : $proposal->title, null, $proposal->due_on?->toDateString(), 'From '.$proposal->reference(),
                $proposal->sections->whereNotNull('amount')->map(fn ($section) => ['title' => $section->title, 'amount' => (float) $section->amount, 'due_on' => null])->values()->all(),
                $userId, $proposal->currency?->value, $exchangeRate,
            );

            // The two links it gains; what was accepted stays as it was.
            $proposal->update(['project_id' => $project->id, 'customer_id' => $customer->id]);

            return $project;
        });
    }

    /** The customer it is for, else one with the same phone, else a new one (the Enquiries::customerFor rule). */
    protected static function customerFor(Proposal $proposal): Customer
    {
        $customers = fn () => Customer::withoutGlobalScopes()->where('shop_id', $proposal->shop_id);
        $phone = filled($proposal->client_phone) ? PhoneNumber::normalize($proposal->client_phone) : null;
        $customer = ($proposal->customer_id !== null ? $customers()->find($proposal->customer_id) : null)
            ?? ($phone !== null ? $customers()->where('phone_normalized', $phone)->orderBy('id')->first() : null);

        if ($customer === null) {
            $customer = new Customer(['name' => $proposal->client_name, 'phone' => $proposal->client_phone, 'business_name' => $proposal->client_business]);
            $customer->shop_id = $proposal->shop_id;
            $customer->save();
        }

        return $customer;
    }

    /** Who it is for: a customer's details as they are now, or what was typed for someone who isn't one yet. */
    protected static function client(int $shopId, array $data, \Closure $text): array
    {
        if (filled($data['customerId'] ?? null)) {
            $customer = Customer::withoutGlobalScopes()->where('shop_id', $shopId)->find((int) $data['customerId'])
                ?? throw ValidationException::withMessages(['customerId' => 'Choose one of your clients.']);

            return [
                'customer_id' => $customer->id,
                'client_name' => mb_substr($customer->name, 0, 120),
                'client_business' => filled($customer->business_name) ? mb_substr($customer->business_name, 0, 150) : null,
                'client_phone' => $customer->phone,
                'client_email' => null,
            ];
        }

        $email = $text('clientEmail', 150);

        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessages(['clientEmail' => 'Enter an email address, or leave it blank.']);
        }

        return [
            'customer_id' => null,
            'client_name' => $text('clientName', 120) ?? throw ValidationException::withMessages(['clientName' => 'Say who it is for.']),
            'client_business' => $text('clientBusiness', 150),
            'client_phone' => $text('clientPhone', 50),
            'client_email' => $email,
        ];
    }

    /** @return list<array{title: string, body: ?string, amount: ?float}> */
    protected static function sectionRows(array $sections): array
    {
        $rows = [];

        foreach (array_values($sections) as $i => $row) {
            $title = mb_substr(trim((string) ($row['title'] ?? '')), 0, 150);
            $body = mb_substr(trim((string) ($row['body'] ?? '')), 0, 10000);
            $amount = $row['amount'] ?? '';

            if ($title === '' && $body === '' && blank($amount)) {
                continue;
            }

            if ($title === '') {
                throw ValidationException::withMessages(["sections.{$i}.title" => 'Give each section a heading.']);
            }

            if (filled($amount) && (! is_numeric($amount) || round((float) $amount, 2) <= 0 || (float) $amount > 999999999)) {
                throw ValidationException::withMessages(["sections.{$i}.amount" => 'Enter what '.$title.' costs, or leave it blank if it has no price of its own.']);
            }

            $rows[] = ['title' => $title, 'body' => $body === '' ? null : $body, 'amount' => filled($amount) ? round((float) $amount, 2) : null];
        }

        if (array_filter(array_column($rows, 'amount')) === []) {
            throw ValidationException::withMessages(['sections' => 'Price at least one section: each priced one is billed as a milestone.']);
        }

        return $rows;
    }

    protected static function lockOpen(Proposal $proposal, string $key = 'proposal'): Proposal
    {
        $proposal = Proposal::withoutGlobalScopes()->with('sections')->whereKey($proposal->id)->lockForUpdate()->firstOrFail();

        if (! $proposal->isOpen()) {
            throw ValidationException::withMessages([$key => 'This proposal is '.mb_strtolower($proposal->status->label()).', so it can\'t be changed.']);
        }

        return $proposal;
    }
}
