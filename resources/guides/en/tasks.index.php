<?php

// Guide: Tasks. Labels match the screen exactly.

return [
    'title' => 'Tasks',
    'summary' => 'What needs doing on each project, who does it and by when.',
    'sections' => [
        [
            'id' => 'views',
            'heading' => 'The three views',
            'items' => [
                [
                    'label' => 'List',
                    'text' => 'Every task on your active projects, soonest due first. Choose a project, a person or a status to narrow it. Tasks of a finished project open from that project\'s page.',
                ],
                [
                    'label' => 'Board',
                    'text' => 'A column each for To do, In progress and Done. Drag a card to another column, or move it from its menu.',
                ],
                [
                    'label' => 'My tasks',
                    'text' => 'Only the tasks given to you. Your login must be linked to your staff record, on Staff.',
                ],
            ],
        ],
        [
            'id' => 'task',
            'heading' => 'A task',
            'items' => [
                [
                    'label' => 'New Task',
                    'text' => 'Say what needs doing and on which project. Who, the due date and the details can wait.',
                ],
                [
                    'label' => 'Who',
                    'text' => 'Someone from your staff. They join the project\'s team, so they can see the project even if their role shows only their own projects.',
                ],
                [
                    'label' => 'Log hours',
                    'text' => 'Opens Timesheets with this task chosen.',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'For the person who added the task, and anyone with Sales access. Hours logged on it stay on the project.',
                ],
            ],
        ],
    ],
];
