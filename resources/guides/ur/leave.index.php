<?php

// Guide (Roman Urdu): Staff Leave. Labels match the screen exactly.

return [
    'title' => 'Staff Leave',
    'summary' => 'Aap ki apni chhuttiyon ki qismein, har shakhs ko saal mein kitne din milte hain, aur woh darkhwastein jo haan ya na ki muntazir hain.'
        .' Manzoor chhutti Staff Attendance par nazar aati hai aur us shakhs ki booking nahin hone deti.',
    'sections' => [
        [
            'id' => 'requests',
            'heading' => 'Requests',
            'intro' => 'Login wala staff My Leave se maangta hai; aap kisi ke liye bhi chhutti darj kar sakte hain.',
            'items' => [
                [
                    'label' => 'Record leave',
                    'text' => 'Jis ne zabani maangi us ki chhutti. Yeh bhi baaqi darkhwaston ki tarah Approve ka intezar karti hai.',
                ],
                [
                    'label' => 'Approve',
                    'text' => 'Pehle is saal ke baaqi din dekhta hai. Paid qism ki chhutti daily-wage payslip par kaam ka din ginti hai.',
                ],
                [
                    'label' => 'Reject',
                    'text' => 'Chahein to wajah likhein; woh shakhs My Leave par dekhta hai.',
                ],
                [
                    'label' => 'Call off',
                    'text' => 'Jo chhutti abhi shuru nahin hui use khatam karta hai aur din wapas deta hai.',
                ],
            ],
        ],
        [
            'id' => 'balances',
            'heading' => 'Balances',
            'intro' => 'Is saal (January se December) har shakhs aur har qism ke baaqi din.',
            'items' => [
                [
                    'label' => 'Days this year',
                    'text' => 'Kisi ek shakhs ko is saal mukhtalif din dene ke liye number par tap karein. Khali chhorein to leave type wale din wapas.',
                ],
            ],
        ],
        [
            'id' => 'types',
            'heading' => 'Leave types',
            'intro' => 'Annual, sick, casual: jo bhi aap ki dukaan mein chalti hain.',
            'items' => [
                [
                    'label' => 'Add a leave type',
                    'text' => 'Saal ke din likhein jo sab ko milte hain, ya had na ho to khali chhorein.',
                ],
                [
                    'label' => 'Paid leave (counts as a day worked on a daily wage)',
                    'text' => 'Monthly tankhwah unpaid chhutti par khud nahin katti: katni ho to payslip par deduction lagayein.',
                ],
            ],
        ],
    ],
];
