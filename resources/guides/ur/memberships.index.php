<?php

// Guide (Roman Urdu): Members. Labels match the screen exactly.

return [
    'title' => 'Members',
    'summary' => 'Kis ke paas membership ya package hai, aaj un ki kya halat hai aur un par kitna baqaya hai.',
    'sections' => [
        [
            'id' => 'members',
            'heading' => 'Members',
            'intro' => 'Halat se filter karein.',
            'items' => [
                [
                    'label' => 'Renew',
                    'text' => 'Wohi membership New Sale mein khulti hai; maujooda ke khatam hone ke agle din se shuru hoti hai.',
                ],
                [
                    'label' => 'Freeze',
                    'text' => 'Membership rok deta hai; khatam hone ki tareekh utne din aage chali jati hai.',
                ],
                [
                    'label' => 'Auto-renew',
                    'text' => 'Safepay connect ho aur membership ka Safepay plan ID diya ho: member ke liye link, card se khud renew karne ki manzoori ke liye. Safepay har baar charge karta hai aur renewal bill yahan khud banta hai; aise member ko renewal reminder nahin jata.',
                ],
                [
                    'label' => 'To device',
                    'text' => 'Member ko number de kar fingerprint device par bhejta hai.',
                ],
            ],
        ],
    ],
];
