<?php

// Guide (Roman Urdu): New Job Card. Labels match the screen exactly.

return [
    'title' => 'New Job Card',
    'summary' => 'Unit aane par job kholein.',
    'sections' => [
        [
            'id' => 'job',
            'heading' => 'Job',
            'intro' => 'Customer, technician aur waday ki tareekh.',
            'items' => [
                [
                    'label' => 'Next service in (days)',
                    'text' => 'Next service in (days): job deliver hone par due tareekh banti hai aur customer ko WhatsApp par yaad dehani jati hai.',
                ],
                [
                    'label' => 'Site visit',
                    'text' => 'Customer ke ghar kaam ke liye, pata aur visit charge ke saath.',
                ],
                [
                    'label' => 'Maintenance contract',
                    'text' => 'Customer ka AMC jis ke tehat yeh job hai. Contract chalu ho to jo woh cover karta hai woh muft bill hota hai.',
                    'tool' => 'amc',
                ],
                [
                    'label' => 'Brought in',
                    'text' => 'Har unit apni qism ki tafseel ke saath.',
                ],
            ],
        ],
    ],
];
