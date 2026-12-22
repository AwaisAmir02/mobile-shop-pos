<?php

// Guide (Roman Urdu): Timesheets. Labels match the screen exactly.

return [
    'title' => 'Timesheets',
    'summary' => 'Projects aur retainers par kaam ke ghante, har shakhs ke ek ghante ki cost par. Yeh profit mein ginte hain; kisi ko payment nahin karte.',
    'sections' => [
        [
            'id' => 'log',
            'heading' => 'Ghante likhein',
            'items' => [
                [
                    'label' => 'Who',
                    'text' => 'Aap apne ghante likhte hain (aap ka login Staff ya Payroll par aap ke staff record se juda ho). Payroll chalane wala kisi ke bhi likh sakta hai.',
                ],
                [
                    'label' => 'Project or retainer',
                    'text' => 'Kaam kis cheez ka tha. Retainer par likhe ghante us ke shamil ghanton mein se ginte hain. Sirf apne projects wala role sirf wohi dekhta hai, retainers nahin.',
                ],
                [
                    'label' => 'Milestone',
                    'text' => 'Ikhtiyari: kaam project ke kis milestone ka tha. Jahan project ghanton par bill hota ho, milestone wale ghante us ki qeemat mein shamil hain aur dobara bill nahin hote.',
                ],
                [
                    'label' => 'Task',
                    'text' => 'Marzi se: project ka kaun sa task tha. Tab dikhta hai jab aap ke plan mein task board ho.',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'Entry nikalta hai jab tak project ya retainer khula hai aur ghante bill nahin hue.',
                ],
            ],
        ],
        [
            'id' => 'cost',
            'needs' => 'payroll',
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
