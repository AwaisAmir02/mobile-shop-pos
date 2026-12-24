@php
    $user = auth()->user();
    $isSuperAdmin = $user?->is_super_admin;
    // Enquiries' follow-ups due today or earlier: counted once, only for a shop that uses them.
    $enquiriesDue = ! $isSuperAdmin && $user?->shop?->usesTool(\App\Enums\SharedTool::Enquiries) ? \App\Models\Enquiry::query()->dueFor($user)->count() : 0;
    // Its kind of business's own words for things (App\Support\TypeProfile): a school's customers are its families.
    $shop = $user?->shop;
    $term = fn (\App\Enums\ShopTerm $term) => $term->for($shop);
    $uses = fn ($tool) => (bool) $shop?->usesTool($tool);
    // One Enquiries link, under the section each kind of business already works in.
    $enquiryLink = fn (string $group, \App\Enums\BusinessGroup $businessGroup) => ['label' => 'Enquiries', 'route' => 'enquiries.index', 'icon' => 'chat', 'group' => $group, 'permission' => 'customers', 'tool' => \App\Enums\SharedTool::Enquiries, 'businessGroup' => $businessGroup, 'hint' => $term(\App\Enums\ShopTerm::EnquiriesHint), 'badge' => $enquiriesDue, 'badgeKey' => 'data-enquiries-due'];

    $navItems = $isSuperAdmin
        ? [
            ['label' => 'Shops', 'route' => 'admin.dashboard', 'icon' => 'building', 'active' => ['admin.dashboard', 'admin.shops.*']],
            ['label' => 'Plans', 'route' => 'admin.plans', 'icon' => 'banknote', 'active' => ['admin.plans', 'admin.plans.*']],
            ['label' => 'Plan Moves', 'route' => 'admin.plan-moves', 'icon' => 'clipboard', 'active' => ['admin.plan-moves']],
            ['label' => 'Add-ons', 'route' => 'admin.addons', 'icon' => 'sparkles', 'active' => ['admin.addons', 'admin.addons.*']],
            ['label' => 'Payments', 'route' => 'admin.payments', 'icon' => 'wallet', 'active' => ['admin.payments', 'admin.payments.*']],
            ['label' => 'Payment Accounts', 'route' => 'admin.payment-accounts', 'icon' => 'banknote', 'active' => ['admin.payment-accounts']],
            ['label' => 'Support', 'route' => 'admin.support', 'icon' => 'lifebuoy', 'active' => ['admin.support', 'admin.support.*'], 'badge' => \App\Models\SupportTicket::waitingOnAdmin()->count(), 'badgeKey' => 'data-support-waiting'],
            ['label' => 'Website Requests', 'route' => 'admin.website-requests', 'icon' => 'clipboard', 'active' => ['admin.website-requests', 'admin.website-requests.*'], 'badge' => \App\Models\WebsiteRequest::waitingOnAdmin()->count(), 'badgeKey' => 'data-website-requests-waiting'],
            ['label' => 'Integrations', 'route' => 'admin.integrations', 'icon' => 'link', 'active' => ['admin.integrations', 'admin.integrations.*']],
            ['label' => 'Backups', 'route' => 'admin.backups', 'icon' => 'cog', 'active' => ['admin.backups', 'admin.backups.*']],
        ]
        : collect([
            // Order is the order shown. Counter services and Stock In land on their list;
            // each list holds its New button.
            ['label' => 'Dashboard', 'route' => 'dashboard', 'icon' => 'home', 'group' => null, 'permission' => 'dashboard'],
            ['label' => $term(\App\Enums\ShopTerm::Sales), 'route' => 'sales.index', 'icon' => 'cart', 'group' => 'sell', 'permission' => 'sales', 'module' => \App\Enums\TypeModule::Sales],
            ['label' => 'Promotions', 'route' => 'promotions.index', 'icon' => 'sparkles', 'group' => 'sell', 'permission' => 'promotions'],
            ['label' => $term(\App\Enums\ShopTerm::Customers), 'route' => 'customers.index', 'icon' => 'customers', 'group' => 'sell', 'permission' => 'customers'],
            ['label' => $term(\App\Enums\ShopTerm::Udhaar), 'route' => 'udhaar.index', 'icon' => 'udhaar', 'group' => 'sell', 'permission' => 'udhaar'],
            ['label' => 'Orders', 'route' => 'sales-orders.index', 'icon' => 'truck', 'group' => 'sell', 'permission' => 'sales', 'tool' => \App\Enums\WholesaleTool::SalesOrders, 'hint' => 'Booked, loaded, delivered', 'active' => ['sales-orders.*', 'load-sheets.*']],
            // The rep's phone: on top of orders, so it goes when they do.
            ['label' => 'My Route', 'route' => 'my-route.index', 'icon' => 'phone', 'group' => 'sell', 'permission' => 'sales',
                'tool' => $uses(\App\Enums\WholesaleTool::SalesOrders) ? \App\Enums\WholesaleTool::Routes : \App\Enums\WholesaleTool::SalesOrders, 'hint' => 'Book and deliver on the phone'],
            ['label' => 'My Shift', 'route' => 'cash-shifts.index', 'icon' => 'coins', 'group' => 'sell', 'permission' => 'sales',
                'tool' => \App\Enums\RetailTool::CashShifts, 'hint' => 'Float in, count out'],
            ['label' => 'Alterations', 'route' => 'alterations.index', 'icon' => 'pencil', 'group' => 'sell', 'permission' => 'sales',
                'tool' => \App\Enums\RetailTool::Alterations, 'hint' => 'Garments in for altering'],
            ['label' => 'Layaway', 'route' => 'layaways.index', 'icon' => 'clipboard', 'group' => 'sell', 'permission' => 'sales',
                'tool' => \App\Enums\RetailTool::Layaway, 'hint' => 'Put aside against a deposit', 'active' => ['layaways.*']],
            $enquiryLink('sell', \App\Enums\BusinessGroup::Wholesale),
            $enquiryLink('sell', \App\Enums\BusinessGroup::SalonFitness),
            ['label' => 'Routes', 'route' => 'delivery-routes.index', 'icon' => 'customers', 'group' => 'sell', 'permission' => 'customers', 'tool' => \App\Enums\WholesaleTool::Routes],
            ['label' => 'Schemes', 'route' => 'schemes.index', 'icon' => 'sparkles', 'group' => 'sell', 'permission' => 'sales', 'tool' => \App\Enums\WholesaleTool::Schemes],
            ['label' => 'Job Cards', 'route' => 'job-cards.index', 'icon' => 'wrench', 'group' => 'sell', 'permission' => 'sales', 'tool' => \App\Enums\ServiceTradeTool::JobCards, 'hint' => 'Units in for repair', 'active' => ['job-cards.*']],
            ['label' => 'Maintenance Contracts', 'route' => 'amc-contracts.index', 'icon' => 'shield', 'group' => 'sell', 'permission' => 'sales',
                'tool' => \App\Enums\ServiceTradeTool::Contracts, 'hint' => 'AMC: visits paid upfront', 'active' => ['amc-contracts.*']],
            ['label' => $term(\App\Enums\ShopTerm::Appointments), 'route' => 'appointments.index', 'icon' => 'clipboard', 'group' => 'sell', 'permission' => 'sales', 'tool' => \App\Enums\ServiceTradeTool::Appointments, 'hint' => $uses(\App\Enums\ServiceTradeTool::WalkIns) ? 'Bookings and walk-ins' : 'Booked by day and time'],
            ['label' => 'Online Booking', 'route' => 'online-booking.index', 'icon' => 'calendar', 'group' => 'sell', 'permission' => 'sales',
                'tool' => \App\Enums\ServiceTradeTool::OnlineBooking, 'hint' => 'Your booking page and waitlist', 'active' => ['online-booking.*']],
            ['label' => 'Members', 'route' => 'memberships.index', 'icon' => 'customers', 'group' => 'sell', 'permission' => 'customers', 'tool' => \App\Enums\ServiceTradeTool::Memberships],
            ['label' => 'Check-ins', 'route' => 'check-ins.index', 'icon' => 'identification', 'group' => 'sell', 'permission' => 'customers', 'tool' => \App\Enums\ServiceTradeTool::CheckIns, 'active' => ['check-ins.*', 'biometric-devices.*']],
            ['label' => 'Gift Vouchers', 'route' => 'gift-vouchers.index', 'icon' => 'receipt', 'group' => 'sell', 'permission' => 'sales', 'tool' => \App\Enums\ServiceTradeTool::GiftVouchers],
            ['label' => 'Broadcasts', 'route' => 'broadcasts.index', 'icon' => 'megaphone', 'group' => 'sell', 'permission' => 'customers', 'tool' => \App\Enums\ServiceTradeTool::Broadcasts, 'hint' => 'One message to many'],
            $enquiryLink('school', \App\Enums\BusinessGroup::Education),
            ['label' => 'Students', 'route' => 'students.index', 'icon' => 'customers', 'group' => 'school', 'permission' => 'students', 'tool' => \App\Enums\EducationTool::Students, 'hint' => 'Families, classes, admissions', 'active' => ['students.*', 'classes.*', 'families.*']],
            ['label' => 'Attendance', 'route' => 'student-attendance.index', 'icon' => 'clipboard', 'group' => 'school', 'permission' => 'student-attendance', 'tool' => \App\Enums\EducationTool::StudentAttendance, 'hint' => 'Mark a class for the day'],
            ['label' => 'Fee Vouchers', 'route' => 'fee-vouchers.index', 'icon' => 'receipt', 'group' => 'school', 'permission' => ['fee-vouchers', 'fee-setup'], 'tool' => \App\Enums\EducationTool::Fees, 'hint' => 'Issue, collect, defaulters', 'active' => ['fee-vouchers.*', 'fee-setup.*']],
            ['label' => 'Exams', 'route' => 'exams.index', 'icon' => 'chart', 'group' => 'school', 'permission' => 'exams', 'tool' => \App\Enums\EducationTool::Exams, 'hint' => 'Marks, results, report cards', 'active' => ['exams.*']],
            ['label' => 'Semesters', 'route' => 'semesters.index', 'icon' => 'calendar', 'group' => 'school', 'permission' => 'exams', 'tool' => \App\Enums\EducationTool::Semesters,
                'hint' => 'Courses, GPA, transcripts', 'active' => ['semesters.*']],
            ['label' => 'Timetable', 'route' => 'timetable.index', 'icon' => 'calendar', 'group' => 'school', 'permission' => 'timetable', 'tool' => \App\Enums\EducationTool::Timetable, 'hint' => 'The week per section'],
            ['label' => 'Batches', 'route' => 'batches.index', 'icon' => 'layers', 'group' => 'school', 'permission' => 'batches', 'tool' => \App\Enums\EducationTool::Batches, 'hint' => 'Subjects, fees, teacher share'],
            ['label' => 'Transport', 'route' => 'transport.index', 'icon' => 'truck', 'group' => 'school', 'permission' => 'transport', 'tool' => \App\Enums\EducationTool::Transport, 'hint' => 'Routes and riders'],
            ['label' => 'Homework', 'route' => 'homework.index', 'icon' => 'pencil', 'group' => 'school', 'permission' => 'homework', 'tool' => \App\Enums\EducationTool::Homework,
                'hint' => 'The daily diary for parents'],
            ['label' => 'Library', 'route' => 'library.index', 'icon' => 'book', 'group' => 'school', 'permission' => 'library', 'tool' => \App\Enums\EducationTool::Library,
                'hint' => 'Books, issue and return', 'active' => ['library.*']],
            // Teachers clock in on the Services group's staff attendance, as it is; service businesses reach it from Staff.
            ['label' => 'Staff Attendance', 'route' => 'staff-attendance.index', 'icon' => 'briefcase', 'group' => 'school', 'permission' => 'users', 'tool' => \App\Enums\ServiceTradeTool::StaffAttendance, 'businessGroup' => \App\Enums\BusinessGroup::Education],
            // Hospitals & Clinics group.
            ...\App\Support\HealthNav::links(),
            // Courier & Logistics group.
            ['label' => 'Parcels', 'route' => 'parcels.index', 'icon' => 'cube', 'group' => 'courier', 'permission' => 'parcels', 'tool' => \App\Enums\CourierTool::Parcels, 'hint' => 'Book, track and label'],
            ['label' => 'Pickups', 'route' => 'pickups.index', 'icon' => 'clipboard', 'group' => 'courier', 'permission' => 'parcel-dispatch', 'tool' => \App\Enums\CourierTool::Pickups, 'hint' => 'Collect from shippers'],
            ['label' => 'Run Sheets', 'route' => 'run-sheets.index', 'icon' => 'truck', 'group' => 'courier', 'permission' => 'parcel-dispatch', 'tool' => \App\Enums\CourierTool::Riders, 'hint' => 'Parcels out with riders', 'active' => ['run-sheets.*', 'courier-riders.*']],
            ['label' => 'Partner Couriers', 'route' => 'parcel-forwards.index', 'icon' => 'link', 'group' => 'courier', 'permission' => 'parcel-dispatch', 'tool' => \App\Enums\CourierTool::Forwarding, 'hint' => 'Cities you don\'t reach'],
            ['label' => 'Hubs & Bags', 'route' => 'parcel-hubs.index', 'icon' => 'layers', 'group' => 'courier', 'permission' => 'parcel-hubs', 'tool' => \App\Enums\CourierTool::Hubs, 'hint' => 'Parcels between branches', 'active' => ['parcel-hubs.*']],
            ['label' => 'COD Cash', 'route' => 'cod.index', 'icon' => 'banknote', 'group' => 'courier', 'permission' => 'cod-cash', 'tool' => \App\Enums\CourierTool::Cod, 'hint' => 'From riders, to shippers', 'active' => ['cod.*']],
            ['label' => 'Shipper Invoices', 'route' => 'shipper-invoices.index', 'icon' => 'receipt', 'group' => 'courier', 'permission' => 'cod-cash', 'tool' => \App\Enums\CourierTool::ShipperInvoices, 'hint' => 'Bill shippers by the month'],
            ['label' => 'Franchises', 'route' => 'franchises.index', 'icon' => 'briefcase', 'group' => 'courier', 'permission' => 'franchises', 'tool' => \App\Enums\CourierTool::Franchises, 'hint' => 'Branches others run for you', 'active' => ['franchises.*']],
            ['label' => 'Courier Setup', 'route' => 'courier-setup.index', 'icon' => 'cog', 'group' => 'courier', 'permission' => 'parcel-setup', 'tool' => \App\Enums\CourierTool::Parcels, 'hint' => 'Cities, rates and settings'],
            // Food group P1.
            ['label' => 'Food Orders', 'route' => 'food-orders.index', 'icon' => 'clipboard', 'group' => 'food', 'permission' => 'food-orders', 'tool' => \App\Enums\FoodTool::Orders, 'hint' => $uses(\App\Enums\FoodTool::Tables) ? 'Tables, counter and delivery' : 'Counter and delivery', 'active' => ['food-orders.*']],
            ['label' => 'Kitchen', 'route' => 'kitchen.index', 'icon' => 'bolt', 'group' => 'food', 'permission' => 'kitchen', 'tool' => \App\Enums\FoodTool::Kitchen, 'hint' => 'What to cook now'],
            ['label' => 'Riders', 'route' => 'riders.index', 'icon' => 'truck', 'group' => 'food', 'permission' => 'food-orders', 'tool' => \App\Enums\FoodTool::Riders, 'hint' => 'Deliveries and the cash back'],
            ['label' => 'Reservations', 'route' => 'reservations.index', 'icon' => 'calendar', 'group' => 'food', 'permission' => 'food-orders', 'tool' => \App\Enums\FoodTool::Reservations, 'hint' => 'Table bookings'],
            ['label' => 'Platform Orders', 'route' => 'platform-orders.index', 'icon' => 'link', 'group' => 'food', 'permission' => 'food-orders', 'tool' => \App\Enums\FoodTool::Platforms, 'hint' => 'Delivery apps into the kitchen'],
            ['label' => 'Catering', 'route' => 'catering.index', 'icon' => 'briefcase', 'group' => 'food', 'permission' => 'catering', 'tool' => \App\Enums\FoodTool::Catering, 'hint' => 'Events, quotes, per head', 'active' => ['catering.*']],
            ['label' => \App\Actions\MealPlans::title($shop), 'route' => 'meal-plans.index', 'icon' => 'calendar', 'group' => 'food', 'permission' => 'food-orders',
                'tool' => \App\Enums\FoodTool::MealPlans, 'hint' => 'The same delivery on set days, billed each period'],
            ['label' => 'Cake Orders', 'route' => 'cake-orders.index', 'icon' => 'calendar', 'group' => 'food', 'permission' => 'food-orders', 'tool' => \App\Enums\FoodTool::CakeOrders, 'hint' => 'Booked ahead, with the advance'],
            ['label' => 'Menu', 'route' => 'menu.index', 'icon' => 'layers', 'group' => 'food', 'permission' => 'menu', 'tool' => \App\Enums\FoodTool::Menu, 'hint' => 'Items, add-ons, deals, recipes'],
            ['label' => 'Production', 'route' => 'production.index', 'icon' => 'cube', 'group' => 'food', 'permission' => 'production', 'tool' => \App\Enums\FoodTool::Production, 'hint' => 'Made in-house, into stock'],
            ['label' => 'Food Reports', 'route' => 'food-reports.index', 'icon' => 'chart', 'group' => 'food', 'permission' => 'reports', 'tool' => \App\Enums\FoodTool::Orders, 'hint' => 'Items, food cost, tax, tips'],
            ['label' => 'Food Setup', 'route' => 'food-setup.index', 'icon' => 'cog', 'group' => 'food', 'permission' => 'settings', 'tool' => \App\Enums\FoodTool::Orders, 'hint' => $uses(\App\Enums\FoodTool::Tables) ? 'Tax, service charge, tables' : 'Tax, service charge'],
            ['label' => 'Staff Attendance', 'route' => 'staff-attendance.index', 'icon' => 'briefcase', 'group' => 'food', 'permission' => 'users', 'tool' => \App\Enums\ServiceTradeTool::StaffAttendance, 'businessGroup' => \App\Enums\BusinessGroup::Food],
            // Company group P1: a factory, importer or agency; production is the bakery's screen, staff attendance the Services group's.
            $enquiryLink('company', \App\Enums\BusinessGroup::Company),
            ['label' => 'Quotations', 'route' => 'quotations.index', 'icon' => 'clipboard', 'group' => 'company', 'permission' => 'sales', 'tool' => \App\Enums\CompanyTool::Quotations, 'hint' => 'Quotes and proforma invoices'],
            ['label' => 'Proposals', 'route' => 'proposals.index', 'icon' => 'clipboard', 'group' => 'company', 'permission' => 'sales', 'tool' => \App\Enums\CompanyTool::Proposals, 'hint' => 'Accepted by the client online'],
            ['label' => 'Projects', 'route' => 'projects.index', 'icon' => 'briefcase', 'group' => 'company', 'permission' => ['projects', 'sales'], 'tool' => \App\Enums\CompanyTool::Projects, 'hint' => 'Billed by milestone', 'active' => ['projects.*']],
            // On top of projects, so it goes when they do.
            ['label' => 'Tasks', 'route' => 'tasks.index', 'icon' => 'clipboard', 'group' => 'company', 'permission' => ['projects', 'sales'], 'tool' => $uses(\App\Enums\CompanyTool::Projects) ? \App\Enums\CompanyTool::Tasks : \App\Enums\CompanyTool::Projects, 'hint' => 'Who does what, by when'],
            ['label' => 'Timesheets', 'route' => 'timesheets.index', 'icon' => 'briefcase', 'group' => 'company', 'permission' => ['projects', 'sales'], 'tool' => \App\Enums\CompanyTool::Projects, 'hint' => 'Hours on projects'],
            ['label' => 'Staff', 'route' => 'staff.index', 'icon' => 'users', 'group' => 'company', 'permission' => 'users', 'tool' => \App\Enums\CompanyTool::Projects, 'hint' => 'Who works on projects'],
            ['label' => 'Retainers', 'route' => 'retainers.index', 'icon' => 'clipboard', 'group' => 'company', 'permission' => 'sales', 'tool' => \App\Enums\CompanyTool::Retainers, 'hint' => 'Monthly bills, made for you'],
            ['label' => 'Production', 'route' => 'production.index', 'icon' => 'cube', 'group' => 'company', 'permission' => 'production', 'tool' => \App\Enums\CompanyTool::Manufacturing, 'hint' => 'Made from materials, into stock'],
            ['label' => 'Work Orders', 'route' => 'work-orders.index', 'icon' => 'clipboard', 'group' => 'company', 'permission' => 'production', 'tool' => \App\Enums\CompanyTool::Manufacturing, 'hint' => 'Over days, in-house or job work', 'active' => ['work-orders.*']],
            ['label' => 'Warehouse', 'route' => 'warehouse.index', 'icon' => 'cube', 'group' => 'company', 'permission' => 'warehouse', 'tool' => \App\Enums\CompanyTool::Warehouse, 'hint' => 'Bins, counts & pick lists', 'active' => ['warehouse.*']],
            ['label' => 'Quality', 'route' => 'quality.index', 'icon' => 'shield', 'group' => 'company', 'permission' => 'quality', 'tool' => \App\Enums\CompanyTool::Quality, 'hint' => 'Inspections & problems', 'active' => ['quality.*']],
            ['label' => 'Capacity', 'route' => 'capacity.index', 'icon' => 'chart', 'group' => 'company', 'permission' => 'production', 'tool' => \App\Enums\CompanyTool::Capacity, 'hint' => 'Machines, routings & load', 'active' => ['capacity.*', 'work-centres.*']],
            // The machine register is Capacity's when that is on, else Maintenance's.
            ['label' => 'Maintenance', 'route' => 'maintenance.index', 'icon' => 'wrench', 'group' => 'company', 'permission' => 'production', 'tool' => \App\Enums\CompanyTool::Maintenance, 'hint' => 'Schedules, breakdowns & parts', 'active' => $shop !== null && \App\Actions\CapacityLoad::enabled($shop) ? ['maintenance.*'] : ['maintenance.*', 'work-centres.*']],
            ['label' => 'Staff Attendance', 'route' => 'staff-attendance.index', 'icon' => 'briefcase', 'group' => 'company', 'permission' => 'users', 'tool' => \App\Enums\ServiceTradeTool::StaffAttendance, 'businessGroup' => \App\Enums\BusinessGroup::Company],
            ['label' => 'Repairs', 'route' => 'repairs.history', 'icon' => 'wrench', 'group' => 'sell', 'permission' => 'repairs'],
            ['label' => 'Services', 'route' => 'services.history', 'icon' => 'sparkles', 'group' => 'sell', 'permission' => 'services'],
            ['label' => $term(\App\Enums\ShopTerm::ServiceMenu), 'route' => 'service-menu.index', 'icon' => 'sparkles', 'group' => 'stock', 'permission' => 'products', 'tool' => \App\Enums\ServiceTradeTool::ServiceMenu, 'hint' => $uses(\App\Enums\ServiceTradeTool::Memberships) ? 'Services, memberships, packages' : 'What you do, and its price'],
            ['label' => $term(\App\Enums\ShopTerm::Products), 'route' => 'products.index', 'icon' => 'cube', 'group' => 'stock', 'permission' => 'products', 'module' => \App\Enums\TypeModule::Stock],
            // Two ways stock comes in, named for what each one is: Stock In records goods that have
            // arrived; Purchase Orders is ordering first and receiving against the order (which then
            // writes the Stock In entries itself). 'hint' is a caption shown under the label.
            ['label' => 'Stock In', 'route' => 'stock-ins.history', 'icon' => 'stock-in', 'group' => 'stock', 'permission' => 'stock-ins', 'hint' => 'Goods that have arrived'],
            ['label' => 'Used Phone Buyback', 'route' => 'buybacks.index', 'icon' => 'phone', 'group' => 'stock', 'permission' => 'buybacks', 'hint' => 'Phones bought from customers'],
            // What to buy next (SharedTool::PurchaseSuggestions): wholesale, bakery, caterer, manufacturer.
            ['label' => 'Purchase Suggestions', 'route' => 'purchase-suggestions.index', 'icon' => 'cart', 'group' => 'stock', 'permission' => ['stock-ins', 'purchase-orders'], 'tool' => \App\Enums\SharedTool::PurchaseSuggestions, 'hint' => 'What to buy next, and from whom'],
            ['label' => 'Purchase Orders', 'route' => 'purchase-orders.index', 'icon' => 'clipboard', 'group' => 'stock', 'permission' => ['purchase-orders', 'receive-goods', 'vendor-invoices', 'vendor-invoices-approve'], 'hint' => 'Order first, receive later'],
            // An importer's shipments (Company group P2): only with purchase orders, which they're made from.
            ['label' => $term(\App\Enums\ShopTerm::ImportShipments), 'route' => 'import-shipments.index', 'icon' => 'truck', 'group' => 'stock', 'permission' => ['purchase-orders', 'receive-goods'], 'tool' => \App\Enums\CompanyTool::Imports, 'hint' => 'LC, B/L, duty and clearing', 'active' => ['import-shipments.*']],
            ['label' => $term(\App\Enums\ShopTerm::Vendors), 'route' => 'vendors.index', 'icon' => 'vendor', 'group' => 'stock', 'permission' => 'vendors'],
            ['label' => 'Wallet Loads', 'route' => 'wallet-loads.history', 'icon' => 'wallet', 'group' => 'counter', 'permission' => 'wallet-loads'],
            ['label' => 'NADRA Verification', 'route' => 'nadra-verifications.history', 'icon' => 'identification', 'group' => 'counter', 'permission' => 'nadra-verifications'],
            ['label' => 'SIM Sale', 'route' => 'sim-sales.history', 'icon' => 'sim', 'group' => 'counter', 'permission' => 'sim-sales'],
            ['label' => 'Balance Loads', 'route' => 'balance-loads.history', 'icon' => 'signal', 'group' => 'counter', 'permission' => 'balance-loads'],
            ['label' => 'Bills', 'route' => 'bills.history', 'icon' => 'bolt', 'group' => 'counter', 'permission' => 'bills'],
            ['label' => 'WhatsApp Orders', 'route' => 'whatsapp-orders.index', 'icon' => 'chat', 'group' => 'online', 'permission' => 'whatsapp-orders'],
            ['label' => 'Online Store Orders', 'route' => 'online-orders.index', 'icon' => 'link', 'group' => 'online', 'permission' => 'online-orders'],
            ['label' => 'Shipments', 'route' => 'shipments.index', 'icon' => 'truck', 'group' => 'online', 'permission' => 'sales'],
            ['label' => 'Daraz', 'route' => 'daraz.index', 'icon' => 'link', 'group' => 'online', 'permission' => 'sales', 'tool' => \App\Enums\OnlineTool::Marketplace, 'hint' => 'Orders and payouts by file'],
            ['label' => 'Courier Payouts', 'route' => 'courier-settlements.index', 'icon' => 'banknote', 'group' => 'online', 'permission' => 'sales', 'tool' => \App\Enums\OnlineTool::CourierSettlements, 'hint' => 'Cash on delivery paid to you', 'active' => ['courier-settlements.*']],
            ['label' => 'Get a Website', 'route' => 'website-requests.index', 'icon' => 'sparkles', 'group' => 'online', 'permission' => 'settings', 'tool' => \App\Enums\OnlineTool::WebsiteRequests],
            ['label' => 'Customer Messages', 'route' => 'whatsapp-messages.index', 'icon' => 'bell', 'group' => 'online', 'permission' => 'whatsapp-messages'],
            ['label' => 'Marketing', 'route' => 'marketing.posts', 'icon' => 'megaphone', 'group' => 'online', 'permission' => ['marketing', 'marketing-analytics', 'marketing-ads']],
            ['label' => 'Expenses', 'route' => 'expenses.index', 'icon' => 'banknote', 'group' => 'money', 'permission' => 'expenses'],
            ['label' => 'Party Ledger', 'route' => 'party-ledger.index', 'icon' => 'ledger', 'group' => 'money', 'permission' => 'party-ledger'],
            ['label' => 'Cheques', 'route' => 'cheques.index', 'icon' => 'banknote', 'group' => 'money', 'permission' => 'udhaar', 'tool' => \App\Enums\WholesaleTool::Cheques],
            ['label' => 'Cash & Balances', 'route' => 'cash-balances.index', 'icon' => 'coins', 'group' => 'money', 'permission' => 'cash-balances'],
            // Gross Profit, write-offs, expiry and payroll history are cards on the Reports hub.
            ['label' => 'Reports', 'route' => 'reports.index', 'icon' => 'chart', 'group' => 'money', 'permission' => 'reports', 'active' => ['reports.*', 'profit.*']],
            ['label' => 'Payroll', 'route' => 'payroll.employees', 'icon' => 'briefcase', 'group' => 'money', 'permission' => ['payroll', 'payroll-run']],
            ['label' => 'Accounts', 'route' => 'ledger.trial-balance', 'icon' => 'scale', 'group' => 'money', 'permission' => ['ledger-reports']],
            ['label' => 'Team', 'route' => 'users.index', 'icon' => 'users', 'group' => 'manage', 'permission' => 'users'],
            ['label' => 'Staff', 'route' => 'staff.index', 'icon' => 'briefcase', 'group' => 'manage', 'permission' => 'users', 'tool' => \App\Enums\ServiceTradeTool::StaffEarnings, 'hint' => 'Who does the work, commission', 'active' => ['staff.*', 'staff-earnings.*', 'staff-attendance.*']],
            ['label' => 'Branches', 'route' => 'branches.index', 'icon' => 'building', 'group' => 'manage', 'permission' => 'branches'],
            ['label' => 'Settings', 'route' => 'settings.index', 'icon' => 'cog', 'group' => 'manage', 'permission' => ['settings', 'users']],
            ['label' => 'Plan & Usage', 'route' => 'billing.index', 'icon' => 'receipt', 'group' => 'manage', 'owner' => true],
            // Open to every shop user, whatever their role. The link carries the
            // screen they're on (see sidebar-link's captureScreen).
            ['label' => 'Help & Support', 'route' => 'support.index', 'icon' => 'lifebuoy', 'group' => 'manage', 'everyone' => true, 'active' => ['support.*'], 'captureScreen' => true,
                'badge' => $user?->shop_id ? \App\Models\SupportTicket::visibleTo($user)->unreadForShop()->count() : 0, 'badgeKey' => 'data-support-unread'],
        ])->filter(fn ($item) => $user && (($item['everyone'] ?? false) || (($item['owner'] ?? false) ? $user->is_owner : collect((array) $item['permission'])->contains(fn ($p) => $user->hasAccessTo($p)))))
            // Wholesale P2 and Online P1 screens: only for the trades that use them (BusinessCategory::wholesaleTools, onlineTools).
            ->reject(fn ($item) => isset($item['tool']) && ! $user?->shop?->usesTool($item['tool']))
            // Not part of this kind of business, or switched off in Settings › Modules (Shop::showsModule). The
            // counter services, Stock In, Promotions and Vendors are already gone through hasAccessTo.
            ->reject(fn ($item) => isset($item['module']) && ! $user?->shop?->showsModule($item['module']))
            // A link only one kind of business sees, though another uses the same tool.
            ->reject(fn ($item) => isset($item['businessGroup']) && $user?->shop?->business_category?->group() !== $item['businessGroup'])
            // A courier network's shippers are billed by head office only (courier.office).
            ->reject(fn ($item) => $item['route'] === 'shipper-invoices.index' && ! \App\Support\CourierNetwork::atHeadOffice((int) $user?->shop_id))
            ->reject(fn ($item) => $item['route'] === 'services.history' && ! $user?->shop?->services_enabled)
            ->reject(fn ($item) => $item['route'] === 'capacity.index' && ! \App\Actions\CapacityLoad::enabled($user->shop))
            ->reject(fn ($item) => $item['route'] === 'maintenance.index' && ! $uses(\App\Enums\CompanyTool::Manufacturing))
            // Daraz waits to be connected in Settings › Integrations; once it has orders or payouts in it, it stays.
            ->reject(fn ($item) => $item['route'] === 'daraz.index' && ! (\App\Enums\Integration::Daraz->isConnected($user->shop) || \App\Actions\DarazImports::hasHistory($user->shop)))
            ->reject(fn ($item) => $item['route'] === 'ledger.trial-balance' && ! $user?->shop?->ledger_enabled)
            ->reject(fn ($item) => $item['route'] === 'payroll.employees' && ! $user?->shop?->payroll_enabled)
            ->map(fn ($item) => $item['route'] === 'payroll.employees' && ! $user?->hasAccessTo('payroll') ? array_merge($item, ['route' => 'payroll.run']) : $item)
            // Off on the plan: hidden, except that a shop which already has purchase orders keeps
            // a way back to them for anyone who could open them before. This replaces the old
            // "Purchase Orders" link on Stock In History, which existed for that case.
            ->reject(fn ($item) => in_array($item['route'], ['purchase-orders.index', 'import-shipments.index'], true) && ! $user?->shop?->purchase_orders_enabled
                && ! ($user?->hasAccessTo('purchase-orders') && \App\Models\PurchaseOrder::query()->exists()))
            ->reject(fn ($item) => $item['route'] === 'whatsapp-orders.index' && ! $user?->shop?->whatsapp_ordering_enabled)
            ->reject(fn ($item) => $item['route'] === 'online-orders.index' && ! $user?->shop?->online_store_enabled)
            ->reject(fn ($item) => $item['route'] === 'shipments.index' && ! $user?->shop?->tracksParcels())
            ->reject(fn ($item) => $item['route'] === 'whatsapp-messages.index' && ! $user?->shop?->whatsapp_messaging_enabled)
            ->reject(fn ($item) => $item['route'] === 'marketing.posts' && ! ($user?->shop?->usesWhatsApp() || $user?->shop?->social_enabled))
            ->map(fn ($item) => $item['route'] === 'marketing.posts' && $user?->hasAccessTo('marketing-analytics') ? array_merge($item, ['route' => 'marketing.index']) : $item)
            ->map(fn ($item) => $item['route'] === 'marketing.posts' && ! $user?->hasAccessTo('marketing') && $user?->hasAccessTo('marketing-ads') && $user?->shop?->ads_enabled ? array_merge($item, ['route' => 'marketing.ads']) : $item)
            ->reject(fn ($item) => $item['route'] === 'marketing.ads' && ! $user?->shop?->ads_enabled)
            ->reject(fn ($item) => $item['route'] === 'marketing.posts' && ! $user?->hasAccessTo('marketing'))
            ->values()
            ->all();

    $icons = [
        'phone' => 'M10.5 1.5H8.25A2.25 2.25 0 006 3.75v16.5a2.25 2.25 0 002.25 2.25h7.5A2.25 2.25 0 0018 20.25V3.75a2.25 2.25 0 00-2.25-2.25H13.5m-3 0V3h3V1.5m-3 0h3m-3 18.75h3',
        'home' => 'M2.25 12l8.954-8.955c.44-.439 1.152-.439 1.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75',
        'shield' => 'M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z',
        'cube' => 'M21 7.5l-9-5.25L3 7.5m18 0l-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9',
        'cart' => 'M2.25 3h1.386c.51 0 .955.343 1.087.835l.383 1.437M7.5 14.25a3 3 0 00-3 3h15.75m-12.75-3h11.218c1.121-2.3 2.1-4.684 2.924-7.138a60.114 60.114 0 00-16.536-1.84M7.5 14.25L5.106 5.272M6 20.25a.75.75 0 11-1.5 0 .75.75 0 011.5 0zm12.75 0a.75.75 0 11-1.5 0 .75.75 0 011.5 0z',
        'signal' => 'M9.348 14.652a3.75 3.75 0 010-5.304m5.304 0a3.75 3.75 0 010 5.304m-7.425 2.121a6.75 6.75 0 010-9.546m9.546 0a6.75 6.75 0 010 9.546M5.106 18.894c-3.808-3.807-3.808-9.98 0-13.788m13.788 0c3.808 3.807 3.808 9.98 0 13.788M12 12h.008v.008H12V12z',
        'banknote' => 'M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 002.25-2.25V6.75A2.25 2.25 0 0018.75 4.5H5.25A2.25 2.25 0 003 6.75v10.5A2.25 2.25 0 005.25 19.5z',
        'coins' => 'M20.25 6.375c0 2.278-3.694 4.125-8.25 4.125S3.75 8.653 3.75 6.375m16.5 0c0-2.278-3.694-4.125-8.25-4.125S3.75 4.097 3.75 6.375m16.5 0v11.25c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125V6.375m16.5 0v3.75m-16.5-3.75v3.75m16.5 0v3.75C20.25 16.153 16.556 18 12 18s-8.25-1.847-8.25-4.125v-3.75m16.5 0c0 2.278-3.694 4.125-8.25 4.125s-8.25-1.847-8.25-4.125',
        'wallet' => 'M21 12a2.25 2.25 0 00-2.25-2.25H15a1.5 1.5 0 00-1.5 1.5v1.5a1.5 1.5 0 001.5 1.5h3.75A2.25 2.25 0 0021 12zM21 12v4.5a2.25 2.25 0 01-2.25 2.25H5.25A2.25 2.25 0 013 16.5V7.5A2.25 2.25 0 015.25 5.25h11.25A2.25 2.25 0 0118.75 7.5v2.25',
        'chart' => 'M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C6.5 20.496 5.996 21 5.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z',
        'building' => 'M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21',
        'users' => 'M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z',
        'customers' => 'M17.982 18.725A7.488 7.488 0 0012 15.75a7.488 7.488 0 00-5.982 2.975m11.963 0a9 9 0 10-11.963 0m11.963 0A8.966 8.966 0 0112 21a8.966 8.966 0 01-5.982-2.275M15 9.75a3 3 0 11-6 0 3 3 0 016 0z',
        'udhaar' => 'M12 6v12m-3-2.818l.879.659c1.171.879 3.07.879 4.242 0 1.172-.879 1.172-2.303 0-3.182C13.536 12.219 12.768 12 12 12c-.725 0-1.45-.22-2.003-.659-1.106-.879-1.106-2.303 0-3.182.556-.417 1.28-.659 2.003-.659.725 0 1.45.22 2.003.659l.688.516M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
        'stock-in' => 'M3 16.5v2.25A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75V16.5M16.5 12L12 16.5m0 0L7.5 12m4.5 4.5V3',
        'vendor' => 'M8.25 18.75a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 01-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 00-3.213-9.193 2.056 2.056 0 00-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 00-10.026 0 1.106 1.106 0 00-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12',
        'sim' => 'M10.5 1.5H8.25A2.25 2.25 0 006 3.75v16.5a2.25 2.25 0 002.25 2.25h7.5a2.25 2.25 0 002.25-2.25V3.75a2.25 2.25 0 00-2.25-2.25H13.5m-3 0V3h3V1.5m-3 0h3m-6 3h9',
        'bolt' => 'M3.75 13.5l10.5-11.25L12 10.5h8.25L9.75 21.75 12 13.5H3.75z',
        'wrench' => 'M11.42 15.17L17.25 21A2.652 2.652 0 0021 17.25l-5.877-5.877M11.42 15.17l2.496-3.03c.317-.384.74-.626 1.208-.766M11.42 15.17l-4.655 5.653a2.548 2.548 0 11-3.586-3.586l6.837-5.63m5.108-.233c.55-.164 1.163-.188 1.743-.14a4.5 4.5 0 004.486-6.336l-3.276 3.277a3.004 3.004 0 01-2.25-2.25l3.276-3.276a4.5 4.5 0 00-6.336 4.486c.091 1.076-.071 2.264-.904 2.95l-.102.085Z',
        'sparkles' => 'M9.813 15.904L9 18.75l-.813-2.846a4.5 4.5 0 00-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 003.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 003.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 00-3.09 3.09zM18.259 8.715L18 9.75l-.259-1.035a3.375 3.375 0 00-2.455-2.456L14.25 6l1.036-.259a3.375 3.375 0 002.455-2.456L18 2.25l.259 1.035a3.375 3.375 0 002.456 2.456L21.75 6l-1.035.259a3.375 3.375 0 00-2.456 2.456zM16.894 20.567L16.5 21.75l-.394-1.183a2.25 2.25 0 00-1.423-1.423L13.5 18.75l1.183-.394a2.25 2.25 0 001.423-1.423l.394-1.183.394 1.183a2.25 2.25 0 001.423 1.423l1.183.394-1.183.394a2.25 2.25 0 00-1.423 1.423z',
        'identification' => 'M15 9h3.75M15 12h3.75M15 15h3.75M4.5 19.5h15a2.25 2.25 0 002.25-2.25V6.75A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25v10.5A2.25 2.25 0 004.5 19.5zm6-10.125a1.875 1.875 0 11-3.75 0 1.875 1.875 0 013.75 0zm1.294 6.336a6.721 6.721 0 01-3.17.789 6.721 6.721 0 01-3.168-.789 3.376 3.376 0 016.338 0z',
        'cog' => 'M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 011.37.49l1.296 2.247a1.125 1.125 0 01-.26 1.431l-1.003.827c-.293.24-.438.613-.431.992a6.759 6.759 0 010 .255c-.007.378.138.75.43.99l1.005.828c.424.35.534.954.26 1.43l-1.298 2.247a1.125 1.125 0 01-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.57 6.57 0 01-.22.128c-.331.183-.581.495-.644.869l-.213 1.281c-.09.543-.56.94-1.11.94h-2.594c-.55 0-1.019-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 01-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 01-1.369-.49l-1.297-2.247a1.125 1.125 0 01.26-1.431l1.004-.827c.292-.24.437-.613.43-.992a6.932 6.932 0 010-.255c.007-.378-.138-.75-.43-.99l-1.004-.828a1.125 1.125 0 01-.26-1.43l1.297-2.247a1.125 1.125 0 011.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.087.22-.128.332-.183.582-.495.644-.869l.214-1.28z',
        'link' => 'M13.19 8.688a4.5 4.5 0 011.242 7.244l-4.5 4.5a4.5 4.5 0 01-6.364-6.364l1.757-1.757m13.35-.622l1.757-1.757a4.5 4.5 0 00-6.364-6.364l-4.5 4.5a4.5 4.5 0 001.242 7.244',
        'chat' => 'M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H8.25m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H12m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 01-2.555-.337A5.972 5.972 0 015.41 20.97a5.969 5.969 0 01-.474-.065 4.48 4.48 0 00.978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25z',
        'bell' => 'M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0',
        'megaphone' => 'M10.34 15.84c-.688-.06-1.386-.09-2.09-.09H7.5a4.5 4.5 0 110-9h.75c.704 0 1.402-.03 2.09-.09m0 9.18c.253.962.584 1.892.985 2.783.247.55.06 1.21-.463 1.511l-.657.38c-.551.318-1.26.117-1.527-.461a20.845 20.845 0 01-1.44-4.282m3.102.069a18.03 18.03 0 01-.59-4.59c0-1.586.205-3.124.59-4.59m0 9.18a23.848 23.848 0 018.835 2.535M10.34 6.66a23.847 23.847 0 008.835-2.535m0 0A23.74 23.74 0 0018.795 3m.38 1.125a23.91 23.91 0 011.014 5.395m-1.014 8.855c-.118.38-.245.754-.38 1.125m.38-1.125a23.91 23.91 0 001.014-5.395m0-3.46c.495.413.811 1.035.811 1.73 0 .695-.316 1.317-.811 1.73m0-3.46a24.347 24.347 0 010 3.46',
        'ledger' => 'M9 12h6m-6 3.75h6M9 8.25h3M6.75 21h10.5a2.25 2.25 0 002.25-2.25V6.621a2.25 2.25 0 00-.659-1.591l-2.621-2.621A2.25 2.25 0 0014.379 1.5H6.75a2.25 2.25 0 00-2.25 2.25v15A2.25 2.25 0 006.75 21z',
        'receipt' => 'M9 14.25l6-6m4.5-3.493V21.75l-3.75-1.5-3.75 1.5-3.75-1.5-3.75 1.5V4.757c0-1.108.806-2.057 1.907-2.185a48.507 48.507 0 0111.186 0c1.1.128 1.907 1.077 1.907 2.185zM9.75 9h.008v.008H9.75V9zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm4.125 4.5h.008v.008h-.008V13.5zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z',
        'clipboard' => 'M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 002.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 00-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 00.75-.75 2.25 2.25 0 00-.1-.664m-5.8 0A2.251 2.251 0 0113.5 2.25H15c1.012 0 1.867.668 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25zM6.75 12h.008v.008H6.75V12zm0 3h.008v.008H6.75V15zm0 3h.008v.008H6.75V18z',
        'briefcase' => 'M20.25 14.15v4.25c0 1.094-.787 2.036-1.872 2.18-2.087.277-4.216.42-6.378.42s-4.291-.143-6.378-.42c-1.085-.144-1.872-1.086-1.872-2.18v-4.25m16.5 0a2.18 2.18 0 00.75-1.661V8.706c0-1.081-.768-2.015-1.837-2.175a48.114 48.114 0 00-3.413-.387m4.5 8.006c-.194.165-.42.295-.673.38A23.978 23.978 0 0112 15.75c-2.648 0-5.195-.429-7.577-1.22a2.016 2.016 0 01-.673-.38m0 0A2.18 2.18 0 013 12.489V8.706c0-1.081.768-2.015 1.837-2.175a48.111 48.111 0 013.413-.387m7.5 0V5.25A2.25 2.25 0 0013.5 3h-3a2.25 2.25 0 00-2.25 2.25v.894m7.5 0a48.667 48.667 0 00-7.5 0M12 12.75h.008v.008H12v-.008z',
        'scale' => 'M12 3v17.25m0 0c-1.472 0-2.882.265-4.185.75M12 20.25c1.472 0 2.882.265 4.185.75M18.75 4.97A48.416 48.416 0 0012 4.5c-2.291 0-4.545.16-6.75.47m13.5 0c1.01.143 2.01.317 3 .52m-3-.52l2.62 10.726c.122.499-.106 1.028-.589 1.202a5.988 5.988 0 01-2.031.352 5.988 5.988 0 01-2.031-.352c-.483-.174-.711-.703-.59-1.202L18.75 4.971zm-16.5.52c.99-.203 1.99-.377 3-.52m0 0l2.62 10.726c.122.499-.106 1.028-.589 1.202a5.989 5.989 0 01-2.031.352 5.989 5.989 0 01-2.031-.352c-.483-.174-.711-.703-.59-1.202L5.25 4.971z',
        'lifebuoy' => 'M16.712 4.33a9.027 9.027 0 011.652 1.306c.51.51.944 1.064 1.306 1.652M16.712 4.33l-3.448 4.138m3.448-4.138a9.014 9.014 0 00-9.424 0M19.67 7.288l-4.138 3.448m4.138-3.448a9.014 9.014 0 010 9.424m-4.138-5.976a3.736 3.736 0 00-.88-1.388 3.737 3.737 0 00-1.388-.88m2.268 2.268a3.765 3.765 0 010 2.528m-2.268-4.796a3.765 3.765 0 00-2.528 0m4.796 4.796c-.181.506-.475.982-.88 1.388a3.736 3.736 0 01-1.388.88m2.268-2.268l4.138 3.448m0 0a9.027 9.027 0 01-1.306 1.652c-.51.51-1.064.944-1.652 1.306m0 0l-3.448-4.138m3.448 4.138a9.014 9.014 0 01-9.424 0m5.976-4.138a3.765 3.765 0 01-2.528 0m0 0a3.736 3.736 0 01-1.388-.88 3.737 3.737 0 01-.88-1.388m2.268 2.268L7.288 19.67m0 0a9.024 9.024 0 01-1.652-1.306 9.027 9.027 0 01-1.306-1.652m0 0l4.138-3.448M4.33 16.712a9.014 9.014 0 010-9.424m4.138 5.976a3.765 3.765 0 010-2.528m0 0c.181-.506.475-.982.88-1.388a3.736 3.736 0 011.388-.88m-2.268 2.268L4.33 7.288m6.406 1.18L7.288 4.33m0 0a9.024 9.024 0 00-1.652 1.306A9.025 9.025 0 004.33 7.288',
        'search' => 'M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z',
        'calendar' => 'M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5',
        'book' => 'M12 6.042A8.967 8.967 0 006 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 016 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 016-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0018 18a8.967 8.967 0 00-6 2.292m0-14.25v14.25',
        'pencil' => 'M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931zm0 0L19.5 7.125M18 14v4.75A2.25 2.25 0 0115.75 21H5.25A2.25 2.25 0 013 18.75V8.25A2.25 2.25 0 015.25 6H10',
        'layers' => 'M6.429 9.75L2.25 12l4.179 2.25m0-4.5l5.571 3 5.571-3m-11.142 0L2.25 7.5 12 2.25l9.75 5.25-4.179 2.25m0 0L21.75 12l-4.179 2.25m0 0l4.179 2.25L12 21.75 2.25 16.5l4.179-2.25m11.142 0l-5.571 3-5.571-3',
        'truck' => 'M8.25 18.75a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 01-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 00-3.213-9.193 2.056 2.056 0 00-1.58-.86H14.25M16.5 18.75h-2.25m0-11.177v-.958c0-.568-.422-1.048-.987-1.106a48.554 48.554 0 00-10.026 0 1.106 1.106 0 00-.987 1.106v7.635m12-6.677v6.677m0 4.5v-4.5m0 0h-12',
    ];

    $groupLabels = [
        'school' => $term(\App\Enums\ShopTerm::SchoolSection),
        'health' => 'Health',
        'food' => 'Food',
        'company' => 'Company',
        'courier' => 'Courier',
        'sell' => 'Sell',
        'stock' => 'Stock',
        'counter' => 'Counter services',
        'money' => 'Money',
        'online' => 'Online',
    ];

    // Grouping and highlighting are presentation only: every item has already
    // passed the permission and feature filters above, so a group whose items
    // were all filtered out is not rendered.
    // Items may name their own highlight patterns (Reports also covers Gross Profit);
    // the rest highlight on their route's prefix, so a list's form highlights it too.
    $navItems = collect($navItems)->map(fn ($item) => $item + [
        'group' => null,
        'active' => [$item['route'], Str::beforeLast($item['route'], '.').'.*'],
    ]);

    $sections = collect([['key' => 'main', 'label' => null, 'items' => $navItems->whereNull('group')->values()]])
        ->concat(collect($groupLabels)->map(fn ($label, $key) => [
            'key' => $key,
            'label' => $label,
            'items' => $navItems->where('group', $key)->values(),
        ])->values())
        ->filter(fn ($section) => $section['items']->isNotEmpty());

    $pinned = $navItems->where('group', 'manage')->values();
