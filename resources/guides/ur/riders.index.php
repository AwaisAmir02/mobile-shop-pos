<?php

// Guide (Roman Urdu): Riders. Labels match the screen exactly.

return [
    'title' => 'Riders',
    'summary' => 'Delivery ke bills, kaunsa rider kis ke paas hai, aur woh kitna cash wapas laata hai.',
    'sections' => [
        [
            'id' => 'riders',
            'heading' => 'Deliveries',
            'items' => [
                [
                    'label' => 'Send',
                    'text' => 'Bill rider ko de deta hai. Jab tak us ke paas hai, cash rider ke zimme hai, customer ke nahin.',
                ],
                [
                    'label' => 'Delivered',
                    'text' => 'Rider ne pohncha diya aur cash us ke paas hai.',
                ],
                [
                    'label' => 'Came back',
                    'text' => 'Deliver nahin hua. Bill rehta hai: dobara bhejein ya Sales se cancel karein.',
                ],
                [
                    'label' => 'Hand in ticked',
                    'text' => 'Tick ki hui deliveries ka cash rider jama karata hai. Aaj ke cash mein aata hai.',
                ],
            ],
        ],
    ],
];
