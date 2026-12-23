<?php

// Guide: Homework Diary. Labels match the screen exactly.

return [
    'title' => 'Homework Diary',
    'summary' => "Each day's homework for a section, one line per subject, sent to parents on WhatsApp.",
    'sections' => [
        [
            'id' => 'write',
            'heading' => 'Writing the diary',
            'items' => [
                [
                    'label' => 'Section',
                    'text' => 'The class section the diary is for. Teachers who only see their own classes get only those.',
                ],
                [
                    'label' => 'Day',
                    'text' => 'The day the homework is set. Use the arrows to go back or forward a day.',
                ],
                [
                    'label' => 'Add homework',
                    'text' => 'A subject, what is due and by when, and an optional note for parents. A teacher writes only their own subjects, unless they are the class teacher.',
                ],
            ],
        ],
        [
            'id' => 'send',
            'heading' => 'Sending it',
            'items' => [
                [
                    'label' => 'Send to parents',
                    'text' => "One WhatsApp message per child with the day's subjects and their parent link. A child is sent once per day; lines added later show on the link only.",
                ],
            ],
        ],
    ],
];
