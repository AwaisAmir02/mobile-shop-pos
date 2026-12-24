<?php

// Guide: one Semester. Labels match the screen exactly.

return [
    'title' => 'Semester',
    'summary' => 'Courses, marks, results and fees for one semester.',
    'sections' => [
        [
            'id' => 'courses',
            'heading' => 'Courses',
            'intro' => 'One section (intake) at a time.',
            'items' => [
                [
                    'label' => 'Register the section',
                    'text' => 'Gives every student studying in the section the courses ticked: the core courses. What each already has stays.',
                ],
                [
                    'label' => 'Courses',
                    'text' => 'One student\'s own list, for electives and repeats. A course taken before is marked (R). Withdraw a course with marks instead of removing it: it shows as W and is left out of GPA.',
                ],
            ],
        ],
        [
            'id' => 'marks',
            'heading' => 'Marks',
            'intro' => 'Marks out of 100 per course; the grade follows from your grade points. A teacher limited to their own classes marks only the courses they teach in a section (set under Classes → Subjects).',
            'items' => [
                [
                    'label' => 'Publish results',
                    'text' => 'Fixes the grades; a course with no marks shows as I. The semester then counts in CGPA and prints on transcripts. Reopen it to correct something.',
                ],
            ],
        ],
        [
            'id' => 'results',
            'heading' => 'Results',
            'intro' => 'Each student\'s semester GPA and CGPA. In CGPA a repeated course counts once, at its better grade.',
            'items' => [
                [
                    'label' => 'Transcript',
                    'text' => 'Every published semester of the student, on your letterhead.',
                ],
            ],
        ],
        [
            'id' => 'fees',
            'heading' => 'Fees',
            'intro' => 'Fees charged "Each semester" under Fee Setup, for students registered for courses.',
            'items' => [
                [
                    'label' => 'Issue vouchers',
                    'text' => 'One voucher per family, collected under Fee Vouchers like a monthly one. If courses change later, an unpaid voucher is reissued; on a paid one, added credit hours go on the family\'s next voucher. A dropped course is not refunded by itself: give a concession.',
                ],
            ],
        ],
    ],
];
