<?php

// Guide (Roman Urdu): Project. Labels match the screen exactly.

return [
    'title' => 'Project',
    'summary' => 'Is ke milestones, kitna bill hua, aur un invoices par kitna baqi hai.',
    'sections' => [
        [
            'id' => 'milestones',
            'heading' => 'Milestones',
            'items' => [
                [
                    'label' => 'Bill',
                    'text' => 'Us milestone ki invoice sales tax ke saath banata hai, baghair payment. Aam invoice ki tarah ada hoti hai; cancel karne par milestone dobara bill ho sakta hai.',
                ],
                [
                    'label' => 'Change milestones',
                    'text' => 'Jo milestones abhi bill nahin hue unhein badalta ya barhata hai. Bill shuda waise hi rehte hain.',
                ],
                [
                    'label' => 'Completed',
                    'text' => 'Project band karta hai. Jo milestones tab tak bill nahin hue woh waise hi rehte hain.',
                ],
                [
                    'label' => "Today's rate",
                    'text' => 'Bairooni currency wala project: us din ek unit ke rupay. Agla milestone isi par bill hota hai, sales tax ke baghair (services ki export). Invoice par currency mein payment ka rupay ka farq exchange gain ya loss ban jata hai.',
                ],
            ],
        ],
        [
            'id' => 'profit',
            'heading' => 'Profit',
            'items' => [
                [
                    'label' => 'Profit',
                    'text' => 'Milestones ka bill (rupay, sales tax se pehle), minus Timesheets par likhe ghante har ghante ki cost par aur project par lage expenses.',
                ],
            ],
        ],
    ],
];
