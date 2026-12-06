<?php

// Guide (Roman Urdu): Work Order. Labels match the screen exactly.

return [
    'title' => 'Work Order',
    'summary' => 'Material issue karein, jo istemal na ho woh wapas karein, aur maal bante hi order complete karein.',
    'sections' => [
        [
            'id' => 'materials',
            'heading' => 'Materials',
            'items' => [
                [
                    'label' => 'Issue',
                    'text' => 'Itne units ka bill of materials stock se nikalta hai. Koi material kam ho to mana kar deta hai. Material order ke paas work in progress ke taur par rehta hai (ya job worker ke paas).',
                ],
                [
                    'label' => 'Issue extra',
                    'text' => 'Bill ke ilawa ek material, jaise kharab sheet ki jagah nayi.',
                ],
                [
                    'label' => 'Back to stock',
                    'text' => 'Jo material order ne istemal nahin kiya woh wapas stock mein, jab tak order khula hai.',
                ],
            ],
        ],
        [
            'id' => 'complete',
            'heading' => 'Complete',
            'items' => [
                [
                    'label' => 'Into stock',
                    'text' => 'Achhe units (bane hue minus rejected) stock mein aate hain, apne material ki qeemat ke saath, aur in-house conversion cost ya job worker ka charge. Rejects zaya hote hain; un ki qeemat achhe units par rehti hai.',
                ],
                [
                    'label' => 'Why rejected',
                    'text' => 'Ikhtiyari wajah, rejects ke barabar. Production costs par nazar aati hain.',
                ],
                [
                    'label' => 'This finishes the order',
                    'text' => 'Order band karta hai aur us ke paas bacha sara material in units mein daal deta hai. Hissa delivery ke liye tick na karein.',
                ],
                [
                    'label' => 'Undo',
                    'text' => 'Completion wapas karta hai jab tak us mein se kuch bika na ho aur job worker ko payment na hui ho. Material dobara order ke paas.',
                ],
                [
                    'label' => 'Cancel order',
                    'text' => 'Order ke paas sara material wapas stock mein. Pehle us ki completions Undo karein.',
                ],
            ],
        ],
    ],
];
