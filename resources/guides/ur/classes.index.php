<?php

// Guide (Roman Urdu): Classes. Labels match the screen exactly.

return [
    'title' => 'Classes',
    'summary' => 'Aap ki classes, un ke sections, aur har section kaun parhata hai.',
    'sections' => [
        [
            'id' => 'classes',
            'heading' => 'Classes',
            'intro' => 'Fees Fee Setup mein har class ke liye lagti hain.',
            'items' => [
                [
                    'label' => 'Add Class',
                    'text' => 'Naam, aur agar batti hui ho to sections.',
                ],
                [
                    'label' => 'Teachers',
                    'text' => 'Payroll ka staff. Jis teacher ka role "Only their own classes" ho, woh sirf yehi dekhta hai.',
                ],
                [
                    'label' => 'Subjects',
                    'text' => 'Section kya parhta hai aur har subject kaun parhata hai: timetable aur marks isi se chalte hain, aur subject teacher bhi section dekh sakta hai.',
                ],
                [
                    'label' => 'Add Subject',
                    'text' => 'Subject aur us ka pass mark %, us ke har paper ke liye.',
                ],
                [
                    'label' => 'Credit hours',
                    'text' => 'Semester course ke liye: us ka code aur credit hours. Credit hours ke baghair students us course mein register nahin ho sakte.',
                    'tool' => 'semesters',
                ],
                [
                    'label' => 'Semesters & GPA',
                    'text' => 'Class par yeh chunein to woh semesters mein chalti hai (BS programme): har semester students apne courses register karte hain, GPA aur CGPA milta hai, aur fees mahana ki jagah semester ki. FA/FSc classes Annual hi rehti hain.',
                    'tool' => 'semesters',
                ],
            ],
        ],
    ],
];
