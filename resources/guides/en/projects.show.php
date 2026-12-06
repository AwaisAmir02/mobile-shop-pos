<?php

// Guide: Project. Labels match the screen exactly.

return [
    'title' => 'Project',
    'summary' => 'Its milestones, what has been billed, and what is still owed on those invoices.',
    'sections' => [
        [
            'id' => 'milestones',
            'heading' => 'Milestones',
            'items' => [
                [
                    'label' => 'Bill',
                    'text' => 'Makes an invoice for that milestone with your sales tax, unpaid. It is paid like any invoice; cancelling it lets you bill the milestone again.',
                ],
                [
                    'label' => 'Change milestones',
                    'text' => 'Changes or adds the milestones not billed yet. Billed ones stay as they were billed.',
                ],
                [
                    'label' => 'Completed',
                    'text' => 'Closes the project. Milestones not billed by then stay unbilled.',
                ],
                [
                    'label' => "Today's rate",
                    'text' => 'A project billed in a foreign currency: the rupees for one unit on the day. The next milestone billed is booked at it, with no sales tax (an export of services). A payment in the currency on its invoice keeps the rupee difference as an exchange gain or loss.',
                ],
            ],
        ],
        [
            'id' => 'profit',
            'heading' => 'Profit',
            'items' => [
                [
                    'label' => 'Profit',
                    'text' => 'What its milestones billed, in rupees before sales tax, less the hours logged on Timesheets at the cost of each hour and the expenses tagged to the project.',
                ],
            ],
        ],
    ],
];
