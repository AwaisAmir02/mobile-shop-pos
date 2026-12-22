<?php

// Guide (Roman Urdu): Inspection. Labels match the screen exactly.

return [
    'title' => 'Inspection',
    'summary' => 'Aaye hue maal ki checking, aur pass aur fail maal ka kya hota hai.',
    'sections' => [
        [
            'id' => 'inspect',
            'heading' => 'Inspect',
            'items' => [
                [
                    'label' => 'Passed',
                    'text' => 'Kitna pass hua. Post karte hi yeh stock mein jata hai, usi batch ki tarah jaisa aaya tha, aur supplier ka udhaar banta hai jaise har purchase par. Baqi fail hua.',
                ],
                [
                    'label' => 'Why the rest failed',
                    'text' => 'Jab kuch fail ho to zaroori hai. Defect Rates par dikhta hai.',
                ],
                [
                    'label' => 'Post inspection',
                    'text' => 'Har check ke jawab save karta hai aur pass maal stock mein dalta hai. Fail check kuch nahi rokta: kitna pass hua yeh aap batate hain.',
                ],
                [
                    'label' => 'They never arrived',
                    'text' => 'Sirf Stock In se roke gaye maal ke liye. Goods receipt wala maal receipt cancel karne se hatta hai.',
                ],
            ],
        ],
        [
            'id' => 'after',
            'heading' => 'Inspection ke baad',
            'items' => [
                [
                    'label' => 'Send back to the supplier',
                    'text' => 'Fail maal kabhi stock mein nahi tha aur na udhaar bana, is liye wapas bhejna record karne se paisa nahi hilta. Agar vendor invoice is ka bill kare to woh farq dispute ke liye dikhta hai.',
                ],
                [
                    'label' => 'Files',
                    'text' => 'Certificates, photos aur test reports inspection ke saath, har ek 25 MB tak.',
                ],
                [
                    'label' => 'Log a problem from this inspection',
                    'text' => 'Problem log kholta hai, product aur supplier bhar kar.',
                ],
            ],
        ],
    ],
];
