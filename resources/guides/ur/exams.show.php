<?php

// Guide (Roman Urdu): Exam. Labels match the screen exactly.

return [
    'title' => 'Exam',
    'summary' => 'Aik exam ke papers, marks aur results.',
    'sections' => [
        [
            'id' => 'marks',
            'heading' => 'Marks',
            'intro' => 'Paper aur section chunein, marks likhein aur save karein. Ghair hazir ke liye A likhein.',
            'items' => [
                [
                    'label' => 'Save marks',
                    'text' => 'Paper ke total se zyada marks nahin liye jate. Jis teacher ka role apni classes tak ho, woh sirf apne subjects ke marks likhta hai.',
                ],
            ],
        ],
        [
            'id' => 'results',
            'heading' => 'Results',
            'intro' => 'Kisi aik paper mein fail ho to result fail. Position section ke andar; barabar marks wale aik hi position par.',
            'items' => [
                [
                    'label' => 'Publish results',
                    'text' => 'Parents apne phone par aaye code se results dekhte hain. Automatic exam results wale plan par har family ko WhatsApp par result jata hai.',
                ],
                [
                    'label' => 'Send results',
                    'text' => 'Jin families ko abhi nahin gaya, unhein aap ke WhatsApp se bhejta hai.',
                ],
                [
                    'label' => 'Print report cards',
                    'text' => 'Section ke har student ki parent copy aur school copy.',
                ],
            ],
        ],
    ],
];
