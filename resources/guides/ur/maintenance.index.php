<?php

// Guide (Roman Urdu): Maintenance. Labels match the screen exactly.

return [
    'title' => 'Maintenance',
    'summary' => 'Har machine par kya kaam hota hai aur kitni baar, har ek kab due hai, aur breakdowns jaise hi hon.',
    'sections' => [
        [
            'id' => 'schedules',
            'heading' => 'Schedules',
            'items' => [
                [
                    'label' => 'New schedule',
                    'text' => 'Machine par ek kaam, jaise Oil change, har itne din, har itne units banne par, ya jo pehle ho.',
                ],
                [
                    'label' => 'Or units made',
                    'text' => 'Un products ke production runs se gine jate hain jin ki routing is machine se guzarti hai, rejects samait. Is ke liye machine se routing chahiye (Capacity); warna din istemal karein.',
                ],
                [
                    'label' => 'Last done on',
                    'text' => 'Ginti yahan se shuru hoti hai. Schedule ka job mukammal karne par yeh us din par aa jata hai.',
                ],
                [
                    'label' => 'Due now',
                    'text' => 'Din ya units guzar gaye. Due soon ka matlab ek hafte ke andar, ya units ka aakhri dasvan hissa. Owner ko har ek ki ek email milti hai.',
                ],
            ],
        ],
        [
            'id' => 'jobs',
            'heading' => 'Jobs',
            'items' => [
                [
                    'label' => 'Start job',
                    'text' => 'Schedule ke liye planned job kholta hai, parts aur downtime likhne aur done karne ke liye.',
                ],
                [
                    'label' => 'Report a breakdown',
                    'text' => 'Kharab machine ke liye job kholta hai. Down from us din se machine ko capacity board se hata deta hai jab tak woh wapas na chale.',
                ],
            ],
        ],
    ],
];
