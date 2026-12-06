<?php

// Guide (Roman Urdu): Timesheets. Labels match the screen exactly.

return [
    'title' => 'Timesheets',
    'summary' => 'Projects par kaam ke ghante, har shakhs ke ek ghante ki cost par. Yeh project ke profit mein ginte hain; kisi ko payment nahin karte.',
    'sections' => [
        [
            'id' => 'log',
            'heading' => 'Ghante likhein',
            'items' => [
                [
                    'label' => 'Who',
                    'text' => 'Aap apne ghante likhte hain (aap ka login Payroll par aap ke staff record se juda ho). Payroll chalane wala kisi ke bhi likh sakta hai.',
                ],
                [
                    'label' => 'Milestone',
                    'text' => 'Ikhtiyari: kaam project ke kis milestone ka tha.',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'Entry nikalta hai jab tak project khula hai.',
                ],
            ],
        ],
        [
            'id' => 'cost',
            'heading' => 'Ek ghante ki cost',
            'items' => [
                [
                    'label' => 'What an hour costs',
                    'text' => 'Tankhwah se nikaali jati hai (mahana tankhwah / 208 ghante, dihari / 8) jab tak aap khud figure na likhein. Pehle likhe ghante apni purani cost par rehte hain.',
                ],
            ],
        ],
    ],
];
