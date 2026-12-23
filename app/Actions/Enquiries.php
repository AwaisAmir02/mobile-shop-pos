<?php

namespace App\Actions;

use App\Enums\CompanyTool;
use App\Enums\EducationTool;
use App\Enums\EnquiryOutcome;
use App\Enums\EnquirySource;
use App\Enums\EnquiryStatus;
use App\Enums\Gender;
use App\Enums\ServiceTradeTool;
use App\Enums\SharedTool;
use App\Enums\WholesaleTool;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\Enquiry;
use App\Models\EnquiryFollowUp;
use App\Models\Membership;
use App\Models\SchoolClass;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\PhoneNumber;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Enquiries (SharedTool::Enquiries): someone who asked before buying, kept
 * without a customer record, followed up (each follow-up a line of its own,
 * with the next date) until it is won or lost.
 *
 * Won always means the business's own first document was made, never a new
 * kind of record (outcomeFor): a company's quotation, a school's admitted
 * student, a gym's membership sold on the bill, a distributor's new shop on a
 * route. Every one of them is made through convert(), which locks the
 * enquiry, makes the document with the screen's usual action and marks it
 * won in one transaction, so a document is never made twice from one
 * enquiry and a failed document leaves it open. A membership is sold on the
 * register, so its enquiry is won when the bill makes the membership
 * (wonByMembership), and an agency's proposal wins it only when the client
 * accepts (Proposals::accept). What happens to the document afterwards (a quotation
 * declined, a bill cancelled) is the document's own story: the enquiry stays
 * won and links to it.
 *
 * Lost closes it with a reason and makes nothing; it can be reopened when
 * they come back. Caterers keep their own enquiry stage on the catering
 * event (CateringStatus::Enquiry) and don't get this tool.
 */
class Enquiries
{
    /** What a won enquiry becomes for this shop, or null when it has none of those screens. */
    public static function outcomeFor(Shop $shop): ?EnquiryOutcome
    {
        return match (true) {
            $shop->usesTool(CompanyTool::Quotations) => EnquiryOutcome::Quotation,
            $shop->usesTool(EducationTool::Students) => EnquiryOutcome::Student,
            $shop->usesTool(WholesaleTool::Routes) => EnquiryOutcome::RouteCustomer,
            $shop->usesTool(ServiceTradeTool::Memberships) => EnquiryOutcome::Membership,
            default => null,
        };
    }

    /** The screen permission needed to make the outcome's document (on top of Enquiries' own customers permission). */
    public static function permissionFor(EnquiryOutcome $outcome): string
    {
        return match ($outcome) {
            EnquiryOutcome::Quotation, EnquiryOutcome::Proposal, EnquiryOutcome::Membership => 'sales',
            EnquiryOutcome::Student => 'students',
            EnquiryOutcome::RouteCustomer => 'customers',
        };
    }

