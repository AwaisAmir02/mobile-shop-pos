<?php

// Guide (Roman Urdu): Students. Labels match the screen exactly.

return [
    'title' => 'Students',
    'summary' => 'Kaun parh raha hai, kis class mein, aur un ka khandan. Khandan woh walid/walida hain jo fees dete hain aur paigham lete hain; behan bhai ek hi khandan mein hote hain.',
    'sections' => [
        [
            'id' => 'admit',
            'heading' => 'Dakhla',
            'intro' => 'Admit Student bachay ko us ke khandan ke saath darj karta hai.',
            'items' => [
                [
                    'label' => 'New family',
                    'text' => 'Walid/walida ka naam aur mobile. Pehle se darj mobile ho to bacha usi khandan mein shamil hota hai.',
                ],
                [
                    'label' => 'Brother or sister already here',
                    'text' => 'Khandan ko naam ya mobile se dhoondein.',
                ],
                [
                    'label' => 'Concession %',
                    'text' => 'Un fees par jo ijazat dein, jaise tuition.',
                ],
                [
                    'label' => 'Own amounts for this student',
                    'text' => 'Class ki raqam ki jagah; 0 ka matlab nahin lagegi.',
                ],
                [
                    'label' => 'Put on the family\'s next voucher',
                    'text' => 'Ek dafa ki fees jaise admission.',
                ],
            ],
        ],
        [
            'id' => 'leave',
            'heading' => 'School chhorna',
            'intro' => 'Chhorne wale ka fees ka record rehta hai.',
            'items' => [
                [
                    'label' => 'Left',
                    'text' => 'Aage voucher ya hazri nahin; tasveer mita di jati hai.',
                ],
                [
                    'label' => 'Erase details',
                    'text' => 'Naam, tareekh paidaish aur hazri hamesha ke liye mita deta hai. Bill rehte hain.',
                ],
                [
                    'label' => 'Promote',
                    'text' => 'Ek section ke sab bachon ko doosre mein le jata hai.',
                ],
            ],
        ],
    ],
];
