<?php

// Guide: Proposals. Labels match the screen exactly.

return [
    'title' => 'Proposals',
    'summary' => 'Write what you will do for a client and for how much, send them a link, and start the project once they accept.',
    'sections' => [
        [
            'id' => 'write',
            'heading' => 'Writing a proposal',
            'items' => [
                [
                    'label' => 'New Proposal',
                    'text' => 'For one of your clients, or Someone new: type their name. Someone new joins your clients only when you start the project.',
                ],
                [
                    'label' => 'Scope',
                    'text' => 'A heading and text for each part of the work. A section with a price becomes a milestone you bill. Leave the price blank for text only, like what isn\'t included.',
                ],
                [
                    'label' => 'Open until',
                    'text' => 'The last day it can be accepted. After that the link still opens, but the client can\'t accept until you set a later date.',
                ],
            ],
        ],
        [
            'id' => 'accept',
            'heading' => 'When the client accepts',
            'items' => [
                [
                    'label' => 'Share on WhatsApp',
                    'text' => 'Sends the private link. They read the proposal, type their full name and accept, with no login. You can also copy the link.',
                ],
                [
                    'label' => 'Accepted by',
                    'text' => 'The name they typed, the date and time, and the IP address they accepted from. An accepted proposal can\'t be changed.',
                ],
                [
                    'label' => 'Start project',
                    'text' => 'Makes the project with a milestone for each priced section and the due date you gave.',
                ],
                [
                    'label' => 'Withdraw',
                    'text' => 'Takes back an open proposal. The link says it was withdrawn and can\'t be accepted.',
                ],
            ],
        ],
    ],
];