    /** @return array<string, mixed> */
    public static function rules(Shop $shop): array
    {
        // A school's admission enquiry names the child and the class applied for; nobody else's has them.
        $school = $shop->usesTool(EducationTool::Students);

        return [
            'name' => ['required', 'string', 'max:120'],
            'business_name' => ['nullable', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:50'],
            'interest' => ['nullable', 'string', 'max:255'],
            'student_name' => $school ? ['nullable', 'string', 'max:120'] : ['prohibited'],
            'student_dob' => $school ? ['nullable', 'date', 'before_or_equal:'.BatchExpiry::today()] : ['prohibited'],
            'student_gender' => $school ? ['nullable', Rule::enum(Gender::class)] : ['prohibited'],
            'school_class_id' => $school
                ? ['nullable', Rule::exists('school_classes', 'id')->where('shop_id', $shop->id)]
                : ['prohibited'],
            'source' => ['required', Rule::enum(EnquirySource::class)],
            'route_id' => $shop->usesTool(WholesaleTool::Routes)
                ? ['nullable', Rule::exists('delivery_routes', 'id')->where('shop_id', $shop->id)]
                : ['prohibited'],
            'assigned_to' => ['nullable', Rule::exists('users', 'id')->where('shop_id', $shop->id)],
            'next_follow_up_on' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Records a new enquiry or changes an open one's details. A prospect put
     * on a route with no one to follow it up goes to that route's booker.
     *
     * @param  array<string, mixed>  $fields  rules() keys
     */
    public static function save(?Enquiry $enquiry, Shop $shop, array $fields, ?int $userId): Enquiry
    {
        $fields = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $fields);
        $fields = array_map(fn ($v) => $v === '' ? null : $v, $fields);
        $data = validator($fields, self::rules($shop), [], ['next_follow_up_on' => 'follow-up date', 'assigned_to' => 'follow-up by', 'route_id' => 'route',
            'student_name' => "child's name", 'student_dob' => 'date of birth', 'student_gender' => 'gender', 'school_class_id' => 'class'])->validate();

        if (PhoneNumber::normalize($data['phone']) === null) {
            throw ValidationException::withMessages(['phone' => 'Enter a phone number with its digits, to follow them up.']);
        }

        if ($enquiry !== null && ! $enquiry->isOpen()) {
            throw ValidationException::withMessages(['name' => 'This enquiry is '.mb_strtolower($enquiry->status->label()).', so it can\'t be changed.']);
        }

        if (($data['assigned_to'] ?? null) === null && ($data['route_id'] ?? null) !== null) {
            $data['assigned_to'] = DeliveryRoute::withoutGlobalScopes()->whereKey($data['route_id'])->value('booker_id');
        }

        $attributes = [
            'name' => $data['name'],
            'business_name' => $data['business_name'] ?? null,
            'phone' => $data['phone'],
            'interest' => $data['interest'] ?? self::admissionInterest($data['school_class_id'] ?? null),
            'student_name' => $data['student_name'] ?? null,
            'student_dob' => $data['student_dob'] ?? null,
            'student_gender' => $data['student_gender'] ?? null,
            'school_class_id' => $data['school_class_id'] ?? null,
            'source' => EnquirySource::from($data['source']),
            'route_id' => $data['route_id'] ?? null,
            'assigned_to' => $data['assigned_to'] ?? null,
            'next_follow_up_on' => $data['next_follow_up_on'] ?? null,
            'note' => $data['note'] ?? null,
        ];

        return DB::transaction(function () use ($enquiry, $shop, $attributes, $userId) {
            if ($enquiry === null) {
                $number = (int) Enquiry::withoutGlobalScopes()->where('shop_id', $shop->id)->lockForUpdate()->max('number') + 1;

                return Enquiry::create($attributes + ['shop_id' => $shop->id, 'number' => $number, 'status' => EnquiryStatus::Open, 'user_id' => $userId]);
            }

            $enquiry = self::lockOpen($enquiry);
            $enquiry->update($attributes);

            return $enquiry;
        });
    }

    /** What was said this time, and when to follow up next (none: no date). */
    public static function followUp(Enquiry $enquiry, string $note, ?string $nextOn, ?int $userId): EnquiryFollowUp
    {
        $data = validator(['note' => trim($note), 'next_follow_up_on' => filled($nextOn) ? $nextOn : null], [
            'note' => ['required', 'string', 'max:1000'],
            'next_follow_up_on' => ['nullable', 'date'],
        ], ['note.required' => 'Write what was said, so the next person knows.'], ['next_follow_up_on' => 'next follow-up'])->validate();

        return DB::transaction(function () use ($enquiry, $data, $userId) {
            $enquiry = self::lockOpen($enquiry);
            $enquiry->update(['next_follow_up_on' => $data['next_follow_up_on']]);

            return EnquiryFollowUp::create([
                'shop_id' => $enquiry->shop_id,
                'enquiry_id' => $enquiry->id,
                'note' => $data['note'],
                'next_follow_up_on' => $data['next_follow_up_on'],
                'user_id' => $userId,
            ]);
        });
    }

    /** Closes it with a reason; nothing is made. */
    public static function lose(Enquiry $enquiry, string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['lostReason' => 'Say why it was lost (price, went elsewhere, no reply...).']);
        }

        DB::transaction(function () use ($enquiry, $reason) {
            self::lockOpen($enquiry)->update(['status' => EnquiryStatus::Lost, 'lost_reason' => mb_substr($reason, 0, 255), 'closed_at' => now()]);
        });
    }

    /** They came back: a lost enquiry is open again, its reason cleared. */
    public static function reopen(Enquiry $enquiry): void
    {
        DB::transaction(function () use ($enquiry) {
            $enquiry = Enquiry::withoutGlobalScopes()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();

            if ($enquiry->status !== EnquiryStatus::Lost) {
                throw ValidationException::withMessages(['reopen' => 'Only a lost enquiry can be reopened.']);
            }

            $enquiry->update(['status' => EnquiryStatus::Open, 'lost_reason' => null, 'closed_at' => null]);
        });
    }

    /** Entered by mistake, or their details must go: removed with its follow-ups. A won one stays, as the record of where its document came from. */
    public static function delete(Enquiry $enquiry): void
    {
        if ($enquiry->status === EnquiryStatus::Won) {
            throw ValidationException::withMessages(['delete' => 'A won enquiry stays, linked to what it became.']);
        }

        $enquiry->delete();
    }

