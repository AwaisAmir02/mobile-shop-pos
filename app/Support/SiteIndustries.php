<?php

namespace App\Support;

use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Support\SiteIndustries\HealthPages;

/**
 * The marketing site's "who it's for" pages, behind the header's Industries
 * menu, the /industries overview, the home page's "Who it's for" cards, the
 * footer and the sitemap. Two levels, both served at /industries/{slug}:
 *
 *  - groups(): one overview page per BusinessGroup (Shops, Wholesale,
 *    Online, Salon & Gym, Repair, Schools, Food, Companies, Courier, Health), listing its business types;
 *    Health's pages live in SiteIndustries\HealthPages, for this file's size;
 *  - all(): one full page per business type (BusinessCategory), with the
 *    same shape as a SiteFeatures page plus `group`, `category` and `short`.
 *
 * Every signup category except "Other shop" has exactly one page, and its
 * group is the category's own BusinessGroup (SiteFeaturePagesTest checks
 * both). Related trades that one shop may run together
 * (BusinessCategory::combinesWith, e.g. salon + spa) link to each other
 * through `pair`.
 *
 * Copy only describes what these businesses can use today. A group's
 * `badge` and `notice` (built, not yet proven on live shops) apply to each
 * of its pages unless the page sets its own. Capability pages ("what it
 * does") stay in SiteFeatures.
 */
