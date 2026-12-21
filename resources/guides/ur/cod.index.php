<?php

// Guide (Roman Urdu): COD Cash. Labels match the screen exactly.

return [
    'title' => 'COD Cash',
    'summary' => 'Shippers ke liye collect kiya hua cash: riders se lena aur shippers ko dena.',
    'sections' => [
        [
            'id' => 'riders',
            'heading' => 'Riders ke paas',
            'items' => [
                [
                    'label' => 'Cash to hand in',
                    'text' => 'Rider ne jo cash collect kiya aur abhi tak office nahi laya.',
                ],
                [
                    'label' => 'Take Cash',
                    'text' => 'Cash gin kar likhein. Jis parcel ka cash abhi nahi aya, us ka tick hata dein.',
                ],
                [
                    'label' => 'Owes from before',
                    'text' => 'Kami rider ke naam likhi jati hai, shipper ke nahi. Rider wapas de to Repaid dabayein. Owner Write Off se maaf kar sakta hai, phir wo expense ban jati hai.',
                ],
                [
                    'label' => 'They Paid Us',
                    'text' => 'Un parcels ke liye jo Leopards ya PostEx ne aap ke liye deliver kiye. Un ki statement wale tick karein aur likhein kitna mila. Jo unhon ne rakha wo expense ban jata hai. Network mein yeh us branch ko jata hai jo Courier Setup mein chuni ho, warna head office ko.',
                ],
            ],
        ],
        [
            'id' => 'branches',
            'heading' => 'Branch ka cash (courier network)',
            'items' => [
                [
                    'label' => 'Send to Head Office',
                    'text' => 'Branch wo COD bhejti hai jo riders ne wahan jama kiya, aur saath koi aur cash bhi. Head office gin le, us ke baad hi shippers ko is mein se pay hota hai.',
                ],
                [
                    'label' => 'Count In',
                    'text' => 'Head office likhta hai kitna pohancha. Kam ho to farq branch ke cash par rehta hai jab tak wazahat na ho.',
                ],
                [
                    'label' => 'Franchise branches',
                    'text' => 'Franchise COD cash mein nahi rakh sakti. Us ka rider paisa jama kare to seedha head office ke account mein jata hai.',
                ],
            ],
        ],
        [
            'id' => 'shippers',
            'heading' => 'Shippers ka paisa',
            'items' => [
                [
                    'label' => 'Ready to pay',
                    'text' => 'Wo COD jo riders ne jama kara diya. Rider ke paas para cash pay nahi ho sakta.',
                ],
                [
                    'label' => 'Pay Shipper',
                    'text' => 'Parcels tick karein, dekhein kya kata aur shipper ko kya mile ga, phir paisa bhej kar Record Payout dabayein.',
                ],
                [
                    'label' => 'Your charges',
                    'text' => 'COD se kat jate hain, siwaye us shipper ke jise monthly bill hota hai. Ye Shippers mein us ke page par badlein.',
                ],
                [
                    'label' => 'Tax withheld',
                    'text' => 'Sirf agar aap ne Courier Setup mein on kiya ho. Har parcel ke poore COD par lagta hai, aap ke charges se pehle.',
                ],
            ],
        ],
        [
            'id' => 'handed-in',
            'heading' => 'Jama shuda',
            'items' => [
                [
                    'label' => 'Cancel',
                    'text' => 'Ghalti se save hua deposit wapas rider ke naam ho jata hai, us ki kami bhi. Shipper ko us mein se pay kar diya ho to cancel nahi hota.',
                ],
            ],
        ],
        [
            'id' => 'paid',
            'heading' => 'Ada shuda',
            'items' => [
                [
                    'label' => 'Print Statement',
                    'text' => 'Shipper ke liye PDF: har parcel, kata hua tax, aap ke charges aur unhein kya mila.',
                ],
                [
                    'label' => 'Download CSV',
                    'text' => 'Payout ka har parcel, aik line mein aik. 500 se zyada parcels hon to PDF din ke hisab se jorta hai aur poori list is file mein hoti hai.',
                ],
                [
                    'label' => 'Cancel Payout',
                    'text' => 'Transfer fail ho jaye to dabayein. Parcels dobara pay hone ka intezar karte hain aur charges ka bill cancel ho jata hai.',
                ],
                [
                    'label' => 'Paid to Tax Department',
                    'text' => 'Kata hua tax jama karane ke baad yahan likhein. Yahan se FBR ko kuch nahi jata.',
                ],
            ],
        ],
    ],
];
