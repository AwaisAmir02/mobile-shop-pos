<?php

// Guide (Roman Urdu): Orders. Labels match the screen exactly.

return [
    'title' => 'Orders',
    'summary' => 'Customers ke liye book kiye gaye orders. Delivery tak unka stock rok liya jata hai taake do dafa na bike; delivery par yeh sale ban jate hain.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'List',
            'items' => [
                [
                    'label' => 'Book Order',
                    'text' => 'Customer ka naya order.',
                ],
                [
                    'label' => 'Load Sheets',
                    'text' => 'Booked orders ko din ke chakkar ke liye gaari par lagayein.',
                ],
                [
                    'label' => 'Status',
                    'text' => 'Booked, On a van, Delivered ya Cancelled.',
                ],
            ],
        ],
        [
            'id' => 'phone',
            'heading' => 'My Route, phone par',
            'intro' => 'Order booker aur van salesman apne phone par My Route se kaam karte hain. Is mein sirf woh routes hote hain '
                .'jin ke woh booker hain aur woh gaariyan jo woh le kar jate hain; owner sab dekhta hai. Location darj nahin '
                .'hoti.',
            'items' => [
                ['label' => 'Book orders', 'text' => 'Route ke customers chakkar ki tarteeb mein. Ek par tap karein, items daalein, Book Order dabayein: wahi order '
                    .'jo yahan book hota hai, unke naam se.'],
                ['label' => 'Deliveries', 'text' => 'Unki gaari ke stops. Delivered ke liye photo ya customer ka signature zaroori hai; Not Delivered se order agle'
                    .' din ke liye booked rehta hai. Connection toot jaye to page wapas aane par khud dobara bhejta hai.'],
            ],
        ],
    ],
];
