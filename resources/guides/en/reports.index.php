<?php

// Guide: the Reports hub and the reports it opens. Labels match the screens exactly.
// Each report screen opens this guide at its own section (Guide::SHARED).

return [
    'title' => 'Reports',
    'summary' => 'Every report you can open, grouped the way you look for them. You see only the reports for the kind of business you run and the screens you may open.',
    'sections' => [
        [
            'id' => 'hub',
            'heading' => 'Finding a report',
            'intro' => 'Cards are grouped: Sales & profit, Stock & purchasing, then your trade\'s own reports (online, services, school or food), People and Accounts. Every report has a date range, and most can be exported to PDF or Excel with Export.',
        ],
        [
            'id' => 'sales',
            'heading' => 'Sales report',
            'intro' => 'Sales for any dates, narrowed by customer, cashier, how they paid, category or product, with a total for each day or month.',
            'items' => [
                ['label' => 'Total Outstanding', 'text' => 'What the sales shown still owe today. With no dates or filters it is everything customers owe.'],
                ['label' => 'Returns', 'text' => 'Goods taken back in the period, counted on the day they came back.'],
                ['label' => 'Matching Items', 'text' => 'With a category or product picked: what those lines alone sold for. The other totals are for the whole invoices that have them.'],
                ['label' => 'Group by', 'text' => 'Show a row for each day or each month.'],
            ],
        ],
        [
            'id' => 'purchases',
            'heading' => 'Purchase report',
            'intro' => 'What was bought in the period, by vendor, product or receipt. A receipt is the lines saved together on one Stock In.',
            'items' => [
                ['label' => 'Paid', 'text' => 'What has been paid on this period\'s purchases.'],
                ['label' => 'Owed', 'text' => 'What is still owed on them today, before any debit notes.'],
                ['label' => 'Returned to Vendors', 'text' => 'Goods sent back in the same period, and purchases less those returns.'],
            ],
        ],
        [
            'id' => 'sales-returns',
            'heading' => 'Sales returns',
            'intro' => 'Every return in the period: how its value was settled (cash, store credit, an exchange or off what the customer owed), and whether the goods went back to stock or were written off. Pick Cancelled to see cancelled returns; they are never counted.',
        ],
        [
            'id' => 'stock',
            'heading' => 'Stock in hand',
            'intro' => 'Every product\'s stock today and what it is worth at cost and at selling price, with a total for each category. Pick Low stock or Out of stock to see what to reorder. Stock is the whole shop\'s, not one branch\'s.',
        ],
        [
            'id' => 'stock-movements',
            'heading' => 'Stock movements',
            'intro' => 'Every change to stock: received, sold, returned, written off, made, used in a recipe or adjusted, each on its document\'s own date, with the batch, the cost and who entered it. Pick one product to see its stock at the start and end of the period. Stock from before tracking started can\'t be shown: the report says Not available instead.',
            'items' => [
                ['label' => 'Balance After', 'text' => 'The product\'s stock right after that row was entered.'],
            ],
        ],
        [
            'id' => 'promotions',
            'heading' => 'Promotions',
            'intro' => 'For each promotion used in the period: how many invoices it was on, what those lines sold for, and the discount it gave.',
        ],
        [
            'id' => 'services',
            'heading' => 'Job cards, appointments and client visits',
            'items' => [
                ['label' => 'Job Cards', 'text' => 'Units received in the period: still in the workshop, ready, delivered or cancelled, overdue against the promised date, with parts and labour.'],
                ['label' => 'Appointments', 'text' => 'Bookings and walk-ins by staff member: served, no-shows and cancelled. The no-show rate is out of the appointments that are over.'],
                ['label' => 'Client Visits', 'text' => 'Each client\'s visits in the period (days with a service on their bill, or a check-in), what they spent on services and when they last came.'],
            ],
        ],
        [
            'id' => 'production',
            'heading' => 'Production',
            'intro' => 'What was made in the period, what its ingredients cost, the shortfall the recipes wanted but stock didn\'t hold, and how much has been sold, written off or is still on the shelf.',
        ],
        [
            'id' => 'catering',
            'heading' => 'Catering events',
            'intro' => 'Each event in the period: what it was billed, what its food cost, the profit in all and per head. Events not billed yet show the deposits held for them.',
        ],
        [
            'id' => 'staff-utilisation',
            'heading' => 'Staff utilisation',
            'tool' => 'projects',
            'intro' => 'For each active staff member: the hours they could have worked (working days times the hours a day you choose, from the day they joined), the hours logged on Timesheets, how many were chargeable, what was left idle, the projects they worked on and the tasks open on them. Leave and holidays aren\'t taken off.',
        ],
        [
            'id' => 'courier',
            'heading' => 'Parcel report',
            'intro' => 'Delivered and returned parcels by day, shipper, city or rider, with the COD collected and what you charged. A rider\'s row counts every try, so it shows how many were delivered the first time.',
        ],
        [
            'id' => 'courier-network',
            'heading' => 'Network report',
            'intro' => 'For a courier with branches, seen by head office. By branch: what each booked, delivered and returned, how many days a delivery takes, and what is slow, missing or still holding COD now. By route: the trips between two branches, hours on the road and parcels missing.',
        ],
    ],
];