@endphp

<div
    x-show="sidebarOpen"
    x-cloak
    x-on:click="sidebarOpen = false"
    class="fixed inset-0 z-40 bg-scrim/50 lg:hidden"
></div>

<aside
    x-data="{
        query: '',
        labels: @js($navItems->pluck('label')->all()),
        folded: (() => { try { return JSON.parse(localStorage.getItem('hok.sidebar.folded')) || {} } catch (e) { return {} } })(),
        init() {
            // Every page load (wire:navigate included) re-renders the sidebar at the top, so put
            // the menu back where the user left it, then make sure the active link is on screen.
            this.$nextTick(() => {
                const nav = this.$refs.nav;
                try { nav.scrollTop = parseInt(localStorage.getItem('hok.sidebar.scroll'), 10) || 0 } catch (e) {}
                this.revealActive();
            });
        },
        saveScroll() {
            try { localStorage.setItem('hok.sidebar.scroll', String(Math.round(this.$refs.nav.scrollTop))) } catch (e) {}
        },
        revealActive() {
            const nav = this.$refs.nav;
            const link = nav.querySelector('a[aria-current=page]');
            if (! link || link.offsetParent === null) return;
            // Measured by hand rather than scrollIntoView(), which would also scroll the page
            // while the phone drawer sits off-screen.
            const box = nav.getBoundingClientRect();
            const item = link.getBoundingClientRect();
            if (item.top < box.top) nav.scrollTop += item.top - box.top - 12;
            else if (item.bottom > box.bottom) nav.scrollTop += item.bottom - box.bottom + 12;
        },
        toggleGroup(key) {
            this.folded[key] = ! this.folded[key];
            try { localStorage.setItem('hok.sidebar.folded', JSON.stringify(this.folded)) } catch (e) {}
        },
        matches(label) {
            return label.toLowerCase().includes(this.query.trim().toLowerCase());
        },
        get noMatches() {
            return this.query.trim() !== '' && ! this.labels.some((label) => this.matches(label));
        },
        openFirstMatch() {
            [...this.$root.querySelectorAll('a[data-nav-item]')].find((a) => a.offsetParent !== null)?.click();
        },
        jump() {
            if (window.innerWidth < 1024) {
                this.sidebarOpen = true;
            } else if (this.collapsed) {
                this.toggleCollapsed();
            }
            this.$nextTick(() => this.$refs.jump.focus());
        },
    }"
    x-on:keydown.window.ctrl.k.prevent="jump()"
    x-on:keydown.window.meta.k.prevent="jump()"
    class="sb-aside fixed inset-y-0 left-0 z-50 flex w-72 -translate-x-full flex-col bg-sidebar text-sidebar-ink transition-transform duration-200 lg:w-64 lg:translate-x-0"
    :class="sidebarOpen && '!translate-x-0'"
