<?php

// Guide (Roman Urdu): Franchises. Labels match the screen exactly.

return [
    'title' => 'Franchises',
    'summary' => 'Woh branches jo koi aur chalata hai: un ki terms, unhon ne kya kamaya aur aap ne kya diya.',
    'sections' => [
        [
            'id' => 'terms',
            'heading' => 'Terms',
            'items' => [
                [
                    'label' => 'Add Franchise',
                    'text' => 'Branch chunein, us ka malik aur terms likhein. Baqi har branch aap ki apni hai.',
                ],
                [
                    'label' => 'Booking share %',
                    'text' => 'Jo parcel woh book karein us ke delivery charge aur fuel mein un ka hissa. COD fee aur sales tax is mein shamil nahin. Wapas aane wale parcel par return charge ka yehi hissa milta hai.',
                ],
                [
                    'label' => 'Delivery share %',
                    'text' => 'Jo parcel woh deliver karein us ke delivery charge aur fuel mein un ka hissa, COD fee ke baghair. Har delivery par fixed raqam bhi rakh sakte hain. Jo branch book bhi kare aur deliver bhi, usay dono milte hain.',
                ],
                [
                    'label' => 'COD',
                    'text' => 'Franchise COD apne paas nahin rakhti. Us ka rider cash de to woh seedha aap ke account mein jata hai, branch ke cash mein nahin.',
                ],
            ],
        ],
        [
            'id' => 'account',
            'heading' => 'Un ka account',
            'items' => [
                [
                    'label' => 'Owed to them now',
                    'text' => 'Jo kamaya, us mein se jo aap ne diya woh nikal kar. Parcel deliver hote hi hissa jurta hai, aur parcel dobara kholein to hat jata hai.',
                ],
                [
                    'label' => 'Pay Franchise',
                    'text' => 'Jo diya woh likhein. Usi tareekh ko aap ke cash se nikalta hai aur Expenses mein nazar aata hai. Double-entry ledger use karte hain to un ka hissa wahan kamane ke din hi kharcha likha ja chuka hota hai, is liye payment sirf udhaar khatam karti hai.',
                ],
                [
                    'label' => 'Add Correction',
                    'text' => 'Parcels ke ilawa kuch bhi, jaise gum hua parcel jo un ke zimme ho. Aap jo likhein ge franchise ko nazar aata hai.',
                ],
                [
                    'label' => 'Print Statement',
                    'text' => 'Chuni hui tareekhon ki PDF, har parcel ke saath.',
                ],
                [
                    'label' => 'End Franchise',
                    'text' => 'Kal se branch phir aap ki apni. Jo dena baqi hai woh yahan rehta hai.',
                ],
            ],
        ],
    ],
];
