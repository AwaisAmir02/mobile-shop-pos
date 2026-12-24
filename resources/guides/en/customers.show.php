<?php

// Guide: one customer's page. Labels match the screen exactly.

return [
    'title' => 'Customer page',
    'summary' => 'One customer: what they owe in total, where it comes from, and every sale linked to them.',
    'sections' => [
        [
            'id' => 'figures',
            'heading' => 'The figures at the top',
            'items' => [
                ['label' => 'Total Owed', 'text' => 'Everything they owe: udhaar loans plus unpaid sales and services. The same figure as on the Udhaar list.'],
                ['label' => 'Sales Outstanding', 'text' => 'The unpaid part of their sales.'],
                ['label' => 'Udhaar Loans', 'text' => 'Money given to them or received from them as udhaar, kept apart from sales.'],
                ['label' => 'Total Sales', 'text' => 'Everything they have bought, and in how many sales.'],
            ],
        ],
        [
            'id' => 'below',
            'heading' => 'Further down',
            'items' => [
                ['label' => 'Sales History', 'text' => 'Every sale linked to this customer. Tap one to open its receipt.'],
                ['label' => 'Progress', 'text' => 'Gyms and trainers: record weight, body fat and sizes at each check. The chart shows weight over time and the boxes show the change since the first reading.', 'tool' => 'progress'],
                ['label' => 'Workout Plan', 'text' => 'Write their routine and diet. A new plan keeps the old ones under Show other plans. Send on WhatsApp opens a chat with the plan typed in.', 'tool' => 'progress'],
                ['label' => 'Client Portal', 'text' => 'Agencies: give someone at this client a login. They see their own projects, files and invoices, and approve work or ask for changes. Turn a login off any time.', 'needs' => 'sales'],
                ['label' => 'Courier Terms', 'text' => 'Couriers: how this shipper is billed, their rate card and pickup address. Receivers confirm with a code sends a code to the receiver\'s phone (WhatsApp, or SMS where on). Tick The code is proof enough and riders needn\'t take a photo.', 'tool' => 'parcels'],
                ['label' => 'Open their Udhaar', 'text' => 'Their udhaar page, to add a loan or a repayment, or to take a payment on an unpaid sale.', 'needs' => 'udhaar'],
            ],
        ],
    ],
];
