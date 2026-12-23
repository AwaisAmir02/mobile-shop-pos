<?php

// Guide: Members. Labels match the screen exactly.

return [
    'title' => 'Members',
    'summary' => 'Who holds a membership or package, where they stand today and what they owe.',
    'sections' => [
        [
            'id' => 'members',
            'heading' => 'Members',
            'intro' => 'Filter by standing.',
            'items' => [
                [
                    'label' => 'Renew',
                    'text' => 'Opens New Sale with the same membership; it carries on from the day the current one ends.',
                ],
                [
                    'label' => 'Freeze',
                    'text' => 'Pauses a membership; its end moves out by the same days.',
                ],
                [
                    'label' => 'Auto-renew',
                    'text' => 'With Safepay connected and the membership\'s Safepay plan ID set: a link for the member to approve renewing by card. Safepay charges it each time and the renewal bill is made here; a member renewing this way gets no renewal reminder.',
                ],
                [
                    'label' => 'To device',
                    'text' => 'Gives the member a number and sends them to the fingerprint device.',
                ],
            ],
        ],
    ],
];
