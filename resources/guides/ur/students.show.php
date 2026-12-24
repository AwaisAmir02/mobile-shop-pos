<?php

// Guide (Roman Urdu): Student. Labels match the screen exactly.

return [
    'title' => 'Student',
    'summary' => 'Aik student: private details, transport, batches, ID card, fingerprint, certificates aur results.',
    'sections' => [
        [
            'id' => 'details',
            'heading' => 'Private details',
            'intro' => 'Sirf aap ka staff dekhta hai, parent ke link par kabhi nahin.',
            'items' => [
                [
                    'label' => 'Home address',
                    'text' => 'Van pickup ke liye, aur agar aap chahein to ID card par. Encrypted rakha jata hai.',
                ],
                [
                    'label' => 'ID card',
                    'text' => 'QR wala card print karta hai jo gate par scan hota hai. Parent ka phone aur address sirf aap ki marzi se.',
                ],
            ],
        ],
        [
            'id' => 'extras',
            'heading' => 'Transport, batches and fingerprint',
            'intro' => 'Har hissa tab hi dikhta hai jab aap ka school use karta ho.',
            'items' => [
                [
                    'label' => 'Transport',
                    'text' => 'Bacche ka route; us ki monthly fee family ke voucher par aati hai.',
                ],
                [
                    'label' => 'Batches',
                    'text' => 'Academy ke batches; har aik ki monthly fee voucher par aati hai.',
                ],
                [
                    'label' => 'Record consent',
                    'text' => 'Bacche ka fingerprint device par dalne se pehle parent ya guardian ki ijazat zaroori hai. Fingerprint device par hi rehta hai.',
                ],
            ],
        ],
        [
            'id' => 'certificates',
            'heading' => 'Certificates',
            'intro' => 'Aap ke school ke number. B-Form ya CNIC number print nahin hota.',
            'items' => [
                [
                    'label' => 'Issue',
                    'text' => 'Leaving certificate sirf Left student ke liye; fees baqi hon to aap ko bataya jata hai.',
                ],
            ],
        ],
        [
            'id' => 'academic',
            'heading' => 'Academic record',
            'intro' => 'Semesters wali class ke student ke liye: har published semester ke courses, grades aur GPA, aur CGPA.',
            'tool' => 'semesters',
            'items' => [
                [
                    'label' => 'Transcript',
                    'text' => 'Har published semester aap ke letterhead par chhapta hai. Dobara parha gaya course CGPA mein ek hi dafa, behtar grade par ginta hai; doosri koshish "not counted" dikhti hai.',
                ],
            ],
        ],
    ],
];
