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
            'id' => 'schedule',
            'heading' => 'Schedule aur hisse',
            'items' => [
                [
                    'label' => 'Schedule',
                    'text' => 'Shuru, khatam aur due ki tareekhein, priority, aur customer ka kaun sa order hai. Late orders yahan aur list par nazar aate hain.',
                ],
                [
                    'label' => 'Still needs',
                    'text' => 'Capacity scheduling ke saath, routing ke har step ke abhi baqi ghante. Earliest dates doosre orders ke ird gird pehle khali din dhoondta hai aur schedule form mein daal deta hai, save aap karte hain.',
                ],
                [
                    'label' => 'Pick list',
                    'text' => 'Warehouse management ke saath: baqi issue hone wala maal kahan se uthana hai, pehle No bin wala stock, phir bins code ki tarteeb se. Issue hone par bins khud update ho jate hain.',
                ],
                [
                    'label' => 'Plan its parts',
                    'text' => 'Tab dikhta hai jab bill of materials ki koi cheez khud yahan banti ho. Jo kam hai woh nikal kar har hisse ka order plan karta hai.',
                ],
                [
                    'label' => 'Use the new one',
                    'text' => 'Order wohi bill of materials rakhta hai jis par plan hua. Baad mein bill badla ho to is se naya lag jata hai, jab tak koi material issue na hua ho.',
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
                    'label' => 'Add a by-product',
                    'text' => 'Aur kya nikla, jaise scrap: us qeemat par stock mein jis par woh bikta hai, banaye gaye maal ki cost se kam ho kar.',
                ],
                [
                    'label' => 'Checks when made',
                    'text' => 'Quality inspection ke saath, product ke banane wale checks, stock mein jate waqt jawab diye jate hain. Fail check kuch nahi rokta; fail units rejects mein likhein.',
                    'needs' => 'quality',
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
