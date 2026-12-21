<?php

// Guide: Franchises. Labels match the screen exactly.

return [
    'title' => 'Franchises',
    'summary' => 'Branches run by their own owners: their terms, what they earned and what you paid them.',
    'sections' => [
        [
            'id' => 'terms',
            'heading' => 'Terms',
            'items' => [
                [
                    'label' => 'Add Franchise',
                    'text' => 'Choose the branch and enter its owner and terms. Every other branch is your own.',
                ],
                [
                    'label' => 'Booking share %',
                    'text' => 'Their part of the delivery charge and fuel on a parcel they book. The COD fee and sales tax are left out. A returned parcel gives them this part of its return charge.',
                ],
                [
                    'label' => 'Delivery share %',
                    'text' => 'Their part of the same delivery charge and fuel on a parcel they deliver, without the COD fee. You can add a fixed amount per delivery too. A branch that books and delivers gets both.',
                ],
                [
                    'label' => 'COD',
                    'text' => 'A franchise never keeps COD. When its rider hands cash in, it goes straight into one of your accounts, not the branch\'s cash.',
                ],
            ],
        ],
        [
            'id' => 'account',
            'heading' => 'Their account',
            'items' => [
                [
                    'label' => 'Owed to them now',
                    'text' => 'Everything they earned, less what you paid. A share is added when a parcel is delivered, and taken away if you reopen it.',
                ],
                [
                    'label' => 'Pay Franchise',
                    'text' => 'Records what you paid. It leaves your cash and shows in Expenses on that date. If you use the double-entry ledger, their share was already counted there as a cost the day it was earned, so paying only clears what you owe.',
                ],
                [
                    'label' => 'Add Correction',
                    'text' => 'For anything besides parcels, like a lost parcel they cover. The franchise sees what you write.',
                ],
                [
                    'label' => 'Print Statement',
                    'text' => 'A PDF of the dates you chose, with every parcel on it.',
                ],
                [
                    'label' => 'End Franchise',
                    'text' => 'The branch is yours again from tomorrow. What you still owe stays here to be paid.',
                ],
            ],
        ],
    ],
];