    /**
     * The customer the contact is, made once: the one it is already linked
     * to, else an existing customer with the same phone, else a new one
     * from its name, phone and business name. The enquiry stays open.
     */
    public static function customerFor(Enquiry $enquiry): Customer
    {
        return DB::transaction(function () use ($enquiry) {
            $enquiry = self::lockOpen($enquiry);

            $customer = $enquiry->customer_id
                ? Customer::withoutGlobalScopes()->where('shop_id', $enquiry->shop_id)->find($enquiry->customer_id)
                : null;

            if ($customer === null && $enquiry->phone_normalized !== null) {
                $customer = Customer::withoutGlobalScopes()->where('shop_id', $enquiry->shop_id)->where('phone_normalized', $enquiry->phone_normalized)->orderBy('id')->first();
            }

            if ($customer === null) {
                $customer = new Customer(['name' => $enquiry->name, 'phone' => $enquiry->phone, 'business_name' => $enquiry->business_name]);
                $customer->shop_id = $enquiry->shop_id;
                $customer->save();
            }

            $enquiry->update(['customer_id' => $customer->id]);

            return $customer;
        });
    }

    /**
     * Makes the outcome's document with $make (the screen's usual action) and
     * marks the enquiry won with it, in one transaction: a failure in $make
     * leaves it open, and a second attempt finds it already won.
     *
     * @template T of Model
     *
     * @param  Closure(): T  $make
     * @return T
     */
    public static function convert(Enquiry $enquiry, EnquiryOutcome $outcome, Closure $make): Model
    {
        return DB::transaction(function () use ($enquiry, $outcome, $make) {
            $enquiry = self::lockOpen($enquiry);
            $document = $make();
            self::markWon($enquiry, $outcome, $document);

            return $document;
        });
    }

    /** A distributor's new shop: the contact as a customer, last on the chosen route's visiting order. */
    public static function toRoute(Enquiry $enquiry, int $routeId): Customer
    {
        $route = DeliveryRoute::withoutGlobalScopes()->where('shop_id', $enquiry->shop_id)->find($routeId);

        if ($route === null) {
            throw ValidationException::withMessages(['convertRouteId' => 'Choose the route they are on.']);
        }

        return self::convert($enquiry, EnquiryOutcome::RouteCustomer, function () use ($enquiry, $route) {
            $customer = self::customerFor($enquiry);
            $last = (int) Customer::withoutGlobalScopes()->where('shop_id', $enquiry->shop_id)->where('route_id', $route->id)->max('route_sequence');
            $customer->update(['route_id' => $route->id, 'route_sequence' => $last + 1]);

            return $customer;
        });
    }

    /**
     * A bill made a membership (Memberships::fromSaleItem): any open enquiry
     * already linked to that customer ("Sell membership" links it) is won by it.
     */
    public static function wonByMembership(Membership $membership): void
    {
        Enquiry::withoutGlobalScopes()
            ->where('shop_id', $membership->shop_id)
            ->where('customer_id', $membership->customer_id)
            ->where('status', EnquiryStatus::Open->value)
            ->lockForUpdate()
            ->get()
            ->each(fn (Enquiry $enquiry) => self::markWon($enquiry, EnquiryOutcome::Membership, $membership));
    }

    /** An open enquiry of this shop by id, or null: how a screen opened with ?enquiry= finds it. */
    public static function openFor(Shop $shop, mixed $id): ?Enquiry
    {
        if (! $shop->usesTool(SharedTool::Enquiries) || ! ctype_digit((string) $id)) {
            return null;
        }

        return Enquiry::withoutGlobalScopes()->where('shop_id', $shop->id)->where('status', EnquiryStatus::Open->value)->find((int) $id);
    }

    /** "Class 5 admission" for an enquiry with a class and nothing else written about it. */
    protected static function admissionInterest(mixed $classId): ?string
    {
        $name = $classId ? SchoolClass::withoutGlobalScopes()->whereKey((int) $classId)->value('name') : null;

        return $name !== null ? mb_substr($name.' admission', 0, 255) : null;
    }

    protected static function markWon(Enquiry $enquiry, EnquiryOutcome $outcome, Model $document): void
    {
        $customerId = $document instanceof Customer ? $document->id : ($document->getAttribute('customer_id') ?? $enquiry->customer_id);

        $enquiry->update([
            'status' => EnquiryStatus::Won,
            'outcome' => $outcome,
            'outcome_id' => $document->getKey(),
            'customer_id' => $customerId,
            'closed_at' => now(),
        ]);
    }

    protected static function lockOpen(Enquiry $enquiry): Enquiry
    {
        $locked = Enquiry::withoutGlobalScopes()->whereKey($enquiry->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isOpen()) {
            throw ValidationException::withMessages(['enquiry' => 'This enquiry is already '.mb_strtolower($locked->status->label()).'.']);
        }

        return $locked;
    }
}
