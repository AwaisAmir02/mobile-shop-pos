<?php

// Guide (Roman Urdu): Food Orders. Labels match the screen exactly.

return [
    'title' => 'Food Orders',
    'summary' => 'Aap ki tables aur khule takeaway aur delivery orders, har ek ka token number.',
    'sections' => [
        [
            'id' => 'floor',
            'heading' => 'Tables',
            'intro' => 'Bhari hui table par order number, total aur kis ne liya likha hota hai. Khali table dabayein to wahan order shuru ho jata hai.',
            'items' => [
                [
                    'label' => 'Floor',
                    'text' => 'Jab tables floor plan par rakh di jayein (Food Setup, Arrange floor) to apni jagah par nazar aati hain. Page khud refresh hota hai.',
                ],
                [
                    'label' => 'List',
                    'text' => 'Tables ki saada list.',
                ],
            ],
        ],
        [
            'id' => 'new',
            'heading' => 'Order shuru karna',
            'items' => [
                [
                    'label' => 'New Dine-in',
                    'text' => 'Table chunein aur chahein to kitne log.',
                ],
                [
                    'label' => 'New Takeaway',
                    'text' => 'Counter ke liye: order ko aaj ka agla token number milta hai.',
                ],
                [
                    'label' => 'New Delivery',
                    'text' => 'Bill se pehle order par customer ka phone aur address daalein.',
                ],
                [
                    'label' => 'Taken by',
                    'text' => 'Waiter ya staff. Bill par tip unhi ki hoti hai.',
                ],
            ],
        ],
    ],
];
