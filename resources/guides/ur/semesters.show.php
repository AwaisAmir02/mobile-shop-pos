<?php

// Guide (Roman Urdu): one Semester. Labels match the screen exactly.

return [
    'title' => 'Semester',
    'summary' => 'Ek semester ke courses, marks, results aur fees.',
    'sections' => [
        [
            'id' => 'courses',
            'heading' => 'Courses',
            'intro' => 'Ek waqt mein ek section (intake).',
            'items' => [
                [
                    'label' => 'Register the section',
                    'text' => 'Section ke har parhne wale student ko tick kiye gaye courses milte hain: core courses. Jo pehle se hain woh rehte hain.',
                ],
                [
                    'label' => 'Courses',
                    'text' => 'Ek student ki apni list, electives aur repeats ke liye. Pehle parha gaya course (R) dikhata hai. Marks wala course hatane ki jagah Withdraw karein: W dikhta hai aur GPA mein nahin ginta.',
                ],
            ],
        ],
        [
            'id' => 'marks',
            'heading' => 'Marks',
            'intro' => 'Har course ke 100 mein se marks; grade aap ke grade points se banta hai. Sirf apni classes wala teacher sirf woh courses mark karta hai jo woh section mein parhata hai (Classes → Subjects mein).',
            'items' => [
                [
                    'label' => 'Publish results',
                    'text' => 'Grades pakke ho jate hain; baghair marks wala course I dikhata hai. Phir semester CGPA aur transcript mein ginta hai. Theek karna ho to Reopen karein.',
                ],
            ],
        ],
        [
            'id' => 'results',
            'heading' => 'Results',
            'intro' => 'Har student ka semester GPA aur CGPA. CGPA mein dobara parha gaya course ek dafa, behtar grade par ginta hai.',
            'items' => [
                [
                    'label' => 'Transcript',
                    'text' => 'Student ke tamam published semesters, aap ke letterhead par.',
                ],
            ],
        ],
        [
            'id' => 'fees',
            'heading' => 'Fees',
            'intro' => 'Fee Setup mein "Each semester" wali fees, un students ke liye jo courses mein registered hain.',
            'items' => [
                [
                    'label' => 'Issue vouchers',
                    'text' => 'Har family ka ek voucher, Fee Vouchers mein mahana voucher ki tarah wasool hota hai. Baad mein courses badlein to bina payment wala voucher dobara banta hai; payment wale par barhe hue credit hours family ke agle voucher par jate hain. Chhora gaya course khud refund nahin hota: concession dein.',
                ],
            ],
        ],
    ],
];
