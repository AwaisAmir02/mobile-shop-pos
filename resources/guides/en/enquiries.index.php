<?php

// Guide: Enquiries. Labels match the screen exactly.

return [
    'title' => 'Enquiries',
    'summary' => 'Write down everyone who asks before buying, follow them up on the day you set, and mark each one won or lost.',
    'sections' => [
        [
            'id' => 'record',
            'heading' => 'Writing one down',
            'items' => [
                [
                    'label' => 'New Enquiry',
                    'text' => 'Their name and phone, what they asked about and how they reached you. No customer is made yet.',
                ],
                [
                    'label' => 'Online admission form',
                    'text' => "Schools and academies: turn it on and share the link. Each form a parent sends is a new enquiry here, due today. New link stops the old one.",
                ],
                [
                    'label' => 'Follow-up by',
                    'text' => 'Who calls them back, and on which day. Follow-ups due today or earlier show under Due and as a number on the menu.',
                ],
            ],
        ],
        [
            'id' => 'follow',
            'heading' => 'Following up',
            'items' => [
                [
                    'label' => 'Follow up',
                    'text' => 'Write what was said and the next date. Every follow-up is kept, so the next person can read the whole story.',
                ],
                [
                    'label' => 'Lost',
                    'text' => 'They said no or stopped replying. Give the reason. If they come back, Reopen it.',
                ],
            ],
        ],
        [
            'id' => 'won',
            'heading' => 'When they say yes',
            'items' => [
                [
                    'label' => 'Make quotation',
                    'text' => 'For a company: they become a customer and the quotation form opens for them. Saving the quotation marks the enquiry won.',
                ],
                [
                    'label' => 'Make proposal',
                    'text' => 'Agencies: write a proposal and send its link. The enquiry stays open, and is marked won when they accept it online.',
                ],
                [
                    'label' => 'Admit student',
                    'text' => 'For a school or academy: the admission form opens with the parent filled in. Admitting the child marks it won.',
                ],
                [
                    'label' => 'Add to a route',
                    'text' => 'For a distributor: the shop becomes a customer, last on the route you choose.',
                ],
                [
                    'label' => 'Sell membership',
                    'text' => 'For a gym or trainer: the register opens with them as the customer. The membership on that bill marks it won.',
                ],
            ],
        ],
    ],
];
