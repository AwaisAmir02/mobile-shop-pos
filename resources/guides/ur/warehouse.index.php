<?php

// Guide (Roman Urdu): Warehouse. Labels match the screen exactly.

return [
    'title' => 'Warehouse',
    'summary' => 'Jis branch mein aap kaam kar rahe hain us ke bins. Bin sirf batate hain stock kahan rakha hai; jo kisi bin mein nahi woh No bin mein hai.',
    'sections' => [
        [
            'id' => 'bins',
            'heading' => 'Bins',
            'items' => [
                [
                    'label' => 'New Bin',
                    'text' => 'Rack, shelf ya bin us ke code se jorein, jaise A-01, aur chahein to naam.',
                ],
                [
                    'label' => 'Products',
                    'text' => 'Bin mein kitni products hain. Khol kar dekhein, stock rakhein ya hilayein.',
                ],
                [
                    'label' => 'Archive',
                    'text' => 'Sirf khali bin. Us ki history rehti hai.',
                ],
            ],
        ],
        [
            'id' => 'order',
            'heading' => 'Stock kis tarteeb se nikalta hai',
            'items' => [
                [
                    'label' => 'No bin',
                    'text' => 'Jo stock kisi bin mein nahi woh pehle nikalta hai, phir bins code ki tarteeb se. Work orders aur orders ki pick list bhi yahi tarteeb dikhati hai.',
                ],
            ],
        ],
    ],
];
