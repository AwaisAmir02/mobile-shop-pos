<?php

// Guide: Student. Labels match the screen exactly.

return [
    'title' => 'Student',
    'summary' => 'One student: private details, transport, batches, ID card, fingerprint, certificates and results.',
    'sections' => [
        [
            'id' => 'details',
            'heading' => 'Private details',
            'intro' => 'Seen only by your staff, never on the parent\'s link.',
            'items' => [
                [
                    'label' => 'Home address',
                    'text' => 'For the van pickup and, if you choose, the ID card. Kept encrypted.',
                ],
                [
                    'label' => 'ID card',
                    'text' => 'Prints the card with the QR the gate scans. The parent\'s phone and address show only if you choose.',
                ],
            ],
        ],
        [
            'id' => 'extras',
            'heading' => 'Transport, batches and fingerprint',
            'intro' => 'Each shows only if your school uses it.',
            'items' => [
                [
                    'label' => 'Transport',
                    'text' => 'The route the child rides; its monthly fee goes on the family\'s voucher.',
                ],
                [
                    'label' => 'Batches',
                    'text' => 'Academy batches; each one\'s monthly fee goes on the voucher.',
                ],
                [
                    'label' => 'Record consent',
                    'text' => 'A parent or guardian must agree before a child\'s fingerprint goes on the device. The fingerprint stays on the device.',
                ],
            ],
        ],
        [
            'id' => 'certificates',
            'heading' => 'Certificates',
            'intro' => 'Numbered for your school. No B-Form or CNIC number is printed.',
            'items' => [
                [
                    'label' => 'Issue',
                    'text' => 'A leaving certificate is only for a student marked Left; you are warned if fees are owed.',
                ],
            ],
        ],
        [
            'id' => 'academic',
            'heading' => 'Academic record',
            'intro' => 'For a student of a class taught in semesters: each published semester\'s courses, grades and GPA, and the CGPA.',
            'tool' => 'semesters',
            'items' => [
                [
                    'label' => 'Transcript',
                    'text' => 'Prints every published semester on your letterhead. A repeated course counts once in CGPA, at its better grade; the other attempt is shown as not counted.',
                ],
            ],
        ],
    ],
];