class SiteIndustries
{
    /**
     * @return array<string, array{
     *     group: BusinessGroup, name: string, seo_title: string, summary: string, icon: string,
     *     eyebrow: string, title: string, lead: string, description: string,
     *     shared_title: string, items: array<int, array{0: string, 1: string, 2: string}>,
     *     spotlights?: array<int, array{0: string, 1: string}>,
     *     badge?: string, notice?: string, related: array<int, string>
     * }>
     */
    public static function groups(): array
    {
        return [
            'retail-shops' => [
                'group' => BusinessGroup::Retail,
                'name' => 'Shops & Retail',
                'seo_title' => 'Retail POS Software for Shops in Pakistan',
                'summary' => 'Counter billing, stock and udhaar, set up for mobile shops, pharmacies, kiryana stores, clothing and shoe shops — or any other shop.',
                'icon' => 'store',
                'eyebrow' => 'Shops & retail',
                'title' => 'POS software set up for the shop you run',
                'lead' => 'Whatever you sell over the counter, HisabOKitab bills it fast, costs it from the right batch and keeps every customer’s udhaar — then switches on the screens your trade needs.',
                'description' => 'Retail POS software for Pakistani shops: barcode billing, FIFO stock, udhaar with WhatsApp reminders, returns and store credit, set up for mobile shops, pharmacies, kiryana and clothing.',
                'shared_title' => 'What every shop gets',
                'items' => [
                    ['cart', 'Barcode billing', 'Scan or search, then take cash, JazzCash, Easypaisa, part payment or udhaar on the same screen.'],
                    ['box', 'Stock by batch', 'Every purchase is a batch with its own cost, and each sale is costed from the batch it came from.'],
                    ['wallet', 'Udhaar khata', 'One clear balance per customer, itemised by sale, with WhatsApp reminders and their own ledger link.'],
                    ['layers', 'Returns & store credit', 'Take items back against the bill, refund them or give store credit, or exchange them in one step.'],
                    ['sparkles', 'Promotions', 'Percent or flat off on chosen items, with start and end dates, taken off at the counter for you.'],
                    ['receipt', 'Suppliers & purchasing', 'Stock In by vendor, expired or damaged stock sent back with a debit note, and what you owe each supplier — plus purchase orders and vendor bills on plans that include them.'],
                    ['calculator', 'Cash & balances', 'Cash in the drawer and every JazzCash, Easypaisa and bank account, with the day’s money in and out.'],
                    ['users', 'Cashier shifts', 'Each cashier opens a shift with a float and closes it by counting the drawer; a difference is recorded and corrects your cash balance.'],
                    ['star', 'Loyalty points', 'Points on every bill at the rate you set, used as part payment on a later one, and taken back when a bill is returned or cancelled.'],
                    ['chart', 'Profit you can trust', 'Gross profit, sales, dues and expenses by day, month or year, exportable to Excel and PDF.'],
                ],
                'spotlights' => [
                    ['Any other shop, too', 'Hardware, cosmetics, stationery, gifts or a general store: sign up as “Other shop” and every core tool is yours — billing, stock, udhaar, returns, promotions and reports.'],
                ],
                'related' => ['pos', 'returns-exchange', 'udhaar'],
            ],
            'wholesale-distribution' => [
                'group' => BusinessGroup::Wholesale,
                'name' => 'Wholesale & Distribution',
                'seo_title' => 'Distribution & Wholesale Software in Pakistan',
                'summary' => 'Trade prices, credit limits, dues aging, cheques and trade schemes for wholesalers, traders and distributors.',
                'icon' => 'building',
                'eyebrow' => 'Wholesale & distribution',
                'title' => 'Sell in bulk on credit, and still know who owes what',
                'lead' => 'A trade price for every business customer, credit limits the counter respects, payment terms with an aging report and cheques tracked until they clear — plus sales orders, load sheets and schemes for distributors.',
                'description' => 'Distribution and wholesale software for Pakistan: trade price lists, credit limits, dues aging, cheque and PDC tracking, trade schemes, load sheets and routes for wholesalers and distributors.',
                'shared_title' => 'What every wholesale business gets',
                'items' => [
                    ['tag', 'Trade & wholesale prices', 'A second, lower price on every product. Business customers get it automatically; walk-ins pay your normal price.'],
                    ['eye', 'Last rate at a glance', 'See the rate you last gave this customer for a product, and use it again with one tap.'],
                    ['shield', 'Credit limits', 'A sale that would take a customer past their limit stops until the owner approves it, with the reason recorded.'],
                    ['clock', 'Payment terms & due dates', 'Give a customer 15 or 30 days, and every credit bill gets its due date from their terms.'],
                    ['chart', 'Dues aging report', 'Who owes what for 0–30, 31–60, 61–90 and 90+ days, with bills and cash udhaar kept apart.'],
                    ['banknotes', 'One payment, many bills', 'Take a lump sum and it settles the customer’s oldest bills first, with a numbered receipt PDF.'],
                    ['id', 'Business customer details', 'Business name, contact person, area, NTN, STRN and CNIC on every trade customer.'],
                    ['receipt', 'Invoices with balances', 'Each invoice prints the customer’s previous balance, this bill, the total owed and the payment due date.'],
                    ['calculator', 'Sales tax on the invoice', 'Switch on sales tax in Settings at your own rate, added on top or included, with your NTN and STRN and the customer’s on the bill.'],
                ],
                'spotlights' => [
                    ['Credit control and recovery in one place', 'Recovery is where wholesale money goes missing. Credit limits, due dates, the aging report, cheques that pay nothing until they clear and a running statement for every party keep the counter and the books in agreement.'],
                ],
                'related' => ['purchase-orders', 'udhaar', 'reports'],
            ],
            'online-sellers' => [
                'group' => BusinessGroup::Online,
                'name' => 'Online Sellers',
                'seo_title' => 'Software for Online Sellers in Pakistan: COD & Stock',
                'summary' => 'COD parcels, courier payouts, RTO returns, Daraz imports and Shopify or WooCommerce stock, for social sellers, Daraz sellers and online brands.',
                'icon' => 'globe',
                'notice' => 'Daraz files, Shopify and WooCommerce haven’t been run against a real seller’s account yet, so talk to us and we’ll set up your first one with you.',
                'eyebrow' => 'Online sellers',
                'title' => 'Every parcel, every payout, one stock',
                'lead' => 'Sell on Instagram, Facebook, WhatsApp, Daraz or your own store. HisabOKitab keeps one stock count, knows which courier is holding your cash, and reconciles the payout when it lands.',
                'description' => 'Inventory and COD software for Pakistani online sellers: delivery charges, courier payouts net of fees, RTO returns, Daraz order and payout imports, and Shopify or WooCommerce stock in step.',
                'shared_title' => 'What every online seller gets',
                'items' => [
                    ['chat', 'Every channel on the bill', 'Mark each order as social media, WhatsApp, your website or Daraz, and see which channel really sells.'],
                    ['truck', 'Delivery details & charges', 'Address, city and a delivery charge on the order. The charge counts as income, not a discount.'],
                    ['lock', 'No selling the last piece twice', 'Stock in pending WhatsApp, website and booked orders is held back, so two buyers can’t both get it.'],
                    ['banknotes', 'Courier payouts', 'One payout covering many parcels, net of the courier’s fees and tax. COD the courier holds never shows as customer udhaar.'],
                    ['return', 'RTO & returns', 'Receive a returned parcel, put the stock back, write off damaged pieces and note the courier’s return charge.'],
                    ['bell', 'Refusal warnings', 'A buyer whose phone number refused parcels before is flagged when you take their next order.'],
                    ['map', 'Any courier', 'Book Leopards, PostEx, TCS, Trax or M&P from the sale on plans with courier booking, or type in a parcel from any other courier.'],
                    ['check', 'Order confirmation', 'Send the buyer a link to confirm or cancel a cash-on-delivery order before you pack it; their answer shows on the '
                        .'order, and what to do stays your call.'],
                    ['star', 'Review requests', 'Ask for a rating on WhatsApp once a parcel is delivered, with a simple feedback page.'],
                ],
                'spotlights' => [
                    ['Built for cash on delivery', 'Once a parcel is booked, its cash is owed by the courier, not the customer. It stays out of udhaar and reminders until the courier pays you, and the payout shows exactly what each parcel brought in.'],
                ],
                'related' => ['courier-booking', 'whatsapp-ordering', 'online-store'],
            ],
            'salon-gym-fitness' => [
                'group' => BusinessGroup::SalonFitness,
                'name' => 'Salon, Gym & Personal Training',
                'seo_title' => 'Salon, Spa & Gym Software in Pakistan',
                'summary' => 'Appointments, walk-ins, memberships, staff commission and attendance for salons, barbers, spas, gyms and personal trainers.',
                'icon' => 'calendar',
                'notice' => 'Automatic WhatsApp reminders start once Meta approves their messages; until then, one-tap WhatsApp reminders work from every screen.',
                'eyebrow' => 'Salons, spas, gyms & trainers',
                'title' => 'Sell your time and skill, not just products',
                'lead' => 'Book the chair, the room or the class, bill services and products on one invoice, and pay every person their commission — with memberships, check-ins and attendance built in.',
                'description' => 'Software for Pakistani salons, spas, gyms and personal trainers: appointments and walk-ins, memberships and packages, staff commission into payroll, staff attendance and WhatsApp reminders.',
                'shared_title' => 'What every salon, gym and trainer gets',
                'items' => [
                    ['sparkles', 'Service menu', 'Every service with its price and time, sold on the same bill as your products.'],
                    ['users', 'Staff commission', 'A % or a fixed amount per service, category or membership, after discounts and returns — straight onto the payslip.'],
                    ['finger', 'Staff attendance', 'Staff clock in with a PIN or a QR badge (or a gym’s fingerprint device), and daily-wage payslips start from the days present.'],
                    ['id', 'Client notes', 'Allergies, preferences or measurements, kept on the customer’s page.'],
                    ['bell', 'WhatsApp reminders', 'Appointment and renewal reminders, sent automatically or with one tap.'],
                    ['chat', 'Broadcasts', 'One message to many customers: new timings, an offer or a diet plan.'],
                    ['box', 'Products on the same bill', 'Sell hair products or supplements with the service, from stock costed batch by batch.'],
                    ['calendar', 'Online booking & waitlist', 'Clients book a free time on your own booking page, and when a time opens up the first on the waitlist is offered it.'],
                    ['arrows', 'Automatic renewals', 'A client approves once in Safepay’s checkout, and their membership renews and is charged through your own Safepay account.'],
                ],
                'spotlights' => [
                    ['Commission that matches payroll', 'The commission each person sees is the figure payroll uses. A return or a cancelled bill after the month is paid comes off the next payslip as an adjustment, never by editing a paid one.'],
                ],
                'related' => ['payroll', 'pos', 'udhaar'],
            ],
            'repair-service-centres' => [
                'group' => BusinessGroup::RepairCentres,
                'name' => 'Repair & Service Centres',
                'seo_title' => 'Workshop & Job Card Software in Pakistan',
                'summary' => 'Job cards, estimates, parts from stock, technician commission and service-due reminders for auto, bike, AC and appliance workshops.',
                'icon' => 'wrench',
                'notice' => 'Automatic WhatsApp reminders start once Meta approves their messages; until then, one-tap WhatsApp reminders work from every screen.',
                'eyebrow' => 'Repair & service centres',
                'title' => 'Every job, from drop-off to delivery',
                'lead' => 'Open a job card when the unit comes in, use parts from stock, take an advance, and pay every technician their commission — with warranty and service-due reminders built in.',
                'description' => 'Software for Pakistani repair and service centres: job cards, estimates, parts from stock, advances, technician commission into payroll, staff attendance and WhatsApp service reminders.',
                'shared_title' => 'What every repair and service centre gets',
                'items' => [
                    ['sparkles', 'Service menu', 'Every labour charge with its price, billed on the same invoice as the parts.'],
                    ['users', 'Technician commission', 'A % or a fixed amount on the labour each technician did, after discounts and returns — straight onto the payslip.'],
                    ['finger', 'Staff attendance', 'Staff clock in with a PIN or a QR badge, and daily-wage payslips start from the days present.'],
                    ['wallet', 'Advances', 'Take money ahead for a job, and use it on the final bill.'],
                    ['id', 'Client notes', 'A vehicle’s or a unit’s history, kept on the customer’s page.'],
                    ['bell', 'WhatsApp reminders', 'Ready and service-due messages, sent automatically or with one tap.'],
                    ['box', 'Parts on the same bill', 'Spare parts from stock, costed batch by batch, on the job’s bill.'],
                ],
                'spotlights' => [
                    ['Commission that matches payroll', 'The commission each person sees is the figure payroll uses. A return or a cancelled bill after the month is paid comes off the next payslip as an adjustment, never by editing a paid one.'],
                ],
                'related' => ['payroll', 'pos', 'udhaar'],
            ],
            'schools-academies' => [
                'group' => BusinessGroup::Education,
                'name' => 'Schools & Academies',
                'seo_title' => 'Education Software for Schools, Colleges & Academies',
                'summary' => 'Family fee vouchers in bulk, defaulters, attendance with WhatsApp alerts, exams and report cards, timetables, transport and batches for schools, colleges and academies.',
                'icon' => 'book-open',
                'notice' => 'Automatic WhatsApp alerts to parents start once Meta approves their messages; until then, one-tap WhatsApp messages work from every screen. Fingerprint check-in hasn’t run on a real device yet, so we’ll set up your first one with you.',
                'eyebrow' => 'Schools, colleges & academies',
                'title' => 'Fees in, defaulters followed up, parents informed',
                'lead' => 'Issue a month’s fee vouchers for a class or the whole school in one action, collect from each family at the counter or online, and see who is behind — with brothers and sisters on one voucher.',
                'description' => 'Education management software for Pakistan: admission enquiries, bulk fee vouchers per family, defaulters, attendance with WhatsApp absence alerts, exams and report cards, and a private parent link.',
                'shared_title' => 'What every school, college and academy gets',
                'items' => [
                    ['receipt', 'Fee vouchers in bulk', 'A month’s vouchers for a class or the whole school in one action, printed with a parent copy and a school copy.'],
                    ['users', 'One family, one voucher', 'Brothers and sisters together on one voucher; one payment pays the oldest voucher first.'],
                    ['tag', 'Concessions & late fines', 'A concession % per student, their own amounts, and a late fine added once to the next voucher.'],
                    ['chart', 'Defaulters & class-wise', 'Families behind on fees, and each class’s billed, collected and owed for the month.'],
                    ['check', 'Attendance in a minute', 'Everyone starts present; the teacher taps the few who aren’t, and a month register builds itself.'],
                    ['bell', 'WhatsApp to parents', 'Absence alerts, new fee vouchers and due reminders, sent automatically or with one tap.'],
                    ['clipboard', 'Exams & report cards', 'Marks per subject, grades on your own scale, positions, and a printed report card.'],
                    ['lock', 'Private parent link', 'Parents see fees and pay online; attendance and results open only with a code sent to their mobile.'],
                    ['id', 'ID cards & certificates', 'Student cards with a QR code, and numbered leaving and character certificates.'],
                    ['book-open', 'Homework diary', 'Teachers write each day’s homework by subject; parents get it on WhatsApp and on their private link.'],
                    ['building-library', 'Library', 'Books with numbered copies, issued to students and returned, with late fines added to the next fee voucher.'],
                    ['banknotes', 'Bank challan', 'Vouchers print with your bank account and a challan number, for families who pay at the bank.'],
                    ['banknotes', 'Teachers on payroll', 'Teachers clock in with a PIN, QR badge or fingerprint device, and are paid through payroll on plans that include it.'],
                    ['bell', 'Admission enquiries', 'Parents who ask about admission or apply on your online admission form, with who calls them back and when; when they '
                        .'decide, the admission form opens with the parent already filled in.'],
                ],
                'new' => ['Admission enquiries'],
                'spotlights' => [
                    ['A child’s data, kept to the minimum', 'No B-Form or CNIC numbers and no medical notes. Photos are private to your staff, teachers see only their own classes, and a student who leaves can have their details erased while the fee record stays.'],
                    ['Results that reach the family', 'Publish an exam and each family can open the result and the report card on their private link. On plans that include result alerts, the result goes to the parent on WhatsApp too.'],
                ],
                'related' => ['payroll', 'udhaar', 'pos'],
            ],
            'food-restaurants' => [
                'group' => BusinessGroup::Food,
                'name' => 'Restaurants & Food',
                'seo_title' => 'Restaurant & Food Business Software in Pakistan',
                'summary' => 'Menus with add-ons and deals, recipe food cost, your own tax rates, kitchen tickets and printers, delivery and your own order page for restaurants, home kitchens, bakeries and caterers.',
                'icon' => 'fire',
                'notice' => 'The Windows print agent hasn’t run on a real kitchen printer yet, so we’ll set up your first one with you. Delivery apps such as foodpanda aren’t connected to us yet; your own website can send orders on plans with the online store connection.',
                'eyebrow' => 'Restaurants, cafés, home kitchens, bakeries & caterers',
                'title' => 'From the order to the kitchen to the bill',
                'lead' => 'Take the order at the table, the counter or on the phone, send it to the kitchen, and bill it with your own service charge and tax rates worked out for you — for a restaurant, a home kitchen, a bakery or a caterer.',
                'description' => 'Food business software for Pakistan: menus with add-ons and deals, recipe food cost, your own service charge and tax rates, kitchen tickets, printers and website orders.',
                'shared_title' => 'What every food business gets',
                'items' => [
                    ['layers', 'Menu with add-ons & deals', 'Sizes, extras and “2 burgers + drink” deals, each with its own price; mark an item finished for today in one tap.'],
                    ['chart', 'Recipe food cost', 'Each dish’s ingredients come off stock when it is billed, so you see food cost item by item.'],
                    ['tag', 'Your service charge & tax rates', 'A service charge on the order types you choose, and your own cash and card tax rates on every bill.'],
                    ['printer', 'Your own printers', 'Bills and tickets print from the browser, or straight to thermal printers through our small Windows print agent.'],
                    ['trash', 'Wastage & staff meals', 'Write off spoiled stock, staff meals and complimentary food, so food cost stays honest.'],
                    ['clock', 'Expiry & weighed stock', 'The soonest-expiring batch goes first, and ingredients or sweets can be counted by the kilo.'],
                    ['globe', 'Orders from your website', 'On plans with the online store connection, your menu goes online and website orders come into the kitchen.'],
                    ['finger', 'Staff attendance', 'Cooks, waiters and riders clock in with a PIN, a QR badge or a fingerprint device.'],
                    ['receipt', 'Food reports', 'Item-wise sales and food cost, tax and tips on bills, ingredients used or short, and kitchen voids.'],
                ],
                'spotlights' => [
                    ['The kitchen is never stopped', 'If your stock records run short of an ingredient, the bill still goes through. What was missing shows on the food-cost report, so you can fix the record or the recipe.'],
                    ['Your rates, your returns', 'Service charge and tax use the rates you set. Connect PRA, SRB or KPRA with the credentials they '
                        .'give you, and each taxed bill is sent to them with their invoice number and QR code on it. Keep filing your returns the way you do now.'],
                    ['Purchase suggestions for bakeries and caterers', 'Ingredients down to their reorder level, and what confirmed catering events need for their guest count, less what’s already on order, grouped by supplier. On plans that include purchase orders, one click turns a supplier’s list into an order.'],
                ],
                'new' => ['Purchase suggestions for bakeries and caterers'],
                'related' => ['pos', 'online-store', 'payroll'],
            ],
            'companies-agencies' => [
                'group' => BusinessGroup::Company,
                'name' => 'Companies & Agencies',
                'seo_title' => 'Manufacturing, Import & Agency Software in Pakistan',
                'summary' => 'Production and work orders for factories, import shipments with landed cost, quotations and sales tax invoices, tax withheld by clients, and projects, retainers and timesheets for agencies.',
                'icon' => 'briefcase',
                'badge' => 'New',
                'notice' => 'New: factory, importer and agency tools are built and tested, and rolling out now. Sales tax is worked out at the rates you set, and once you '
                    .'connect FBR or your province’s tax authority with the credentials they give you, each taxed bill is sent to them. For FBR, the token comes from PRAL '
                    .'or another licensed integrator you appoint; FBR’s rules don’t let us request one for you. Keep filing your returns the way you do now.',
                'eyebrow' => 'Manufacturers, importers & agencies',
                'title' => 'Quote it, make it or do it, then bill it properly',
                'lead' => 'Send a quotation or proforma invoice, turn the accepted one into an invoice, an order or a project, and bill businesses with your sales tax and both tax numbers on it — while the factory runs work orders, the importer costs each shipment and the agency logs its hours.',
                'description' => 'Software for factories, importers and agencies in Pakistan: production and work orders, import shipments and landed cost, quotations, sales tax invoices, milestone and retainer billing and timesheets.',
                'shared_title' => 'What every company gets',
                'items' => [
                    ['receipt', 'Quotations & proforma invoices', 'Quote products or any line you type, in rupees or a foreign currency, as a PDF; the one they accept '
                        .'becomes an invoice in one step.'],
                    ['tag', 'Sales tax at your rates', 'Your sales tax rate, a different one for card payments if you need it, added on top or included in the price.'],
                    ['id', 'Both tax numbers on the invoice', 'Your NTN and STRN, and your customer’s business name, NTN and STRN, on every invoice.'],
                    ['calculator', 'Tax withheld by clients', 'A client pays less and sends a certificate for the rest; record it against the invoice and the bill is settled.'],
                    ['chart', 'Dues & statements', 'Who owes what on which invoice, and a running statement for every customer for any dates.'],
                    ['finger', 'Staff attendance', 'Staff clock in with a PIN, a QR badge or, for a factory or warehouse, a fingerprint device.'],
                    ['bell', 'Enquiries', 'Everyone who asks for prices, with who follows them up and when; the one who says yes becomes a customer and a quotation.'],
                ],
                'new' => ['Enquiries'],
                'spotlights' => [
                    ['Your rates, your returns', 'Sales tax uses the rates you set, and every invoice shows it. Connect FBR or your province’s tax '
                        .'authority with the credentials they give you, and each taxed bill is sent to them.'],
                    ['What your plan needs', 'Import shipments and landed cost sit with purchase orders, so they come with plans that include purchase orders. Timesheets are logged against your staff records, which live in Payroll, so they come with plans that include payroll.'],
                ],
                'related' => ['udhaar', 'payroll', 'reports'],
            ],
            'courier-logistics' => [
                'group' => BusinessGroup::Courier,
                'name' => 'Courier & Logistics',
                'seo_title' => 'Courier Management Software in Pakistan',
                'summary' => 'Parcel booking and labels, riders with their own phone screen, cash on delivery held for each shipper, and payouts you can explain line by line.',
                'icon' => 'truck',
                'badge' => 'New',
                'notice' => 'New: courier tools are built and tested, but no courier company has run its daily work on them yet, so we’ll set up your first branch and '
                    .'parcels with you. Tax kept back from COD is worked out at the rate you set; '
                    .'HisabOKitab doesn’t file that withholding with FBR, so check the rate and file your returns with your tax adviser.',
                'eyebrow' => 'Courier & delivery companies',
                'title' => 'Every parcel tracked, every rupee of COD accounted for',
                'lead' => 'Book parcels one by one or from a file, send them out on a rider’s run sheet, take the photo and the cash at the door, and pay each shipper what you hold for them, less your charges.',
                'description' => 'Courier software for Pakistan: parcel booking, barcode labels, rate cards by zone and weight, rider run sheets, proof of delivery, COD deposits, shipper payouts and WhatsApp tracking.',
                'shared_title' => 'What every courier gets',
                'items' => [
                    ['box', 'Booking & labels', 'Book one parcel or a whole CSV file, each with its own tracking number and a barcode label.'],
                    ['tag', 'Rate cards', 'Your price by zone and weight, with volumetric weight, fuel surcharge and COD fee, and a shipper’s own card where you agreed one.'],
                    ['route', 'Run sheets & riders', 'Hand a rider the day’s parcels; they see only their own, on their own phone login.'],
                    ['photo', 'Proof of delivery', 'A photo and the receiver’s name at the door, with a code sent on WhatsApp, or by SMS when WhatsApp can’t reach them, for shippers who ask.'],
                    ['banknotes', 'COD & payouts', 'What each rider brought back, what you hold for each shipper, and a payout that shows every parcel, charge and tax line.'],
                    ['chat', 'Tracking on WhatsApp', 'The receiver sends the tracking number to your WhatsApp number and gets the status back.'],
                ],
                'spotlights' => [
                    ['Your rate, your returns', 'If you keep tax back from COD, you type the rate and switch it on; it’s worked out on each parcel’s full COD and shown on the shipper’s payout before the amount they get. HisabOKitab doesn’t file it for you.'],
                ],
                'related' => ['payroll', 'cash-balances', 'reports'],
            ],
            ...HealthPages::group(),
        ];
    }

