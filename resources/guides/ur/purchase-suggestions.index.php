<?php

// Guide (Roman Urdu): Purchase Suggestions. Labels match the screen exactly.

return [
    'title' => 'Purchase Suggestions',
    'summary' => 'Agla maal kya mangwana hai aur kis se: kam hota stock, aur booked orders, catering events aur work orders ki zaroorat, jo pehle se order par hai us ko nikaal kar.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'List mein kya aata hai',
            'items' => [
                [
                    'label' => 'Reorder level',
                    'text' => 'Jab stock, purchase orders par aane wale maal ke saath, is level tak aa jaye to product list mein aata hai. Set na ho to 5. Sirf order ki zaroorat par dekhna ho to 0 rakhein.',
                ],
                [
                    'label' => 'Needed for',
                    'text' => 'Booked sales orders, confirm catering events (mehmanon ki tadaad ke hisaab se menu) aur work orders (jin units ka maal abhi issue nahi hua). "Short for these orders" ka matlab hai stock aur order par maal mila kar bhi poora nahi.',
                ],
                [
                    'label' => 'Suggested',
                    'text' => 'Itna ke orders poore hon aur stock reorder level ka dugna ho jaye, pichli khareed ki qeemat par. Jo cheez aap recipe se khud banate hain woh kabhi list mein nahi aati.',
                ],
                [
                    'label' => 'Top up to',
                    'text' => 'Warehouse management ke saath, suggestion stock ko kahan tak bharti hai, reorder level ke dugne ki jagah.',
                ],
            ],
        ],
        [
            'id' => 'order',
            'heading' => 'Order karna',
            'items' => [
                [
                    'label' => 'Order all from',
                    'text' => 'Us vendor ke liye naya purchase order khulta hai, group ke sab products ke saath. Quantity aur qeemat check karein, phir save. Save hote hi woh order par shumaar hote hain aur list se hat jate hain.',
                ],
                [
                    'label' => 'Set level',
                    'text' => 'Product ka reorder level aur usual vendor. Usual vendor na ho to jis se pichli baar khareeda us ke neeche aata hai. Dono product par bhi set ho sakte hain.',
                ],
            ],
        ],
    ],
];