>
    <div class="sb-brand flex h-16 shrink-0 items-center gap-2.5 px-4">
        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-white p-1">
            <x-application-logo class="h-full w-full object-contain" />
        </span>
        <span class="sb-label truncate text-lg font-extrabold tracking-tight text-sidebar-ink-strong">
            {{ Str::before(config('app.name'), 'O') }}<span class="text-accent-500">O</span>{{ Str::after(config('app.name'), 'O') }}
        </span>
    </div>

    <div class="sb-label shrink-0 px-3 pb-2">
        <label class="relative block">
            <span class="sr-only">Jump to a screen</span>
            <svg class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-sidebar-ink-muted" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="{{ $icons['search'] }}" />
            </svg>
            <input
                x-ref="jump"
                x-model="query"
                x-on:keydown.enter.prevent="openFirstMatch()"
                x-on:keydown.escape="query = ''; $el.blur()"
                type="search"
                autocomplete="off"
                placeholder="Jump to…"
                class="block w-full rounded-full border-0 bg-sidebar-ink-strong/10 py-2 pl-8 pr-14 text-sm text-sidebar-ink-strong placeholder:text-sidebar-ink-muted focus:bg-sidebar-ink-strong/15 focus:ring-1 focus:ring-sidebar-focus [&::-webkit-search-cancel-button]:hidden"
            >
            <kbd class="pointer-events-none absolute right-2.5 top-1/2 hidden -translate-y-1/2 rounded-md bg-sidebar-ink-strong/10 px-1.5 py-0.5 font-sans text-[10px] font-semibold text-sidebar-ink-soft lg:block">Ctrl K</kbd>
        </label>
    </div>

    <nav x-ref="nav" x-on:scroll.debounce.100ms="saveScroll()" class="sb-scroll flex-1 space-y-3 overflow-y-auto px-2.5 pb-3 pt-1">
        @foreach ($sections as $section)
            <div x-show="! query || @js($section['items']->pluck('label')->all()).some((label) => matches(label))">
                @if ($section['label'])
                    <button
                        type="button"
                        x-on:click="toggleGroup('{{ $section['key'] }}')"
                        :aria-expanded="(! folded['{{ $section['key'] }}']).toString()"
                        class="sb-label flex w-full items-center justify-between rounded px-2.5 pb-1 text-[11px] font-semibold uppercase tracking-[0.08em] text-sidebar-ink-faint hover:text-sidebar-ink-soft"
                    >
                        {{ $section['label'] }}
                        <svg x-show="! query" class="h-3.5 w-3.5 transition-transform" :class="folded['{{ $section['key'] }}'] && '-rotate-90'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 8.25l-7.5 7.5-7.5-7.5" />
                        </svg>
                    </button>
                    <div class="sb-divider mx-2 mb-2 hidden h-px bg-sidebar-ink-strong/10"></div>
                @endif

                <div class="sb-group-items space-y-0.5" x-show="query || ! folded['{{ $section['key'] }}']">
                    @foreach ($section['items'] as $item)
                        @include('components.layout.sidebar-link', ['item' => $item, 'icons' => $icons])
                    @endforeach
                </div>
            </div>
        @endforeach

        <p x-show="noMatches" x-cloak class="px-2.5 py-2 text-sm text-sidebar-ink-muted">No screen matches “<span x-text="query.trim()"></span>”.</p>
    </nav>

    <div class="shrink-0 space-y-0.5 border-t border-sidebar-ink-strong/10 px-2.5 py-2">
        @foreach ($pinned as $item)
            @include('components.layout.sidebar-link', ['item' => $item, 'icons' => $icons])
        @endforeach

        <div class="flex items-center gap-2 px-2.5 pt-1.5">
            @if ($user?->shop)
                <p class="sb-label min-w-0 flex-1 truncate text-xs font-medium text-sidebar-ink-muted">{{ $user->shop->name }}</p>
            @else
                <span class="sb-label flex-1"></span>
            @endif
            <button
                type="button"
                x-on:click="toggleCollapsed()"
                :title="collapsed ? 'Expand sidebar' : 'Collapse sidebar'"
                :aria-label="collapsed ? 'Expand sidebar' : 'Collapse sidebar'"
                class="sb-collapse hidden h-7 w-7 shrink-0 items-center justify-center rounded-lg text-sidebar-ink-muted hover:bg-sidebar-ink-strong/10 hover:text-sidebar-ink-strong lg:flex"
            >
                <svg class="h-4 w-4 transition-transform" :class="collapsed && 'rotate-180'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M18.75 19.5l-7.5-7.5 7.5-7.5m-6 15L5.25 12l7.5-7.5" />
                </svg>
            </button>
        </div>
    </div>
</aside>
