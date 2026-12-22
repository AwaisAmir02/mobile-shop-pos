<?php

// Guide (Roman Urdu): My Shift. Labels stay in English, exactly as on screen.

return [
    'title' => 'My Shift',
    'summary' => 'Ek shift ke liye aap ka apna cash drawer: shuru ke float se kholein, aur dene se pehle gin kar band karein. '
        .'Shift ke dauran aap ne jo cash liya aur diya, us se app khud hisaab lagati hai ke kitna hona chahiye.',
    'sections' => [
        [
            'id' => 'open',
            'heading' => 'Shift shuru karna',
            'steps' => [
                'Pehli sale se pehle drawer ka cash gin lein.',
                'Woh cash chunein jo aap gin rahe hain (branch ka cash, ya agar dukaan mein alag drawer hai to woh) aur float likhein.',
                'Open shift dabayein. Ab se aap jo bhi cash sale, payment ya refund is mein darj karenge, woh is shift mein ginee jayegi.',
            ],
        ],
        [
            'id' => 'during',
            'heading' => 'Shift ke dauran',
            'items' => [
                ['label' => 'Came in', 'text' => 'Shift khulne ke baad is drawer mein aaya cash: sales, udhaar ki wasooli, counter services.'],
                ['label' => 'Went out', 'text' => 'Is mein se diya gaya cash: refunds, kharche, vendor payments.'],
                ['label' => 'Should be there', 'text' => 'Float, jama jo aaya, minus jo gaya. Sirf aap ki apni entries ginee jati hain, kisi aur cashier ki nahin.'],
            ],
        ],
        [
            'id' => 'close',
            'heading' => 'Band karna',
            'steps' => [
                'Drawer ka cash gin lein.',
                'Cash counted mein likhein aur Close shift dabayein.',
                'Kami ya ziyadti dikhayi jati hai, aur Cash & Balances usi se durust ho jata hai, jaise Count se hota hai.',
            ],
        ],
        [
            'id' => 'history',
            'heading' => 'Pichli shifts',
            'items' => [
                ['label' => 'Expected', 'text' => 'Band karte waqt drawer mein kitna hona chahiye tha.'],
                ['label' => 'Counted', 'text' => 'Kitna gina gaya.'],
                ['label' => 'Difference', 'text' => 'Kam, zyada, ya barabar. Owner har cashier ki shifts Cash & Balances › Shifts mein dekhta hai.'],
            ],
        ],
    ],
];
