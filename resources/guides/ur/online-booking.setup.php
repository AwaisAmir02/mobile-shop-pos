<?php

// Guide (Roman Urdu): Booking Page. Labels match the screen exactly.

return [
    'title' => 'Booking Page',
    'summary' => 'Apna booking page on karein aur chunein ke customer kab aur kya book kar sakte hain.',
    'sections' => [
        [
            'id' => 'page',
            'heading' => 'Page',
            'intro' => 'Customer aap ka page khol kar service, din aur time chunte hain, aur naam aur mobile number se book karte hain. Account ki zaroorat nahin.',
            'items' => [
                [
                    'label' => 'New link',
                    'text' => 'Page ka naya address banata hai. Purana kaam karna band kar deta hai, is liye naya dobara share karein.',
                ],
                [
                    'label' => 'Opening hours',
                    'text' => 'Time sirf in ghanton ke andar dikhaye jate hain. Kisi din ko closed karein to us din booking nahin hogi.',
                ],
                [
                    'label' => 'Notice needed (minutes)',
                    'text' => 'Kisi time se kitni der pehle tak woh online book ho sakta hai.',
                ],
                [
                    'label' => 'Hold a freed place for (minutes)',
                    'text' => 'Cancel hone se khali hui jagah waitlist ke us shakhs ke liye kitni der rakhi jaye jise offer hui.',
                ],
            ],
        ],
        [
            'id' => 'services',
            'heading' => 'What can be booked',
            'intro' => 'Sirf tick ki hui services page par dikhti hain.',
            'items' => [
                [
                    'label' => 'Booked as',
                    'text' => 'Ek jagah wali service kisi bhi khali staff member ke saath book hoti hai jo appointments leta hai. Class apne time par book hoti hai jab tak jagah bhar na jaye.',
                ],
                [
                    'label' => 'Class times',
                    'text' => 'Har din ke liye class ke shuru hone ke time, maslan 07:00, 18:30.',
                ],
            ],
        ],
    ],
];
