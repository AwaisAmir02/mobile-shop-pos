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
                    'text' => 'Changes, adds or removes the milestones not billed yet. Billed ones stay as they were billed, and hours logged on a milestone stay on it.',
                ],
                [
                    'label' => 'Received',
                    'text' => 'What the client has paid on the project\'s invoices, sales tax included. Income tax the client withheld is shown beside it, not counted as received.',
                ],
                [
                    'label' => 'Tasks',
                    'text' => 'How many tasks are done and how many are late, with a link to the board. Shows when your plan has the task board.',
                ],
                [
                    'label' => 'Team',
                    'text' => 'Who works on the project. A role set to "Only their own projects" in Settings sees only the projects its people are on.',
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
            'id' => 'hours',
            'heading' => 'Hourly billing',
            'items' => [
                [
                    'label' => 'Set an hourly rate',
                    'text' => 'Off unless you set a rate. Then hours logged on the project can be billed, beside its milestones. Hours on a milestone are part of its price and stay out.',
                ],
                [
                    'label' => 'Bill hours',
                    'text' => 'Tick the hours to bill; they go on one invoice. Nothing is billed by itself. Cancelling the invoice lets you bill them again.',
                ],
                [
                    'label' => "Don't charge these",
                    'text' => 'The ticked hours are never billed but still count as what the project cost. Put back brings one back.',
                ],
            ],
        ],
        [
            'id' => 'deliverables',
            'heading' => 'Deliverables',
            'items' => [
                [
                    'label' => 'Add deliverable',
                    'text' => 'A file up to 25 MB or a link, for one milestone or the whole project. Files are private: only people who can open the project can download them.',
                ],
                [
                    'label' => 'Add a new version',
                    'text' => 'When the work changes. Older versions, and what the client said about each, stay in the history.',
                ],
                [
                    'label' => 'Approved',
                    'text' => 'The client said yes. Record it here with who answered. Needs Sales access, since it can let a milestone be billed.',
                ],
                [
                    'label' => 'Changes requested',
                    'text' => 'Write what the client wants changed, then add a new version when it is done.',
                ],
                [
                    'label' => 'Wait for the client’s approval',
                    'text' => 'Off unless you turn it on for this project. A milestone can then be billed only once everything handed over on it is approved. With nothing on it, press Client approved on the milestone. You still press Bill yourself.',
                ],
                [
                    'label' => 'Client portal',
                    'text' => 'With the client portal, someone at the client signs in and answers here themselves. Add their login on the client\'s page. They see each file, link and note as soon as you add it.',
                ],
                [
                    'label' => 'Files kept 12 months',
                    'text' => 'After a project is completed or cancelled its files are kept for 12 months, then removed. We email the owner about 30 days before. Links and approvals stay.',
                ],
            ],
        ],
        [
            'id' => 'profit',
            'heading' => 'Profit',
            'items' => [
                [
                    'label' => 'Profit',
                    'text' => 'What its milestones and hours billed, in rupees before sales tax, less the hours logged on Timesheets at the cost of each hour and the expenses tagged to the project. What staff time cost, and the profit, show only to people with Payroll access.',
                ],
            ],
        ],
    ],
];