    /**
     * One page per business type, in menu order within each group.
     *
     * @return array<string, array<string, mixed>> SiteFeatures::all() shape plus group, category, short and optional pair
     */
    public static function all(): array
    {
        return [
            'mobile-shop' => [
                'group' => 'retail-shops',
                'category' => BusinessCategory::MobileElectronics,
                'name' => 'Mobile & Electronics Shops',
                'short' => 'Mobile shops',
                'seo_title' => 'Mobile Shop Software Pakistan: IMEI, Repairs & Loads',
                'summary' => 'IMEI checks, warranty, instalments, buybacks, repairs, SIMs, loads, bills and NADRA — each with its own screen and income.',
                'icon' => 'device',
                'eyebrow' => 'Mobile & electronics shops',
                'title' => 'Every income stream, not just product sales',
                'lead' => 'Phones with checked IMEIs, warranty and instalments, used-phone buybacks, repairs, SIM sales, balance & wallet loads, bills and NADRA — switched on for mobile shops.',
                'description' => 'Mobile shop software for Pakistan: IMEI checks, warranty, instalment sales, used-phone buyback and trade-in, repairs, SIMs, balance and wallet loads, bills and NADRA.',
                'items' => [
                    ['shield', 'IMEI check', 'Every IMEI must be 15 digits and pass the standard check digit, and the same IMEI can’t be entered twice.'],
                    ['check', 'PTA status', 'Mark each phone PTA approved or non-PTA, and it shows on the phone’s details and on the sale.'],
                    ['check', 'Warranty check', 'Brand or shop warranty is saved with the serial on each sale, so you can look up whether a phone is still covered.'],
                    ['calculator', 'Instalment sales', 'Split a sale into dated instalments; see what’s paid, due and late, and send WhatsApp reminders.'],
                    ['phone', 'Used-phone buyback', 'Buy a used phone over the counter with its IMEI and condition, and it goes into stock ready to resell.'],
                    ['layers', 'Trade-in at the counter', 'Take the customer’s old phone as part payment on a new one, in the same sale.'],
                    ['wrench', 'Repairs', 'Intake, status, charges and a “device ready” WhatsApp message.'],
                    ['device', 'SIM sales', 'Sell and track SIMs by network with revenue reporting.'],
                    ['bolt', 'Balance loads', 'Mobile load sales with your fee recorded as revenue.'],
                    ['wallet', 'Wallet loads', 'JazzCash and Easypaisa cash-in and cash-out, with the fee and the account balance tracked both ways.'],
                    ['receipt', 'Bills', 'Utility bill collection by provider, with fee income.'],
                    ['id', 'NADRA verification', 'Record verifications and the revenue they bring in.'],
                    ['sparkles', 'Counter services', 'Any other service you offer — photocopies, installations, setup — with its own categories and pricing.'],
                ],
                'spotlights' => [
                    ['Mobile & electronics shops', 'Phones with IMEIs, accessories, SIMs, loads, bills, NADRA and repairs — each with its own screen and fee income.'],
                ],
                'related' => ['cash-balances', 'pos', 'udhaar'],
            ],
            'pharmacy' => [
                'group' => 'retail-shops',
                'category' => BusinessCategory::Pharmacy,
                'name' => 'Pharmacy & Medical Store',
                'short' => 'Pharmacies',
                'seo_title' => 'Pharmacy Software in Pakistan: Medical Store POS',
                'summary' => 'Salt search with substitutes, batch numbers and expiry, box-strip-tablet selling and a prescription & controlled-drug register.',
                'icon' => 'heart',
                'eyebrow' => 'Pharmacies & medical stores',
                'title' => 'Run your medical store by salt, batch and expiry',
                'lead' => 'Find a medicine by its salt and offer a same-salt substitute, sell a box, a strip or a single tablet, and let the batch closest to expiry go first — with every prescription recorded.',
                'description' => 'Pharmacy software for Pakistani medical stores: search by salt or generic name, substitutes, DRAP numbers, batch and expiry tracking, strip and box selling and a prescription register.',
                'items' => [
                    ['eye', 'Search by salt', 'Search by generic (salt) name as well as brand, and see the same-salt substitutes you have in stock.'],
                    ['id', 'Medicine details', 'Keep each medicine’s generic name and DRAP registration number with the product.'],
                    ['clock', 'Expiry first, from day one', 'The batch closest to expiry sells first and expired stock can’t be sold — on from the day you sign up as a pharmacy.'],
                    ['receipt', 'Batch numbers', 'Record the batch number on every Stock In, and see it in stock history and on the expiry list.'],
                    ['box', 'Box, strip or tablet', 'Sell a whole box, a strip or a single tablet, each at its own price, while stock counts every tablet.'],
                    ['shield', 'Prescription register', 'Mark medicines as prescription-only or controlled; each sale gets a numbered register entry with prescriber and patient.'],
                    ['photo', 'Prescription photos & emergencies', 'Attach a photo of the prescription, kept private. No prescriber? It’s recorded as an emergency, with the reason.'],
                    ['chart', 'Import your medicine list', 'Bring medicines in from Excel with generic name, DRAP number and prescription columns.'],
                ],
                'spotlights' => [
                    ['Returns both ways, and udhaar too', 'Take back unopened medicine against its invoice for a refund or store credit, send short-dated or expired stock back to the distributor with a debit note, and keep an udhaar khata for regular customers with WhatsApp reminders.'],
                ],
                'related' => ['stock', 'returns-exchange', 'udhaar'],
            ],
            'kiryana-store' => [
                'group' => 'retail-shops',
                'category' => BusinessCategory::Kiryana,
                'name' => 'Kiryana & Grocery Store',
                'short' => 'Kiryana stores',
                'seo_title' => 'Kiryana Store Software: Grocery POS & Udhaar App',
                'summary' => 'Carton, pack and piece selling, expiry on from day one, and udhaar with a customer ledger link and JazzCash payments.',
                'icon' => 'store',
                'eyebrow' => 'Kiryana & general stores',
                'title' => 'The kiryana counter, without the khata register',
                'lead' => 'Scan and sell in seconds, buy by the carton and sell by the pack or piece, and keep every regular customer’s udhaar on their own link — with reminders on WhatsApp and payments by JazzCash.',
                'description' => 'Kiryana store software for Pakistan: fast barcode billing, carton and pack selling, expiry tracking, an udhaar khata with WhatsApp reminders, a customer ledger link and JazzCash payments.',
                'items' => [
                    ['cart', 'Fast barcode billing', 'Scan or search and the bill is ready, with partial payments and udhaar on the same screen.'],
                    ['box', 'Carton, pack or piece', 'Buy by the carton, then sell a whole pack or a single piece, each at its own price.'],
                    ['clock', 'Expiry from day one', 'The stock closest to expiry sells first, and expired goods can’t be billed by mistake.'],
                    ['wallet', 'Udhaar khata', 'Every regular customer’s balance itemised by sale, with polite WhatsApp reminders.'],
                    ['eye', 'Customer ledger link', 'Each customer gets a private link to check their own balance and dues any time.'],
                    ['phone', 'JazzCash payments', 'Customers pay their udhaar online into your own JazzCash merchant account.'],
                    ['bell', 'Low stock alerts', 'An email when a product runs low, so the shelf doesn’t go empty.'],
                    ['calculator', 'Loose items by weight', 'Sell daal, rice or sugar by the kg with quantities like 1.5 — a free feature we switch on when you ask.'],
                    ['qr', 'Weighing-scale labels', 'Scan the label your weighing scale prints and the item goes on the bill with the weight on the label.'],
                ],
                'spotlights' => [
                    ['Promotions and returns built in', 'Run a weekend discount on chosen items with start and end dates, take back a wrong item against its bill, and send expired or damaged goods back to the supplier with a debit note — all free on every plan.'],
                ],
                'related' => ['udhaar', 'stock', 'cash-balances'],
            ],
            'clothing-shoes' => [
                'group' => 'retail-shops',
                'category' => BusinessCategory::Clothing,
                'name' => 'Clothing & Shoe Shops',
                'short' => 'Clothing & shoes',
                'seo_title' => 'Clothing & Shoe Shop POS Software in Pakistan',
                'summary' => 'Sizes and colours with their own barcodes, a size-by-colour Stock In grid, labels, exchanges, store credit and season sales.',
                'icon' => 'layers',
                'eyebrow' => 'Clothing & shoes',
                'title' => 'Every size and colour, counted and labelled',
                'lead' => 'Receive a new design in every size and colour from one grid, print its barcode labels, and handle an exchange for another size in one step — for garments, shoes and fabric alike.',
                'description' => 'Clothing and shoe shop POS software for Pakistan: sizes and colours with barcodes, a size-by-colour Stock In grid, label printing, exchanges, store credit and season sale promotions.',
                'notice' => 'Sizes and colours, and fabric sold by the metre or gaz, are free features we switch on for your shop. Just ask when you sign up.',
                'items' => [
                    ['layers', 'Sizes & colours', 'One design in every size and colour, each with its own barcode, price and stock count.'],
                    ['box', 'Size-by-colour grid', 'Enter a whole delivery in one size-by-colour grid instead of line by line.'],
                    ['qr', 'Barcode labels', 'Print labels for everything a delivery brought in, straight after saving it.'],
                    ['check', 'Exchange for another size', 'Swap a size or colour in one step; the customer pays or gets back only the difference.'],
                    ['wallet', 'Store credit', 'No cash refund? Give store credit the customer spends on their next visit.'],
                    ['sparkles', 'Season sales', 'Percent or flat off on chosen designs or categories, with start and end dates.'],
                    ['receipt', 'Returns & credit notes', 'Take items back against the original bill, with a credit note PDF.'],
                    ['calculator', 'Fabric by the metre', 'Sell unstitched fabric by the metre or gaz, down to fractions.'],
                    ['scissors', 'Alterations', 'A garment in with the work to do, the charge and a pickup date; mark it ready, tell the customer on WhatsApp, and bill '
                        .'the charge when it’s collected.'],
                    ['lock', 'Layaway', 'Put items aside against a deposit. They’re held from the counter until the customer picks them up and pays the rest.'],
                ],
                'spotlights' => [
                    ['Garments and shoes alike', 'Men, Women and Kids categories are ready when you sign up as a clothing & shoes shop, and shoe sizes work exactly like garment sizes.'],
                ],
                'related' => ['returns-exchange', 'stock', 'pos'],
            ],

            'wholesaler' => [
                'group' => 'wholesale-distribution',
                'category' => BusinessCategory::Wholesaler,
                'name' => 'Wholesalers',
                'short' => 'Wholesalers',
                'seo_title' => 'Wholesale Billing Software Pakistan: Credit & Aging',
                'summary' => 'Wholesale price lists, credit limits and dues aging, a cheque and PDC register, purchase returns and bonus stock.',
                'icon' => 'building',
                'eyebrow' => 'Wholesalers',
                'title' => 'Wholesale billing that knows every customer’s rate and limit',
                'lead' => 'Bill trade customers at their wholesale price, stop a sale that breaks their credit limit and see exactly who is paying late — with cheques, purchase returns and bonus stock handled too.',
                'description' => 'Wholesale billing software for Pakistan: wholesale price per customer, last rate, credit limits, payment terms, dues aging, a cheque and PDC register, purchase returns and bonus quantity.',
                'items' => [
                    ['tag', 'Wholesale price list', 'A wholesale price on every product, picked automatically for trade customers; walk-ins pay retail.'],
                    ['eye', 'Last rate', 'The rate this customer last paid for a product, shown on the bill with a one-tap Use.'],
                    ['box', 'Cartons and pieces', 'Sell by the carton, the pack or the piece, each at its own price, while stock counts every piece.'],
                    ['shield', 'Credit limit with approval', 'Over the limit? The sale waits for the owner’s approval, and the reason is kept with the bill.'],
                    ['chart', 'Terms & dues aging', 'Due dates from each customer’s terms, and an aging report from 0–30 to 90+ days.'],
                    ['banknotes', 'Cheques & PDC', 'Post-dated cheques from customers and to suppliers, tracked until they clear; a bounce puts the balance back.'],
                    ['return', 'Purchase returns', 'Send goods back to the supplier from the batch they came in, with a debit note that comes off what you owe.'],
                    ['gift', 'Bonus quantity', 'Record the free pieces a supplier adds to a delivery; their cost is spread over every piece.'],
                    ['truck', 'Bilty & transporter', 'The transporter, bilty number, vehicle and packages for goods sent by road, recorded on the bill and printed on the invoice.'],
                ],
                'spotlights' => [
                    ['Your price list, applied at the counter', 'Set a wholesale price once per product. Trade customers get it on every bill, walk-ins pay retail, and you can still type a special rate on any line — with a warning if it’s below cost.'],
                ],
                'related' => ['purchase-orders', 'udhaar', 'reports'],
            ],
            'trader' => [
                'group' => 'wholesale-distribution',
                'category' => BusinessCategory::Trader,
                'name' => 'Traders',
                'short' => 'Traders',
                'seo_title' => 'Trading Business Software: Rates, Credit & Contra',
                'summary' => 'Wholesale rates, credit control and aging, cheques both ways, purchase returns, bonus stock and contra with parties you buy from and sell to.',
                'icon' => 'arrows',
                'eyebrow' => 'Traders',
                'title' => 'Buy from them, sell to them, settle it in one entry',
                'lead' => 'Traders deal both ways with the same parties. HisabOKitab keeps wholesale rates and credit limits for buyers, tracks cheques both ways, and sets off what a party owes you against what you owe them.',
                'description' => 'Software for trading businesses in Pakistan: wholesale rates per customer, credit limits, dues aging, cheques both ways, purchase returns, bonus quantity and contra settlement between parties.',
                'items' => [
                    ['tag', 'Wholesale rates', 'A wholesale rate on every product, picked automatically for trade customers, with the last rate one tap away.'],
                    ['arrows', 'Contra settlement', 'Link a supplier to their customer account and set off what each owes the other, with no cash changing hands.'],
                    ['banknotes', 'Cheques both ways', 'Cheques you hold and cheques you’ve given, each paying nothing until it clears.'],
                    ['shield', 'Credit limits', 'A sale past a customer’s limit waits for the owner’s approval, with the reason recorded.'],
                    ['chart', 'Dues aging', 'Who is late, by how long, with bills and cash udhaar kept apart.'],
                    ['return', 'Purchase returns', 'Return goods to the supplier with a debit note, taken off what you owe or paid back.'],
                    ['gift', 'Bonus quantity', 'Free pieces on a delivery recorded with the Stock In, spreading the cost.'],
                    ['users', 'Party statements', 'A running statement for every customer and supplier, for any dates.'],
                    ['truck', 'Bilty & transporter', 'The transporter, bilty number, vehicle and packages for goods sent by road, recorded on the bill and printed on the invoice.'],
                ],
                'spotlights' => [
                    ['Contra, done properly', 'A contra only ever sets off sale bills against stock bills, never cash udhaar, and can be undone — so both ledgers stay right.'],
                ],
                'related' => ['purchase-orders', 'udhaar', 'cash-balances'],
            ],
            'distributor' => [
                'group' => 'wholesale-distribution',
                'category' => BusinessCategory::Distributor,
                'name' => 'Distributors',
                'short' => 'Distributors',
                'seo_title' => 'FMCG Distribution Software Pakistan: Routes & Schemes',
                'summary' => 'Trade prices, sales orders, load sheets, routes and bookers, trade schemes and claims, and credit and recovery control for FMCG distributors.',
                'icon' => 'truck',
                'eyebrow' => 'Distributors',
                'title' => 'From booked order to delivered, collected and claimed',
                'lead' => 'Book orders route by route, hold the stock, send the van out with a printed load sheet, settle what came back — and claim every trade scheme’s free goods back from the company.',
                'description' => 'FMCG distribution software for Pakistan: trade prices, sales orders with held stock, load sheets and delivery challans, routes and bookers, trade schemes and claims, credit limits and aging.',
                'items' => [
                    ['receipt', 'Sales orders', 'Book an order for a shop and its stock is held, so the counter can’t sell it twice before delivery.'],
                    ['truck', 'Load sheets & challans', 'One van run: a loading list, stops in visiting order and a challan for each delivery, then settle what came back.'],
                    ['device', 'Order booker’s phone', 'A booker signs in on their phone, picks a shop on their route and books its order, the same as the office form.'],
                    ['photo', 'Proof of delivery', 'The salesman takes a photo or the shop’s signature on the phone when an order is delivered.'],
                    ['box', 'Van stock count', 'Record what went on the van and count what came back at settlement; anything short or over shows against the load.'],
                    ['route', 'Routes & visiting order', 'Put every shop on a route in the order you visit them, each route with its booker.'],
                    ['users', 'Sales by booker & route', 'Record who booked each bill and compare sales by booker, route and brand.'],
                    ['gift', 'Trade schemes', '10 + 1 free and similar schemes, added to the bill and the order automatically while they run.'],
                    ['ticket', 'Scheme claims', 'Claim the free goods back from the company invoice by invoice, settled as credit or cash.'],
                    ['tag', 'Trade prices', 'Retailers get your trade price automatically, with the last rate one tap away.'],
                    ['shield', 'Credit limits', 'A bill past a retailer’s limit waits for the owner’s approval.'],
                    ['chart', 'Credit & recovery control', 'Due dates from each retailer’s terms and an aging report from 0–30 to 90+ days.'],
                    ['banknotes', 'Cheques & PDC', 'Post-dated cheques tracked until they clear; a bounce puts the balance back.'],
                    ['return', 'Purchase returns', 'Expired or damaged goods back to the company with a debit note.'],
                    ['box', 'Bonus quantity', 'Free goods on a company delivery recorded with the Stock In, spreading the cost.'],
                    ['bell', 'Enquiries from new shops', 'A shop on your beat that isn’t buying yet: note who follows it up and when, and when it says yes, add it to a route as a customer.'],
                    ['cart', 'Purchase suggestions', 'What booked orders still need and what’s down to its reorder level, less what’s already on order, grouped by the company you buy it from.'],
                ],
                'new' => ['Enquiries from new shops', 'Purchase suggestions'],
                'spotlights' => [
                    ['How a day runs', 'Orders are booked for each shop on a route, their stock is held, the van leaves with a load sheet, deliveries become bills with a challan, and the load sheet is settled with what came back.'],
                    ['What it doesn’t do yet', 'The booker’s phone screen needs signal while they book, and a van’s load is a count, not a stock move: stock leaves only when an order is delivered.'],
                ],
                'related' => ['purchase-orders', 'reports', 'multi-branch'],
            ],

            'social-seller' => [
                'group' => 'online-sellers',
                'category' => BusinessCategory::SocialSeller,
                'name' => 'Social Media Sellers',
                'short' => 'Social sellers',
                'seo_title' => 'Instagram & Facebook Seller Software: COD & Couriers',
                'summary' => 'Orders from Instagram, Facebook and WhatsApp with delivery charges, COD parcels, courier payouts, RTO returns and payment links.',
                'icon' => 'chat',
                'eyebrow' => 'Instagram, Facebook & WhatsApp sellers',
                'title' => 'Sell from your DMs, keep the books like a business',
                'lead' => 'Take the order from Instagram, Facebook or WhatsApp, add the delivery charge, send it by courier and know which parcels the courier still owes you for — with fake-order warnings and returns handled.',
                'description' => 'Software for Instagram, Facebook and WhatsApp sellers in Pakistan: orders with delivery charges, COD parcels, courier payout reconciliation, RTO returns, refusal warnings and payment links.',
                'items' => [
                    ['chat', 'Orders from every chat', 'Ring up a DM order in seconds, marked by channel, with the buyer found or added by phone number.'],
                    ['truck', 'Delivery charge on the bill', 'Address, city and delivery charge on the order; the courier collects goods and delivery together.'],
                    ['map', 'Courier parcels', 'Book Leopards, PostEx, TCS, Trax or M&P on plans with courier booking, or type in a tracking number from any courier.'],
                    ['banknotes', 'COD reconciliation', 'Record each courier payout against its statement: every parcel paid, fees and tax to expenses.'],
                    ['return', 'RTO handling', 'A refused parcel comes back into stock, damaged pieces are written off and the return charge is noted.'],
                    ['bell', 'Fake-order warnings', 'A phone number that refused parcels before is flagged on the next order.'],
                    ['link', 'Payment links', 'Send a JazzCash link for one order; the payment marks that order paid.'],
                    ['star', 'Review requests', 'Ask for a rating on WhatsApp once a parcel is delivered.'],
                ],
                'spotlights' => [
                    ['Your WhatsApp, posts and ads, too', 'On plans that include them, the same account runs a WhatsApp ordering chatbot, designed Facebook and Instagram posts, and Meta ads that open a chat with you.'],
                ],
                'related' => ['courier-booking', 'whatsapp-ordering', 'social-posting'],
            ],
            'daraz-seller' => [
                'group' => 'online-sellers',
                'category' => BusinessCategory::DarazSeller,
                'name' => 'Daraz Sellers',
                'short' => 'Daraz sellers',
                'seo_title' => 'Daraz Seller Inventory Software & Payout Reconciliation',
                'summary' => 'Import Daraz orders and payout statements from Seller Center, match SKUs once, and see Daraz’s commission and fees on every order.',
                'icon' => 'cart',
                'notice' => 'Daraz imports read the order and statement files Seller Center exports. They haven’t been run on a real seller’s file yet, so send us yours and we’ll check it with you first.',
                'eyebrow' => 'Daraz sellers',
                'title' => 'Your Daraz orders and payouts, reconciled',
                'lead' => 'Upload the orders file from Seller Center and each order is sold out of your stock. When Daraz pays, upload the statement: commission, fees and tax go to expenses, and only what reached your account shows as cash.',
                'description' => 'Daraz seller inventory software for Pakistan: import Seller Center order files and payout statements, match Seller SKUs once, reconcile commission, fees and tax, and keep one stock for every channel.',
                'items' => [
                    ['receipt', 'Orders from Seller Center', 'Upload the orders file as it comes; every order whose Seller SKU matches is sold from your stock at once.'],
                    ['tag', 'Match SKUs once', 'Pick the product for an unknown Seller SKU one time, and every later file matches it by itself.'],
                    ['arrows', 'Status from newer files', 'A newer file moves orders to delivered or returned; the same file twice changes nothing.'],
                    ['banknotes', 'Payout statements', 'Upload the account statement when Daraz pays, check it against the file’s own total, and record it as one payout.'],
                    ['calculator', 'Commission, fees & tax', 'Each order’s charges go to expenses and the tax Daraz held is kept apart, so your profit is the real one.'],
                    ['wallet', 'Never customer udhaar', 'What Daraz owes you for delivered orders is owed by Daraz, not shown as a customer’s udhaar.'],
                    ['return', 'Returned orders', 'Returns from the file put the stock back, with damaged pieces written off.'],
                    ['box', 'One stock for every channel', 'Daraz, WhatsApp, social and counter orders all sell from the same stock count.'],
                ],
                'spotlights' => [
                    ['What isn’t covered yet', 'Stock sent to a Daraz warehouse (Fulfilled by Daraz) isn’t counted apart from the rest, and Daraz’s stock figure isn’t updated for you: change it in Seller Center when you restock.'],
                ],
                'related' => ['stock', 'courier-booking', 'reports'],
            ],
            'online-brand' => [
                'group' => 'online-sellers',
                'category' => BusinessCategory::OnlineBrand,
                'name' => 'Online Brands',
                'short' => 'Online brands',
                'seo_title' => 'Shopify Inventory Software Pakistan for Online Brands',
                'summary' => 'Connect Shopify or WooCommerce, keep one stock across your store, Daraz and social, and reconcile COD payouts and returns.',
                'icon' => 'sparkles',
                'notice' => 'Shopify and WooCommerce connections come with plans that include the online store connection, and haven’t connected a live store yet — we’ll set up your first connection with you.',
                'eyebrow' => 'Small online brands',
                'title' => 'Your store, your stock and your cash, in step',
                'lead' => 'Connect your Shopify or WooCommerce store so its stock follows HisabOKitab and its orders land in one inbox, ship by courier and reconcile every payout — while WhatsApp, Daraz and Instagram orders sell from the same stock.',
                'description' => 'Shopify and WooCommerce inventory software for Pakistani online brands: live stock to your store, orders into one inbox, COD courier payouts, RTO returns, delivery charges and payment links.',
                'items' => [
                    ['globe', 'Shopify & WooCommerce', 'Connect your store from Settings, no developer needed: stock changes in HisabOKitab update your store.'],
                    ['check', 'One order inbox', 'Website orders land next to WhatsApp orders; accepted ones become sales from the right batch.'],
                    ['lock', 'No overselling', 'Stock in pending website, WhatsApp and booked orders is held back from every channel.'],
                    ['receipt', 'Any other website', 'Built your own site? Your developer connects it through our documented API and signed webhooks.'],
                    ['banknotes', 'COD payouts', 'Courier payouts recorded against their statements, net of fees and tax.'],
                    ['return', 'Returns & RTO', 'Returned parcels back into stock, damaged pieces written off, return charges noted.'],
                    ['link', 'Payment links', 'A JazzCash link for one order, so a buyer can pay before dispatch.'],
                    ['layers', 'Sizes & colours', 'Each design in every size and colour with its own barcode — a free feature we switch on when you ask.'],
                ],
                'spotlights' => [
                    ['No website yet?', 'Send us a website request from inside the app and we’ll talk you through the options.'],
                ],
                'related' => ['online-store', 'courier-booking', 'stock'],
            ],

            'salon' => [
                'group' => 'salon-gym-fitness',
                'category' => BusinessCategory::Salon,
                'name' => 'Salons & Barbers',
                'short' => 'Salons',
                'seo_title' => 'Salon Software Pakistan: Salon POS & Appointments',
                'summary' => 'Appointment booking and a walk-in queue, a service menu, staff commission, packages, gift vouchers and reminders for salons, barbers and beauty parlours.',
                'icon' => 'scissors',
                'eyebrow' => 'Salons, barbers & beauty parlours',
                'title' => 'Every chair booked, every stylist paid right',
                'lead' => 'Book clients by stylist without double-booking, give walk-ins a queue number, bill services and products together, and work out each stylist’s commission for payroll.',
                'description' => 'Salon software for Pakistan: salon POS with appointment booking by stylist, a walk-in queue, service menu, staff commission, packages, gift vouchers and reminders for beauty parlours and barbers.',
                'items' => [
                    ['calendar', 'Appointment booking', 'The day in a column per stylist; a booking that overlaps the same stylist’s is refused.'],
                    ['clock', 'Walk-in queue', 'Walk-ins get the day’s next queue number, next to the bookings.'],
                    ['sparkles', 'Service menu & one bill', 'Haircut, colour or facial with its price and time, billed with the products sold; the products a service uses '
                        .'come off stock by themselves.'],
                    ['users', 'Staff commission', 'A % or a fixed amount per service for each stylist, after discounts and returns, onto the payslip.'],
                    ['ticket', 'Packages & memberships', 'Sell a five-facial package or a monthly membership, used visit by visit.'],
                    ['gift', 'Gift vouchers & deposits', 'Vouchers with their own code, and deposits taken ahead for bridal or party bookings.'],
                    ['id', 'Client notes', 'Hair type, allergies and preferences on each client’s page.'],
                    ['bell', 'Reminders & broadcasts', 'Appointment reminders on WhatsApp, and one message to all your clients for an offer.'],
                    ['calendar', 'Online booking & waitlist', 'Clients book a free time on your booking page; a waitlist offers a cancelled time to the next in line.'],
                    ['arrows', 'Automatic renewals', 'Memberships renew and are charged through your own Safepay account, once the client approves it in Safepay’s checkout.'],
                ],
                'pair' => ['Salon and spa under one roof?', 'Sign up as a salon and tick “Spa” too: both trades’ tools run in one business, with one service menu, one calendar and one team.'],
                'related' => ['payroll', 'pos', 'udhaar'],
            ],
            'spa' => [
                'group' => 'salon-gym-fitness',
                'category' => BusinessCategory::Spa,
                'name' => 'Spas & Beauty Clinics',
                'short' => 'Spas',
                'seo_title' => 'Spa & Beauty Clinic Software: Bookings & Packages',
                'summary' => 'Treatment bookings by therapist, session packages, memberships, gift vouchers, deposits and client notes for spas and beauty clinics.',
                'icon' => 'heart',
                'eyebrow' => 'Spas & beauty clinics',
                'title' => 'Treatments booked, packages tracked, therapists paid',
                'lead' => 'Book each treatment with the right therapist for the right time, sell packages of sessions and track what’s left, take deposits and sell gift vouchers — with every client’s notes in one place.',
                'description' => 'Spa and beauty clinic software for Pakistan: treatment bookings by therapist, session packages and memberships, gift vouchers, deposits, client notes, therapist commission and WhatsApp reminders.',
                'items' => [
                    ['calendar', 'Bookings by therapist', 'Each therapist’s day at a glance; a treatment that overlaps another booking is refused.'],
                    ['clock', 'Treatment times', 'Each treatment’s time sizes its booking on the calendar.'],
                    ['ticket', 'Session packages', 'A package of sessions on the treatments you choose, optionally to use within a time; each visit uses one.'],
                    ['arrows', 'Memberships', 'Monthly or yearly memberships that renew from the day they end, and freeze when a client travels.'],
                    ['gift', 'Gift vouchers', 'Sold now with their own code and spent later by whoever holds them.'],
                    ['wallet', 'Deposits', 'Money taken ahead for a booking, used on the final bill.'],
                    ['id', 'Client notes', 'Skin type, allergies and treatment history on the client’s page.'],
                    ['users', 'Therapist commission', 'Commission per treatment for each therapist, worked out for payroll.'],
                    ['box', 'Products used', 'Set what each treatment uses, and it comes off stock when the treatment is billed.'],
                    ['calendar', 'Online booking & waitlist', 'Clients book a free time on your booking page; a waitlist offers a cancelled time to the next in line.'],
                    ['arrows', 'Automatic renewals', 'Memberships renew and are charged through your own Safepay account, once the client approves it in Safepay’s checkout.'],
                ],
                'pair' => ['Spa with a salon?', 'Sign up as a spa and tick “Salon” too: treatments, haircuts and packages run in one business, from one menu and one calendar.'],
                'related' => ['payroll', 'pos', 'udhaar'],
            ],
            'gym' => [
                'group' => 'salon-gym-fitness',
                'category' => BusinessCategory::Gym,
                'name' => 'Gyms & Fitness Clubs',
                'short' => 'Gyms',
                'seo_title' => 'Gym Management Software Pakistan: Fees & Biometric',
                'summary' => 'Memberships with renewals and freezes, fee reminders, fingerprint (ZKTeco) or QR check-in, classes, trainer commission and staff attendance.',
                'icon' => 'dumbbell',
                'notice' => 'Fingerprint check-in works with ZKTeco-type devices that support Cloud Server (ADMS) mode. It hasn’t run on a real device yet, so we’ll set up your first one with you. QR member cards work with any scanner.',
                'eyebrow' => 'Gyms & fitness clubs',
                'title' => 'Members in, fees collected, a door that knows who’s paid',
                'lead' => 'Sell monthly memberships and packages, check members in by fingerprint or QR card, remind them before the fee is due — and the fingerprint device drops members whose membership has ended.',
                'description' => 'Gym management software for Pakistan: memberships, renewals and freezes, gym fee reminders on WhatsApp, biometric attendance with ZKTeco fingerprint devices, QR check-in and trainer commission.',
                'items' => [
                    ['arrows', 'Memberships & renewals', 'Monthly, quarterly or yearly; a renewal carries on from the day the current one ends.'],
                    ['clock', 'Freeze', 'Pause a membership for travel or illness, up to the days you allow; the end date moves with it.'],
                    ['finger', 'Fingerprint check-in', 'ZKTeco-type devices send check-ins over the internet; lapsed members come off the device each night.'],
                    ['qr', 'QR member cards', 'Print a card for each member and check them in with any QR scanner.'],
                    ['bell', 'Fee reminders', 'Renewal reminders on WhatsApp before a membership ends, with Expiring and Expired lists.'],
                    ['calendar', 'Classes & PT sessions', 'Classes with a set number of places, and personal training sessions from packages.'],
                    ['wallet', 'Dues at the desk', 'Checking a member in shows what they still owe.'],
                    ['users', 'Trainer commission & attendance', 'Trainers’ commission for payroll, and staff clocking in on the same device.'],
                    ['chart', 'Progress & workout plans', 'Weight and measurements on a chart over time, and the workout plan their trainer wrote, on each member’s page.'],
                    ['calendar', 'Online booking & waitlist', 'Clients book a free time on your booking page; a waitlist offers a cancelled time to the next in line.'],
                    ['arrows', 'Automatic renewals', 'Memberships renew and are charged through your own Safepay account, once the client approves it in Safepay’s checkout.'],
                ],
                'spotlights' => [
                    ['The device and the fee register, talking', 'In most gyms the fingerprint machine and the fee register never meet. Here the device checks members in, and members whose membership has ended are taken off it until they renew.'],
                ],
                'pair' => ['Gym with personal training?', 'Sign up as a gym and tick “Personal training” too: memberships, PT packages and trainer commission all run from one business.'],
                'related' => ['payroll', 'udhaar', 'pos'],
            ],
            'personal-training' => [
                'group' => 'salon-gym-fitness',
                'category' => BusinessCategory::PersonalTraining,
                'name' => 'Personal Trainers & Studios',
                'short' => 'Trainers',
                'seo_title' => 'Personal Trainer & Fitness Studio Software',
                'summary' => 'Session packages, client bookings and small classes, QR check-in, client notes and WhatsApp broadcasts for personal trainers and fitness studios.',
                'icon' => 'users',
                'eyebrow' => 'Personal trainers & fitness studios',
                'title' => 'Sessions sold, booked and counted',
                'lead' => 'Sell 12-session packages or monthly plans, book each client into your calendar or a small class, count every session used — and keep diet plans and progress notes on the client’s page.',
                'description' => 'Personal trainer and fitness studio software for Pakistan: session packages and memberships, client bookings and small classes, QR check-in, client notes, WhatsApp broadcasts and trainer commission.',
                'items' => [
                    ['ticket', 'Session packages', 'A number of sessions to use within a time; each booking uses one, and you see what’s left.'],
                    ['calendar', 'Bookings & small classes', 'One-to-one sessions or a class with a set number of places, with no double-booking.'],
                    ['qr', 'QR check-in', 'A printed card for each client, checked in with any QR scanner.'],
                    ['id', 'Client notes', 'Goals, injuries, diet plans and progress on each client’s page.'],
                    ['chat', 'Broadcasts', 'New timings or a diet plan to all your clients in one message.'],
                    ['bell', 'Renewal reminders', 'A WhatsApp reminder before a package or membership runs out.'],
                    ['arrows', 'Memberships with freeze', 'Monthly plans that renew from their end date, and pause when a client travels.'],
                    ['users', 'Trainer commission', 'Each trainer’s commission on the sessions they took, for payroll.'],
                    ['chart', 'Progress & workout plans', 'Weight and measurements on a chart over time, and the workout plan their trainer wrote, on each member’s page.'],
                    ['calendar', 'Online booking & waitlist', 'Clients book a free time on your booking page; a waitlist offers a cancelled time to the next in line.'],
                    ['arrows', 'Automatic renewals', 'Memberships renew and are charged through your own Safepay account, once the client approves it in Safepay’s checkout.'],
                ],
                'pair' => ['Training inside a gym?', 'Sign up as personal training and tick “Gym” too: memberships, check-in and PT packages run together in one business.'],
                'related' => ['payroll', 'udhaar', 'pos'],
            ],
            'repair-workshop' => [
                'group' => 'repair-service-centres',
                'category' => BusinessCategory::RepairWorkshop,
                'name' => 'Repair Workshops',
                'short' => 'Workshops',
                'seo_title' => 'Workshop Management & Job Card Software Pakistan',
                'summary' => 'Job cards for auto, bike, AC and appliance repair: estimates, parts from stock, a ready message on WhatsApp and service-due reminders.',
                'icon' => 'wrench',
                'eyebrow' => 'Auto, bike, AC & appliance workshops',
                'title' => 'Job cards from drop-off to delivery',
                'lead' => 'Open a job card when the car, bike, AC or appliance comes in, get the customer’s OK on the estimate, use parts from stock, tell them on WhatsApp when it’s ready — and remind them when the next service is due.',
                'description' => 'Workshop management software for Pakistan: job cards for auto, bike, AC and appliance repair, estimates, parts from stock, technician commission, advances, warranty and service reminders.',
                'items' => [
                    ['clipboard', 'Job cards', 'Each unit with the details its kind needs — vehicle number, model or serial — plus the fault, technician and promised date.'],
                    ['calculator', 'Estimates & approval', 'Parts and labour lines with the customer’s OK recorded, and asked for again if the price changes.'],
                    ['box', 'Parts from stock', 'Parts are held for the job and come out of stock when it’s billed, costed from the right batch.'],
                    ['map', 'Site visits', 'Work at the customer’s place, with the address and a visit charge on the job.'],
                    ['bell', 'Ready on WhatsApp', 'Tell the customer their unit is ready with one message, sent for you or with one tap.'],
                    ['clock', 'Service-due reminders', 'Set the next service in days; the customer is reminded on WhatsApp when it’s due.'],
                    ['users', 'Technician commission', 'Each technician’s commission on the labour they did, worked out for payroll.'],
                    ['wallet', 'Advances', 'Take an advance on a big job and use it on the final bill.'],
                    ['shield', 'Maintenance contracts (AMC)', 'Sell a yearly contract on an ordinary bill; jobs under it bill what it covers at nothing, and each billed '
                        .'job counts as one of its visits.'],
                    ['photo', 'Photos & checklist', 'Photos of the unit as it comes in, and a checklist ticked on the job card and printed with it.'],
                    ['clock', 'Unit history', 'Every earlier job on the same serial or vehicle number, one tap from the new job card.'],
                ],
                'spotlights' => [
                    ['Warranty from the day it leaves', 'Billing the job prints parts and labour on one invoice, and the warranty starts on the day of delivery.'],
                    ['Phone repair counters', 'Mobile and laptop repair counters keep the simple Repairs screen of the mobile shop setup. Workshops get full job cards: several units, parts and labour, estimates and technicians.'],
                ],
                'related' => ['pos', 'payroll', 'udhaar'],
            ],
            'school' => [
                'group' => 'schools-academies',
                'category' => BusinessCategory::School,
                'name' => 'Schools',
                'short' => 'Schools',
                'seo_title' => 'School Management Software Pakistan: Fees & Results',
                'summary' => 'Class 1 to Matric with sections, family fee vouchers with transport, report cards with positions, weekly timetables and gate check-in for private schools.',
                'icon' => 'building-library',
                'eyebrow' => 'Private schools',
                'title' => 'Every family’s fee on one voucher, every month',
                'lead' => 'Set tuition per class, issue the month’s vouchers for the whole school at once, and collect from each family at the counter — with admission, annual and transport charges added when they’re due.',
                'description' => 'School management software for Pakistan: classes and sections, family fee vouchers with transport, late fines, report cards with position, timetables and student ID cards.',
                'items' => [
                    ['layers', 'Classes & sections', 'Class 1 to Matric, each with its sections and its teachers.'],
                    ['receipt', 'Monthly fee vouchers', 'Tuition per class, and annual or exam charges only in the months you choose.'],
                    ['users', 'Families & siblings', 'One voucher per family, with a sibling concession where you give one.'],
                    ['tag', 'Own amounts', 'Scholarships, staff children and any child’s own fee.'],
                    ['truck', 'Transport routes', 'Each route’s monthly fee and stops, billed on the voucher of every child who rides it.'],
                    ['clock', 'Late fines', 'Once per voucher not paid by its due date, on the next voucher.'],
                    ['calendar', 'Weekly timetable', 'Each section’s week period by period, a Friday timetable of its own, and no teacher booked in two places.'],
                    ['clipboard', 'Report cards with position', 'Marks, grade and position in the section, with a parent copy and a school copy.'],
                    ['lock', 'Teachers see their own classes', 'A teacher’s login shows only the sections and subjects they teach.'],
                    ['arrows', 'Promotion', 'Move a whole section up at the new session in one step.'],
                    ['qr', 'Gate check-in', 'The QR on a student’s card, or a fingerprint with the parent’s consent, marks them present on arrival.'],
                ],
                'spotlights' => [
                    ['The teacher’s register always wins', 'A card scan or fingerprint marks a child present, or late after the time you set. The class teacher can still change it, and a missed scan never marks anyone absent.'],
                ],
                'pair' => ['An evening academy in the same building?', 'Sign up as a school and tick “Academy” too: both run in one business, with one fee book for each family.'],
                'related' => ['payroll', 'udhaar', 'pos'],
            ],
            'college' => [
                'group' => 'schools-academies',
                'category' => BusinessCategory::College,
                'name' => 'Colleges',
                'short' => 'Colleges',
                'seo_title' => 'College Management Software Pakistan: Fees & Attendance',
                'summary' => 'FSc, ICS and degree programs with sections, monthly or semester fees, scholarships, exams with results, lecture timetables and transport for colleges.',
                'icon' => 'academic-cap',
                'eyebrow' => 'Intermediate & degree colleges',
                'title' => 'Fees by program, attendance by section',
                'lead' => 'Set fees per program, charge them monthly or only in the months a semester starts, and follow up defaulters — with each section’s attendance, results and timetable kept by its teachers.',
                'description' => 'College management software for Pakistan: programs and sections, monthly or semester fee vouchers, scholarships, defaulters, attendance, exam results and lecture timetables.',
                'items' => [
                    ['layers', 'Programs & sections', 'FSc, ICS, BA or any program, each with its sections.'],
                    ['receipt', 'Monthly or semester fees', 'Charge a fee every month, only in the months a semester starts, or per semester by credit hour.'],
                    ['tag', 'Scholarships', 'A concession % or a student’s own amount for any fee.'],
                    ['chart', 'Defaulters', 'Who is behind, since when, and how much.'],
                    ['check', 'Section attendance', 'Marked by the teacher, with a month register per section.'],
                    ['clipboard', 'Exams & results', 'A pass mark per subject; failing one paper fails the result, and passes are ranked in the section.'],
                    ['academic-cap', 'Semesters, GPA & transcripts', 'Courses with credit hours registered each semester, grade points on your own scale, GPA and CGPA, and a printed transcript.'],
                    ['calendar', 'Lecture timetable', 'Each section’s lectures period by period, with no teacher in two rooms at once.'],
                    ['truck', 'College transport', 'Route fees on the voucher, only for students who ride the van or bus.'],
                    ['lock', 'Parent or student link', 'Fees and online payment; attendance and results only with a code sent to the family’s mobile.'],
                    ['finger', 'Card or fingerprint check-in', 'Students check in with their card’s QR code, or a fingerprint once consent is recorded.'],
                ],
                'spotlights' => [
                    ['Teachers scoped to their subjects', 'Tick “Only their own classes” on a role and each lecturer sees and marks only the sections and subjects they teach, while the office sees the whole college.'],
                ],
                'related' => ['payroll', 'udhaar', 'pos'],
            ],
            'academy' => [
                'group' => 'schools-academies',
                'category' => BusinessCategory::Academy,
                'name' => 'Academies & Tuition Centres',
                'short' => 'Academies',
                'seo_title' => 'Academy Management Software Pakistan: Batches & Fees',
                'summary' => 'Batches with their own days and fees, one monthly voucher per family, teacher fee share, batch tests with positions and attendance for academies and tuition centres.',
                'icon' => 'pencil',
                'eyebrow' => 'Academies & tuition centres',
                'title' => 'Monthly fees collected without chasing',
                'lead' => 'Put students in batches, issue the month’s fees in one go, see who hasn’t paid, and message their parents on WhatsApp — with each teacher’s share of the fees worked out for you.',
                'description' => 'Academy and tuition centre software for Pakistan: batches, monthly fee vouchers per family, teacher fee share on payroll, batch tests and results, attendance and WhatsApp reminders.',
                'items' => [
                    ['layers', 'Batches', 'MDCAT, O-Level, Matric or any batch, each with its own days, time, fee and teacher.'],
                    ['receipt', 'Monthly fees in one go', 'Every batch a student takes on one voucher for the month, with their concession % off.'],
                    ['users', 'Family accounts', 'Brothers and sisters in different batches pay into one family account.'],
                    ['chart', 'Who hasn’t paid', 'Defaulters with what they owe and a one-tap WhatsApp reminder.'],
                    ['check', 'Attendance', 'Marked by the teacher, with an absence alert to the parent.'],
                    ['banknotes', 'Teacher fee share', 'A teacher’s % of the fees actually collected for their batch, added to their payslip.'],
                    ['clipboard', 'Tests & results', 'Batch tests with marks and a position on each paper, and a report card for parents.'],
                    ['qr', 'Card check-in', 'Students check in with the QR code on their ID card as they arrive.'],
                ],
                'spotlights' => [
                    ['Fee share on what’s collected, not billed', 'A teacher earns their share only when the family pays. Money that comes in after payroll is closed goes onto the next payslip, never into a paid one. Payroll comes with the plans that include it.'],
                ],
                'pair' => ['Run with a school?', 'Sign up as an academy and tick “School” too: the school and the evening academy share one fee book for each family.'],
                'related' => ['payroll', 'udhaar', 'pos'],
            ],
            'restaurants' => [
                'group' => 'food-restaurants',
                'category' => BusinessCategory::Restaurant,
                'name' => 'Restaurants, Cafés & Fast Food',
                'short' => 'Restaurants',
                'seo_title' => 'Restaurant POS Pakistan: Tables, KOT, QR & Split Bills',
                'summary' => 'Tables and waiters, kitchen tickets by station, table QR ordering and bookings, split bills and tips — or counter-only with token numbers for fast food and stalls.',
                'icon' => 'fork',
                'eyebrow' => 'Restaurants, cafés, fast food & dhabas',
                'title' => 'Every table, every ticket, every bill',
                'lead' => 'See which tables are taken, send each order to the right station, and bill it the way the table wants to pay. Serving only at the counter? Switch dine-in off and work with token numbers.',
                'description' => 'Restaurant and café POS software for Pakistan: tables and waiters, KOT by station, a kitchen display, table QR ordering, bookings, split bills, tips and delivery riders.',
                'items' => [
                    ['squares', 'Tables & floor', 'Which tables are free, what each order comes to and who is serving it; move an order to another table.'],
                    ['map', 'Floor plan', 'Place your tables where they really stand, and Food Orders shows the floor with which tables are taken.'],
                    ['clipboard', 'Counter mode', 'Burger counters, juice corners and stalls work without tables, with a token number per order.'],
                    ['fire', 'Tickets by station', 'Grill, tandoor, drinks: each station gets its own part of the ticket, on paper or the kitchen screen.'],
                    ['check', 'Voids with a reason', 'Anything taken off after the kitchen had it is kept with the reason.'],
                    ['users', 'Split the bill', 'Equally, by item or by whole pieces, each share paid its own way.'],
                    ['banknotes', 'Tips to the waiter', 'Tips go to whoever took the order, paid on their payslip through payroll.'],
                    ['calendar', 'Table bookings', 'Bookings that never clash on a table, a WhatsApp reminder, and seating that opens the order.'],
                    ['qr', 'Order from the table', 'A QR code on each table: guests order from their phone while you have the table open, and you approve it.'],
                    ['truck', 'Delivery & riders', 'Delivery orders go out with your own rider; the cash they bring back is counted once.'],
                    ['link', 'Delivery-app orders', 'Orders from a delivery app that connects to us arrive in the kitchen to accept, at the app’s prices.'],
                ],
                'spotlights' => [
                    ['Guests order, your staff stay in charge', 'The table QR takes orders only while staff have the table open, and each guest order waits for approval before it reaches the kitchen — unless you switch approval off.'],
                ],
                'pair' => ['A bakery counter, or catering too?', 'Sign up as a restaurant and tick “Bakery” or “Catering”: production and cake orders, or event quotes, run in the same business as your tables.'],
                'related' => ['pos', 'online-store', 'payroll'],
            ],
            'home-kitchens' => [
                'group' => 'food-restaurants',
                'category' => BusinessCategory::HomeKitchen,
                'name' => 'Home & Delivery Kitchens',
                'short' => 'Home kitchens',
                'seo_title' => 'Home Kitchen & Cloud Kitchen Software Pakistan',
                'summary' => 'Orders by phone and WhatsApp, a kitchen ticket for each, an order page we host, delivery-app orders, recipe costing and your own riders for home and cloud kitchens.',
                'icon' => 'home',
                'eyebrow' => 'Home kitchens & delivery kitchens',
                'title' => 'Orders in, food out, cash counted',
                'lead' => 'Take an order with the customer’s address, send it to the kitchen, bill it and give it to a rider — then count the cash they bring back.',
                'description' => 'Software for home kitchens and cloud kitchens in Pakistan: delivery and takeaway orders, kitchen tickets, a hosted order page, delivery-app orders, recipe food cost and rider cash.',
                'items' => [
                    ['truck', 'Delivery orders', 'Name, phone and address on the order, and a delivery charge if you add one.'],
                    ['fire', 'Kitchen tickets', 'Each order on a ticket, printed or on the kitchen screen of any tablet.'],
                    ['chart', 'Food cost per dish', 'Your recipes take the ingredients off stock when the order is billed.'],
                    ['banknotes', 'Rider cash', 'What each rider still has, handed in and counted once.'],
                    ['calendar', 'Tiffin plans', 'Regular customers’ daily or weekly tiffin, billed per delivery once each period ends, or at a fixed price up front.'],
                    ['globe', 'Your own order page', 'On plans with the online store connection, a menu page we host takes delivery and pickup orders.'],
                    ['link', 'Delivery-app orders', 'Orders from a delivery app that connects to us go to your kitchen to accept within the minutes you set.'],
                ],
                'spotlights' => [
                    ['No website? Share ours', 'Switch on the order page and share its link on WhatsApp or Instagram. Orders arrive in HisabOKitab and staff accept them into the kitchen. Customers pay cash on delivery or at pickup for now.'],
                ],
                'related' => ['online-store', 'pos', 'udhaar'],
            ],
            'bakeries-sweets' => [
                'group' => 'food-restaurants',
                'category' => BusinessCategory::Bakery,
                'name' => 'Bakeries & Sweet Shops',
                'short' => 'Bakeries',
                'seo_title' => 'Bakery POS Software Pakistan: Production & Cake Orders',
                'summary' => 'Production from your recipes into dated stock, mithai by weight, cake orders with an advance, deliveries and soonest-expiry first at the counter.',
                'icon' => 'cake',
                'eyebrow' => 'Bakeries, sweet shops & mithai',
                'title' => 'What you bake, what you sell, what’s booked',
                'lead' => 'Record what you made today from its recipe, sell it by the piece or by the kilo with the oldest first, and keep every cake order with its advance and pickup time.',
                'description' => 'Bakery and sweet shop software for Pakistan: production from recipes into stock with expiry dates, mithai by weight, cake orders with an advance, deliveries and real cost per piece.',
                'items' => [
                    ['layers', 'Production', 'Made 40 cakes? Their ingredients come off stock and the cakes go in at what they cost, with their own expiry date.'],
                    ['clock', 'Soonest expiry first', 'The oldest batch sells first and expired stock can’t be sold.'],
                    ['tag', 'By weight', 'Mithai and nimko by the kilo, to the gram.'],
                    ['cake', 'Cake orders', 'Size, flavour, the message on the cake, pickup time and the advance taken.'],
                    ['calendar', 'Standing orders', 'A café’s daily bread or a shop’s weekly order, delivered on its days and billed for the period.'],
                    ['calculator', 'Real cost per piece', 'Each batch goes into stock at what its ingredients cost, so profit on every piece is the real one.'],
                    ['truck', 'Deliveries', 'Cakes and sweets go out with your own rider, and the cash is counted when they’re back.'],
                ],
                'spotlights' => [
                    ['Undo a wrong batch', 'Entered the wrong production run? Undo it from Production while none of it has been sold, and the ingredients go back to stock.'],
                ],
                'pair' => ['A café or restaurant too?', 'Sign up as a bakery and tick “Restaurant”: tables and kitchen tickets join production and cake orders.'],
                'related' => ['pos', 'stock', 'udhaar'],
            ],
            'catering-events' => [
                'group' => 'food-restaurants',
                'category' => BusinessCategory::Catering,
                'name' => 'Catering & Events',
                'short' => 'Caterers',
                'seo_title' => 'Catering Management Software Pakistan: Quotes & Events',
                'summary' => 'Quotes with menu options per head, a deposit to confirm, an event calendar and one bill on the final headcount, with the rest on instalments.',
                'icon' => 'cloche',
                'eyebrow' => 'Caterers & event kitchens',
                'title' => 'Quote per head, bill on the real headcount',
                'lead' => 'Send a quote with two or three menus, confirm the one they pick with a deposit and a guaranteed headcount, and bill once after the event for the guests actually served.',
                'description' => 'Catering software for Pakistan: event enquiries, quotes with menu options per head and fixed extras, deposits, an event calendar, prep lists from your recipes and one bill on the final headcount.',
                'items' => [
                    ['receipt', 'Quotes with options', 'Menu A and Menu B, each with its price per head and extras like a tent or crockery, as a PDF or a WhatsApp message.'],
                    ['banknotes', 'Deposit to confirm', 'Held for the customer and taken off the bill; kept if they cancel too close to the date.'],
                    ['users', 'Guaranteed headcount', 'The bill is for the guests served, never fewer than they guaranteed.'],
                    ['calendar', 'Event calendar', 'Every event month by month, with its date, venue and guests.'],
                    ['layers', 'Prep list', 'What your recipes need for the headcount, before the day.'],
                    ['users', 'Crew & event sheet', 'Staff, equipment and timings for each event, printed on one event sheet for the team.'],
                    ['clock', 'Instalments', 'The balance in monthly instalments, followed up like any other dues.'],
                    ['shield', 'Late cancellations', 'Cancelled within the days you set (7 to start with), the deposit is kept; earlier, it stays the customer’s.'],
                ],
                'spotlights' => [
                    ['One bill, after the event', 'Nothing is billed until the event is over. The deposits come off first; the rest is paid, put on instalments or left on the customer’s account.'],
                ],
                'pair' => ['A restaurant too?', 'Sign up as a caterer and tick “Restaurant”: tables and kitchen tickets join your events.'],
                'related' => ['pos', 'udhaar', 'payroll'],
            ],
            'manufacturers' => [
                'group' => 'companies-agencies',
                'category' => BusinessCategory::Manufacturer,
                'name' => 'Manufacturers & Factories',
                'short' => 'Manufacturers',
                'seo_title' => 'Manufacturing Software Pakistan: Production & Costing',
                'summary' => 'Production from a bill of materials that stops when materials are short, work orders and job work, labour and overhead per unit, rejects with reasons, cost sheets and dealer orders.',
                'icon' => 'cog',
                'eyebrow' => 'Manufacturers, factories & workshops',
                'title' => 'What it took to make, and what it cost',
                'lead' => 'Record a production run and its materials come off stock, the finished goods go in at what they really cost — materials, labour and overhead — and a run you don’t have the materials for is stopped before it’s saved.',
                'description' => 'Manufacturing software for Pakistan: bill of materials, production runs and work orders, job work, labour and overhead costing, rejects with reasons, cost sheets, dealer orders and sales tax invoices.',
                'items' => [
                    ['layers', 'Bill of materials', 'What one unit takes: kilos of steel, litres of paint, a carton. A run of 200 takes 200 times that.'],
                    ['shield', 'No run without the materials', 'If your stock is short of any material, the run is refused and the shortfall listed, so stock never goes below zero.'],
                    ['clipboard', 'Work orders', 'Issue an order’s materials and they’re held as work in progress, then finish it in parts as batches come off the line.'],
                    ['layers', 'Parts made here too', 'An almirah of doors, doors of steel: plan 20 and see every part and material it takes, up to 10 levels down, less what’s in stock or coming, with the work orders for the parts made in one click.'],
                    ['calendar', 'Production schedule', 'Start and finish dates and a priority on each work order, a calendar of the month, and marks on the ones running late or short of materials. You set the dates; nothing is scheduled by itself.'],
                    ['arrows', 'Job work', 'Send materials to an outside job worker on a work order; the finished goods come back carrying their charge, which you owe them like a purchase.'],
                    ['calculator', 'Labour & overhead per unit', 'Add a fixed labour and overhead cost per unit, so the finished goods carry their full cost.'],
                    ['trash', 'Rejects with reasons', 'Made 200, 6 rejected? Note why each one failed; the good 194 go into stock carrying the cost of all 200.'],
                    ['layers', 'By-products', 'Record what a run gives besides the main product: it goes into stock, and its value comes off the main product’s cost.'],
                    ['chart', 'Cost sheet & materials used', 'Each run’s materials, labour and overhead and cost per good unit, and every material used over a period.'],
                    ['truck', 'Dealer orders', 'Book a dealer’s order, deliver it from stock and bill it, with cheques tracked until they clear.'],
                    ['bell', 'Enquiries', 'A dealer or buyer asks for prices: note who follows up and when, and turn their yes into a quotation in one step.'],
                    ['cart', 'Purchase suggestions', 'Materials your open work orders still need, and anything down to its reorder level, less what’s on order, grouped by supplier. On plans that include purchase orders, a supplier’s list becomes an order in one click.'],
                    ['box', 'Warehouse bins & pick lists', 'Name the racks and shelves of a store or a warehouse branch and put stock away into them. A work order or a dealer order shows where to pick each item from.'],
                    ['clipboard', 'Stock counts', 'Count a shelf or the whole store, blind if you like; the differences post as stock adjustments with a reason, at cost.'],
                    ['shield', 'Inspection on arrival', 'Goods for a product with checks wait outside stock until they are inspected: what passes goes in and is owed, what fails goes back and is never owed.'],
                    ['check', 'Checks when made', 'Pass-or-fail and measured checks, answered as a batch goes into stock, alongside rejects with reasons.'],
                    ['chart', 'Defect rates & problem log', 'How much fails by supplier and product, the reasons that keep coming up, and a log of each problem with its cause, the action taken and who sees it through.'],
                    ['cog', 'Work centres & routings', 'Each machine or line with its hours, days and crew, and the steps each product goes through with the minutes they take. Costing stays as it is.'],
                    ['calendar', 'Capacity load', 'Two weeks of planned hours against what each machine can do, with overloads in red and the earliest dates an order fits. You move the dates; nothing is rescheduled for you.'],
                    ['wrench', 'Machine maintenance', 'Tasks every so many days or units made, an email when one is due, breakdowns with the days a machine was down, and spare parts from stock at cost.'],
                ],
                'new' => ['Enquiries', 'Purchase suggestions', 'Warehouse bins & pick lists', 'Stock counts', 'Inspection on arrival', 'Checks when made', 'Defect rates & problem log', 'Work centres & routings', 'Capacity load', 'Machine maintenance'],
                'spotlights' => [
                    ['One rate for labour and overhead', 'The labour and overhead rate is a fixed figure per unit that you set and change. It isn’t worked out from actual wages and bills each month.'],
                    ['Work in progress you can see', 'Every open work order shows the materials it holds and what they cost, whether they’re on your own floor or with a job worker, until the last batch is finished.'],
                ],
                'pair' => ['Import and trade as well?', 'Sign up as a manufacturer and tick “Importer / trading house”: a trader’s contra and the importer’s tools join production.'],
                'related' => ['stock', 'purchase-orders', 'reports'],
            ],
            'importers-trading' => [
                'group' => 'companies-agencies',
                'category' => BusinessCategory::TradingCompany,
                'name' => 'Importers & Trading Houses',
                'short' => 'Importers',
                'seo_title' => 'Import Software Pakistan: Shipments & Landed Cost',
                'summary' => 'Import shipments with landed cost, purchases in foreign currency with exchange gain or loss, contra, cheques and PDC, quotations and sales tax invoices for importers and trading houses.',
                'icon' => 'container',
                'eyebrow' => 'Importers, indenters & trading houses',
                'title' => 'Every shipment costed to the last rupee',
                'lead' => 'Order from abroad in the supplier’s currency, follow the shipment from LC to arrival, spread freight, duty and clearing into the goods it brought — then sell to businesses with quotations and sales tax invoices.',
                'description' => 'Software for importers and trading houses in Pakistan: import shipments, landed cost, foreign-currency purchases with exchange gain or loss, contra, cheques and PDC, quotations and sales tax invoices.',
                'items' => [
                    ['container', 'Import shipments', 'Each shipment with its LC number, bill of lading and arrival date, linked to its purchase order and the goods received from it.'],
                    ['calculator', 'Landed cost', 'Freight, duty and clearing paid for a shipment are spread over its batches by value or quantity, so every piece carries its full cost.'],
                    ['globe', 'Foreign-currency purchases', 'Purchase orders in USD, EUR, GBP, AED, CNY or SAR. Each payment records the amount and that day’s rate, and the exchange gain or loss is booked for you.'],
                    ['arrows', 'Contra', 'A party you buy from and sell to? Set one balance against the other.'],
                    ['banknotes', 'Cheques & PDC', 'Cheques received and given, tracked until they clear or bounce.'],
                    ['return', 'Purchase returns', 'Send damaged or wrong stock back to the supplier against what you owe.'],
                    ['gift', 'Bonus stock', 'Free units from a supplier go into stock at no cost.'],
                    ['truck', 'Bilty & transporter', 'The transporter, bilty number, vehicle and packages for goods sent by road, recorded on the bill and printed on the invoice.'],
                    ['receipt', 'Proforma invoices', 'A proforma invoice for an advance or an LC, turned into the real invoice when the goods go.'],
                    ['box', 'Warehouse bins & pick lists', 'Name the racks and shelves of a store or a warehouse branch and put stock away into them. An order shows where to pick each item from.'],
                    ['clipboard', 'Stock counts', 'Count a shelf or the whole store, blind if you like; the differences post as stock adjustments with a reason, at cost.'],
                    ['truck', 'Reorder levels per branch', 'With stock kept per branch, set how low each branch may go and what to top it up to, and see what Main should send.'],
                    ['shield', 'Inspection on arrival', 'Goods for a product with checks wait outside stock until they are inspected: what passes goes in and is owed, what fails goes back and is never owed.'],
                    ['chart', 'Defect rates & problem log', 'How much fails by supplier and product, the reasons that keep coming up, and a log of each problem with its cause, the action taken and who sees it through.'],
                ],
                'new' => ['Warehouse bins & pick lists', 'Stock counts', 'Reorder levels per branch', 'Inspection on arrival', 'Defect rates & problem log'],
                'spotlights' => [
                    ['A late charge still lands right', 'A clearing bill that arrives after some of the shipment has sold still counts: the unsold share goes into the batches, and the sold share goes into your costs.'],
                    ['What you still do by hand', 'Exchange rates are typed in by you on each order and payment; they’re never fetched automatically. Returning imported stock to a supplier is in rupees, at its landed cost. Shipments and landed cost come with plans that include purchase orders.'],
                ],
                'pair' => ['Make things too?', 'Sign up as an importer and tick “Manufacturer / factory”: production from a bill of materials joins your trading tools.'],
                'related' => ['purchase-orders', 'udhaar', 'stock'],
            ],
            'agencies' => [
                'group' => 'companies-agencies',
                'category' => BusinessCategory::Agency,
                'name' => 'Agencies & Software Houses',
                'short' => 'Agencies',
                'seo_title' => 'Agency & Software House Billing Software Pakistan',
                'summary' => 'Quotations that become projects, milestone billing, retainers that bill themselves, timesheets and project profit, bills in dollars, and tax withheld by clients for agencies.',
                'icon' => 'code',
                'eyebrow' => 'Ad, design & digital agencies, software houses',
                'title' => 'Quote the work, bill it as it’s delivered',
                'lead' => 'Turn an accepted quotation into a project, bill each milestone when it’s reached, let monthly retainers invoice themselves, log the hours your team puts in — and see what every project really made.',
                'description' => 'Billing software for agencies and software houses in Pakistan: quotations, milestone invoices, monthly retainers, timesheets, project profit, foreign-currency bills and tax withheld by clients.',
                'items' => [
                    ['clipboard', 'Projects & milestones', 'A project’s milestones, each billed as its own invoice when it’s reached, with what’s billed and still owed.'],
                    ['calendar', 'Monthly retainers', 'A fixed monthly fee invoices itself on its day each month. Set the hours it includes and see what’s used, what’s left and what went over.'],
                    ['receipt', 'Quote to project', 'Accept a quotation as a project and each of its lines becomes a milestone.'],
                    ['check', 'Proposals accepted online', 'Send a proposal as a private link; the client reads it and accepts by typing their name, and its priced sections become the project’s milestones.'],
                    ['squares', 'Task board', 'Each project’s tasks on a board, who they’re given to and when they’re due, and a list of everyone’s own.'],
                    ['photo', 'Files & client approval', 'Hand over work as files or links against a milestone. Where a project needs it, the client approves first, and only then can you bill it.'],
                    ['lock', 'Client portal', 'Your clients sign in at your own address to see their projects, the work handed over and their invoices, and approve or ask for changes.'],
                    ['sparkles', 'Service menu', 'Your services and rates, ready to quote and bill.'],
                    ['banknotes', 'Advances', 'Take an advance before work starts and use it against the client’s bill when you invoice.'],
                    ['chat', 'Client notes', 'Briefs, preferences and what was agreed, noted against each client.'],
                    ['clock', 'Timesheets', 'Your team logs hours against a project, one of its milestones or a retainer, each hour costed at that person’s rate.'],
                    ['calculator', 'Hourly billing', 'Set an hourly rate on a project, tick the hours to bill and they go out as one invoice, beside its milestones.'],
                    ['chart', 'Project profit', 'What a project billed, less the hours that went into it and the expenses you put against it.'],
                    ['chart', 'Staff utilisation', 'Each person’s available hours against the hours they logged, billable and not, and the projects and tasks on them.'],
                    ['globe', 'Bills in foreign currency', 'Projects and retainers for clients abroad billed in USD, EUR, GBP, AED, CNY or SAR; payments at the day’s rate book the exchange gain or loss.'],
                    ['bell', 'Enquiries', 'Every lead with who follows it up and when, the ones due today counted on your menu; when they say yes, the quotation is made from it.'],
                ],
                'new' => ['Enquiries'],
                'spotlights' => [
                    ['Nothing over is charged by itself', 'When a retainer goes over its hours, someone on your team approves what to charge once the month ends, and it goes on the next invoice. Unused hours don’t carry over unless you switch that on for the retainer, up to a limit you set.'],
                ],
                'related' => ['udhaar', 'payroll', 'reports'],
            ],
            'local-courier' => [
                'group' => 'courier-logistics',
                'category' => BusinessCategory::LocalCourier,
                'name' => 'Local Courier & Delivery Companies',
                'short' => 'Local courier',
                'seo_title' => 'Local Courier & COD Delivery Software Pakistan',
                'summary' => 'Booking, run sheets, a phone screen for riders, COD deposits and shipper payouts for a courier working its own city, with other cities forwarded to a bigger courier.',
                'icon' => 'map',
                'eyebrow' => 'City couriers & COD delivery',
                'title' => 'Run your riders, your parcels and your shippers’ cash in one place',
                'lead' => 'From the pickup to the payout: which rider has which parcel, why one came back, how much cash is still with riders, and what you owe each shipper today.',
                'description' => 'Software for local courier and COD delivery companies in Pakistan: pickups, CSV booking, barcode labels, run sheets, rider phone screen, COD deposits, shipper payouts and monthly invoices.',
                'items' => [
                    ['clipboard', 'Pickups', 'Note who wants a pickup and when, give it to a rider, and book what they bring back.'],
                    ['box', 'One parcel or five hundred', 'Type in a booking, take a walk-in’s cash at the counter, or upload the shipper’s CSV and fix only the rows with a problem.'],
                    ['printer', 'Barcode labels', 'A label for every parcel with the tracking number, receiver, city and COD amount to collect.'],
                    ['calculator', 'Charges worked out', 'Zone, weight or volumetric weight, extra kilos, fuel and COD fee, from your card or that shipper’s own.'],
                    ['device', 'Rider’s phone screen', 'A rider signs in on their phone and sees only today’s parcels: call, take the photo, type who received it, mark it delivered or say why not.'],
                    ['return', 'Failed & returned', 'A reason for every failed try, another attempt or a return to the shipper, and the return charge if you take one.'],
                    ['arrows', 'Reverse pickups', 'Collect a parcel from a buyer and bring it back to the shipper, booked and tracked like any other parcel.'],
                    ['bell', 'Risky receivers', 'A phone number or address that refused or sent back parcels before is flagged to your staff when a parcel is booked to it.'],
                    ['banknotes', 'Rider deposits', 'Count the cash a rider brings back against what they collected; a shortage goes on their advance.'],
                    ['wallet', 'Shipper payouts', 'COD you hold, less your charges and any tax you keep back, parcel by parcel, as a statement the shipper can check.'],
                    ['receipt', 'Monthly invoices', 'Shippers who pay by the month get one invoice for the month’s parcels instead.'],
                    ['chat', 'WhatsApp tracking & updates', 'Receivers track by sending the number on WhatsApp, and can be told when their parcel is out for delivery or delivered.'],
                    ['link', 'Cities you don’t reach', 'Hand a parcel to Leopards, PostEx, TCS, Trax or M&P through your own account with them, and keep it on your list.'],
                    ['device', 'Shipper login, if you want it', 'Off until you switch it on, on plans that include it. A shipper signs in at your own link to follow its parcels, see what you hold for it, and open payout statements and invoices.'],
                    ['code', 'Booking API, if you want it', 'Also off until you switch it on. A shipper’s website, or an online seller on HisabOKitab, books with you using a key you give them and can turn off.'],
                    ['chart', 'Courier reports', 'Parcels delivered and returned by day, shipper and city, each rider’s delivery rate, cash collected and what you charged.'],
                ],
                'spotlights' => [
                    ['Riders need signal', 'The rider’s screen works online. If the connection drops while they mark a parcel, it tries once more when they’re back; it doesn’t keep a day’s work on the phone.'],
                    ['Tracking is on WhatsApp', 'There’s no public tracking web page, and the shipper login is for looking, not booking. Tracking by message needs your '
                        .'WhatsApp Business number connected, on plans that include it.'],
                ],
                'related' => ['payroll', 'cash-balances', 'reports'],
            ],
            'courier-network' => [
                'group' => 'courier-logistics',
                'category' => BusinessCategory::CourierNetwork,
                'name' => 'Courier Networks & Franchises',
                'short' => 'Courier network',
                'seo_title' => 'Courier Network & Franchise Software Pakistan',
                'summary' => 'Everything a local courier gets, across many branches: bags and trips between cities, each branch’s own cash, franchise accounts, and a login and booking API for your shippers.',
                'icon' => 'building',
                'eyebrow' => 'Couriers with branches & franchises',
                'title' => 'Know which branch has the parcel, and which branch has the cash',
                'lead' => 'Parcels move between your cities in sealed bags, scanned out and scanned in. COD moves from the branch to head office the same way, counted at both ends, and shippers are always paid by head office.',
                'description' => 'Software for multi-branch courier companies in Pakistan: hubs, bags and trips between cities, branch cash, franchise revenue share, a shipper portal and a bulk booking API.',
                'items' => [
                    ['building', 'Branches as hubs', 'Each city belongs to the branch that delivers there. Staff see the parcels of the branches you give them, which can be one, a few, all or none. Working at head office doesn’t show anyone the rest.'],
                    ['layers', 'Bags & trips', 'Scan parcels into a sealed bag and bags onto a trip. The next branch scans them in, and anything that didn’t come is on a missing list the same day.'],
                    ['banknotes', 'Each branch’s cash', 'What riders handed in at a branch stays on that branch until it’s sent, and off its books once head office has counted it. A short count shows who it’s with.'],
                    ['users', 'Franchise accounts', 'A percent of the delivery charge and fuel for booking, a percent or a fixed amount for delivering, worked out on every parcel without its COD fee, with a statement for the franchise owner.'],
                    ['wallet', 'Shippers paid by head office', 'All COD comes to head office first. A franchise never holds a shipper’s money; head office pays it its share afterwards.'],
                    ['device', 'Shipper login', 'A shipper signs in at your own link to follow its parcels, see what you hold for it, and open payout statements and invoices.'],
                    ['code', 'Booking API', 'A shipper’s own website or system can book up to 100 parcels in one go, print labels and follow each one, with a key you can turn off.'],
                    ['link', 'Online sellers on HisabOKitab', 'A seller who uses HisabOKitab can connect to you with that key, and book with you from its own sales as it '
                        .'does with Leopards, PostEx or TCS.'],
                    ['chart', 'Network report', 'Branches and routes side by side: days to deliver, delivered percent, slow and missing parcels, and COD still at the branch.'],
                    ['truck', 'And a local courier’s tools', 'Pickups, rate cards, labels, run sheets, the rider’s phone screen, proof of delivery, payouts, monthly invoices and WhatsApp tracking.'],
                ],
                'spotlights' => [
                    ['How big a network', 'It’s built for a network of several branches carrying up to about ten thousand parcels a day. A national courier with several times that needs its own server: talk to us first.'],
                    ['What it doesn’t do yet', 'The shipper login is for looking, not booking: parcels are booked by your staff, from a file, or through the API. There’s no public tracking web page, and riders need signal.'],
                ],
                'related' => ['multi-branch', 'cash-balances', 'reports'],
            ],
            ...HealthPages::pages(),
        ];
    }

