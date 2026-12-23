<?php

// Guide: Library: Issue & Return. Labels match the screen exactly.

return [
    'title' => 'Library: Issue & Return',
    'summary' => 'Lend books to students, take them back, and charge late fines if you have switched them on.',
    'sections' => [
        [
            'id' => 'issue',
            'heading' => 'Lending a book',
            'items' => [
                [
                    'label' => 'Student',
                    'text' => 'Search by name or roll number. Only active students can borrow.',
                ],
                [
                    'label' => 'Book number',
                    'text' => 'The accession number written in the book. Or find the book by title and pick a copy on the shelf.',
                ],
                [
                    'label' => 'Issue',
                    'text' => 'Lends it until the due date. A student cannot go over the books a student may have.',
                ],
            ],
        ],
        [
            'id' => 'return',
            'heading' => 'Taking it back',
            'items' => [
                [
                    'label' => 'Take back',
                    'text' => "Records the return. If it is late and fines are on, the fine shows and goes on the family's next fee voucher. You can lower it, not raise it.",
                ],
                [
                    'label' => 'Renew',
                    'text' => 'Gives the book another loan period from today, while it is not late and renewals are left.',
                ],
                [
                    'label' => 'Mark lost',
                    'text' => "The copy leaves the shelf. You can charge the family the book's price on their next voucher.",
                ],
            ],
        ],
    ],
];
