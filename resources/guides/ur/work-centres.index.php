<?php

// Guide (Roman Urdu): Work Centres. Labels match the screen exactly.

return [
    'title' => 'Work Centres',
    'summary' => 'Aap ki machines aur lines, capacity aur maintenance dono ke liye: har ek kitne ghante chalti hai, kin dinon, kitne log chahiye, aur kab band hai.',
    'sections' => [
        [
            'id' => 'register',
            'heading' => 'Register',
            'items' => [
                [
                    'label' => 'Code',
                    'text' => 'Chhota naam, jaise CNC-1, jo routings aur board par aata hai.',
                ],
                [
                    'label' => 'Hours a day',
                    'text' => 'Kaam ke din kitne ghante chalti hai. Zaroorat se kam log hon to in ghanton ka utna hissa milta hai.',
                ],
                [
                    'label' => 'Days it works',
                    'text' => 'Hafte ke din jab chalti hai. Baqi din band dikhte hain.',
                ],
                [
                    'label' => 'People needed to run it',
                    'text' => 'Pure ghante chalane ke liye kitne log chahiye.',
                ],
                [
                    'label' => 'Who runs it',
                    'text' => 'Staff attendance ke saath, jo log ise chalate hain: har din ki attendance batati hai kitne maujood hain. Aane wale dinon mein sab naam wale gine jate hain.',
                ],
                [
                    'label' => 'People usually on it',
                    'text' => 'Attendance ke baghair, ya koi naam na ho, aam taur par kitne log hote hain. Khali ka matlab utne log jitne chahiye.',
                ],
                [
                    'label' => 'Archive',
                    'text' => 'Register se hata deta hai. Jo centre kisi routing, maintenance schedule ya khule maintenance job mein ho woh archive nahi hota; pehle unhein badlein.',
                ],
            ],
        ],
        [
            'id' => 'shut',
            'heading' => 'Band din',
            'items' => [
                [
                    'label' => 'Shut days',
                    'text' => 'Puri factory ki chhutti, ya koi din jab ek machine kharab ho. Board use band dikhata hai aur wahan kuch plan nahi karta.',
                ],
            ],
        ],
    ],
];