    /**
     * A business-type page with its group's badge and notice filled in when
     * it doesn't set its own.
     */
    public static function find(string $slug): ?array
    {
        $page = self::all()[$slug] ?? null;
        if ($page === null) {
            return null;
        }

        $group = self::groups()[$page['group']];

        return $page + array_filter(['badge' => $group['badge'] ?? null, 'notice' => $group['notice'] ?? null]);
    }

    public static function findGroup(string $slug): ?array
    {
        return self::groups()[$slug] ?? null;
    }

    /** @return array<string, array<string, mixed>> the pages of one group, each through find() */
    public static function pagesIn(string $group): array
    {
        $pages = array_filter(self::all(), fn (array $page) => $page['group'] === $group);

        return array_combine(array_keys($pages), array_map(fn (string $slug) => self::find($slug), array_keys($pages)));
    }

    /**
     * Every page for a trade this one may run together with: a restaurant pairs with
     * both a bakery and a caterer (Food group P2).
     *
     * @return list<string>
     */
    public static function partnersOf(string $slug): array
    {
        $partners = self::find($slug)['category']->combinesWith();

        return array_keys(array_filter(self::all(), fn (array $page) => in_array($page['category'], $partners, true)));
    }

    /** The first page for a trade one business may run together (salon + spa, gym + personal training). */
    public static function partnerOf(string $slug): ?string
    {
        $partners = self::find($slug)['category']->combinesWith();

        foreach (self::all() as $other => $page) {
            if (in_array($page['category'], $partners, true)) {
                return $other;
            }
        }

        return null;
    }

