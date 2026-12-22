<?php

// Guide (Roman Urdu): Capacity. Labels match the screen exactly.

return [
    'title' => 'Capacity',
    'summary' => 'Planned kaam har machine ya line ki salahiyat ke muqable mein, din ba din. Overload dikhata hai; kisi order ko khud nahi hilata.',
    'sections' => [
        [
            'id' => 'board',
            'heading' => 'Board',
            'items' => [
                [
                    'label' => 'Work centre',
                    'text' => 'Har machine ya line, us par planned ghante aur woh kitne ghante kaam kar sakti hai, do hafton ke liye.',
                ],
                [
                    'label' => 'Hours planned / hours it can work',
                    'text' => 'Order ke ghante us ki planned tareekhon par baant diye jate hain, har step us centre par jahan woh hota hai. Laal ka matlab hai us din salahiyat se zyada planned hai; order ki tareekhein badlein ya ghante barhayein.',
                ],
                [
                    'label' => 'Shut',
                    'text' => 'Chhutti ka din, holiday ya Work Centres par band likhi machine.',
                ],
                [
                    'label' => 'Week before',
                    'text' => 'Week before aur Week after board ko ek hafta hilate hain; Today wapas le aata hai.',
                ],
            ],
        ],
        [
            'id' => 'waiting',
            'heading' => 'Baghair tareekh ke orders',
            'items' => [
                [
                    'label' => 'Waiting for dates',
                    'text' => 'Khule work orders jin ki routing hai magar planned tareekhein nahi. Tareekh ke baghair board par nahi aate; order kholein aur Earliest dates istemal karein.',
                ],
            ],
        ],
    ],
];
