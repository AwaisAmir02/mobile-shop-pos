<?php

// Guide (Roman Urdu): Catering Event. Labels match the screen exactly.

return [
    'title' => 'Catering Event',
    'summary' => 'Har mehmaan ki qeemat ke options se quote, deposit se confirm, aur aakhri ginti par bill.',
    'sections' => [
        [
            'id' => 'quote',
            'heading' => 'Quote',
            'items' => [
                [
                    'label' => 'Add Option',
                    'text' => 'Ek menu, har mehmaan ki qeemat, dishes (menu se, recipe ke liye) aur tent jaisi fixed cheezein.',
                ],
                [
                    'label' => 'Quote PDF',
                    'text' => 'Saare options ke saath quote, print ya bhejne ke liye.',
                ],
                [
                    'label' => 'Send on WhatsApp',
                    'text' => 'Quote likh kar aap ke phone par WhatsApp khol deta hai.',
                ],
            ],
        ],
        [
            'id' => 'confirm',
            'heading' => 'Confirm',
            'items' => [
                [
                    'label' => 'Confirm',
                    'text' => 'Chuna hua option, customer ki guarantee ki hui ginti (bill is se kam nahin) aur deposit.',
                ],
                [
                    'label' => 'Add deposit',
                    'text' => 'Event se pehle mazeed advance.',
                ],
            ],
        ],
        [
            'id' => 'bill',
            'heading' => 'Bill',
            'intro' => 'Event ke baad ek bill, aakhri ginti par. Pehle deposit, baqi abhi, qiston mein ya khaate mein. Dishes ke ingredients tab stock se nikalte hain, bill kabhi nahin rukta.',
            'items' => [
                [
                    'label' => 'Bill the event',
                    'text' => 'Bill se pehle aap ke tax aur service charge ke saath total dikhata hai.',
                ],
                [
                    'label' => 'Cancel event',
                    'text' => 'Confirm event ki cutoff ke andar deposit rakh liya jata hai; pehle ho to customer ka rehta hai.',
                ],
            ],
        ],
        [
            'id' => 'crew',
            'heading' => 'Event chalana',
            'intro' => 'Kaun kaam karega, kya saath jayega aur kab, sab team ke liye event sheet par chhapta hai.',
            'items' => [
                [
                    'label' => 'Staff',
                    'text' => 'Aap ka staff ya din ke liye rakhe log, un ka kaam aur kab pohanchenge. Cost sirf planning ke liye: payment Payroll se karein.',
                ],
                [
                    'label' => 'Equipment',
                    'text' => 'Apna ya kiraye ka, kis se aur kitne ka. Wapas aane par har cheez tick karein. Kiraya Expenses mein likhein.',
                ],
                [
                    'label' => 'Timings',
                    'text' => 'Din tarteeb se: loading, rawangi, setup, serving.',
                ],
                [
                    'label' => 'Event sheet',
                    'text' => 'Kitchen aur floor ke liye PDF: menu, prep list, staff, equipment aur timings. Qeematein nahin.',
                ],
            ],
        ],
    ],
];