    /** @return array<int, string> group overview slugs, in menu order */
    public static function groupSlugs(): array
    {
        return array_keys(self::groups());
    }

    /** @return array<int, string> business-type page slugs */
    public static function pageSlugs(): array
    {
        return array_keys(self::all());
    }

    /** @return array<int, string> every /industries/{slug}: groups first, then business types */
    public static function slugs(): array
    {
        return [...self::groupSlugs(), ...self::pageSlugs()];
    }

    /**
     * The Industries menu, overview, home cards and footer: each group with
     * its business types, in display order.
     *
     * @return array<int, array{slug: string, url: string, name: string, icon: string, summary: string, badge: ?string,
     *     items: array<int, array{slug: string, url: string, name: string, short: string, icon: string, summary: string}>}>
     */
    public static function menu(): array
    {
        $pages = self::all();
        $menu = [];
        foreach (self::groups() as $groupSlug => $group) {
            $items = [];
            foreach ($pages as $slug => $page) {
                if ($page['group'] === $groupSlug) {
                    $items[] = ['slug' => $slug, 'url' => route('site.industry', $slug), 'name' => $page['name'], 'short' => $page['short'], 'icon' => $page['icon'], 'summary' => $page['summary']];
                }
            }

            $menu[] = [
                'slug' => $groupSlug,
                'url' => route('site.industry', $groupSlug),
                'name' => $group['name'],
                'icon' => $group['icon'],
                'summary' => $group['summary'],
                'badge' => $group['badge'] ?? null,
                'items' => $items,
            ];
        }

        return $menu;
    }
}
