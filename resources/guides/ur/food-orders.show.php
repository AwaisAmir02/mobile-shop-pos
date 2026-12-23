<?php

// Guide (Roman Urdu): Food Order. Labels match the screen exactly.

return [
    'title' => 'Food Order',
    'summary' => 'Menu se daalein, kitchen bhejein, aur bill banayein: alag alag dene walon ke liye hisse (shares) bana lein.',
    'sections' => [
        [
            'id' => 'adding',
            'heading' => 'Items daalna',
            'intro' => 'Item dabayein. Agar size ya add-ons hain to chunein, kitchen ke liye note likhein aur ginti batayein.',
            'items' => [
                [
                    'label' => 'Sell from stock (drinks, packed items)',
                    'text' => 'Jo cheez waise hi bikti hai. Yeh kitchen nahin jati.',
                ],
            ],
        ],
        [
            'id' => 'kitchen',
            'heading' => 'Kitchen',
            'items' => [
                [
                    'label' => 'Send to Kitchen',
                    'text' => 'Jo abhi tak nahin gaya sab ek ticket number par bhej deta hai. Kitchen display par foran nazar aata hai.',
                ],
                [
                    'label' => 'Ticket',
                    'text' => 'Browser se print karne ke liye ticket kholta hai, har station ka alag hissa.',
                ],
                [
                    'label' => 'Void',
                    'text' => 'Jo kitchen ke paas ja chuka ho use wajah ke saath hatata hai. Voids report mein nazar aata hai.',
                ],
            ],
        ],
        [
            'id' => 'billing',
            'heading' => 'Bill',
            'intro' => 'Bill banne tak stock se kuch nahin nikalta. Har hissa apna alag bill hai, apne payment ke tareeqe ke saath.',
            'items' => [
                [
                    'label' => 'Bill',
                    'text' => 'Service charge aur aap ki apni rate ka sales tax mila kar total dikhata hai, phir bill banata hai.',
                ],
                [
                    'label' => 'Split: add a share',
                    'text' => 'Naya hissa banata hai. + se items ek ek kar ke us mein daalein.',
                ],
                [
                    'label' => 'Split equally',
                    'text' => 'Bill ko barabar hisson mein baant-ta hai, har hissay ka apna payment tareeqa: ek bill, har shakhs ki alag payment. Bacha hua paisa aakhri hissay par.',
                ],
                [
                    'label' => 'Paid by',
                    'text' => 'Cash ya aap ka koi account (card, wallet). Account par aap ki card wali tax rate lagti hai. Not paid now: rider wasool karega, ya customer ke khaate mein.',
                ],
                [
                    'label' => 'Tip (Rs)',
                    'text' => 'Jis ne order liya us ki, us ki salary slip par.',
                ],
            ],
        ],
    ],
];
