<?php

// Guide: Library: Books. Labels match the screen exactly.

return [
    'title' => 'Library: Books',
    'summary' => 'Your catalogue: each title with its copies and their numbers.',
    'sections' => [
        [
            'id' => 'books',
            'heading' => 'Books and copies',
            'items' => [
                [
                    'label' => 'Add Book',
                    'text' => 'Title, author and the rest, and how many copies. Each copy gets the next number; write it in the book.',
                ],
                [
                    'label' => 'Copies',
                    'text' => 'See every copy and whether it is on the shelf, out or lost. Add copies here.',
                ],
                [
                    'label' => 'Withdraw',
                    'text' => 'A worn-out or given-away copy. Its old loans are kept.',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'Deletes a book never lent. One that was lent is put away instead, so its history stays.',
                ],
            ],
        ],
    ],
];
