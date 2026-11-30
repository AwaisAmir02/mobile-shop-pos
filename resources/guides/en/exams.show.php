<?php

// Guide: Exam. Labels match the screen exactly.

return [
    'title' => 'Exam',
    'summary' => 'Papers, marks and results of one exam.',
    'sections' => [
        [
            'id' => 'marks',
            'heading' => 'Marks',
            'intro' => 'Choose a paper and section, type the marks, and save. Type A for absent.',
            'items' => [
                [
                    'label' => 'Save marks',
                    'text' => 'Marks above the paper\'s total are refused. A teacher limited to their own classes marks only their subjects.',
                ],
            ],
        ],
        [
            'id' => 'results',
            'heading' => 'Results',
            'intro' => 'Failing any one paper fails the result. Position is within the section; ties share a place.',
            'items' => [
                [
                    'label' => 'Publish results',
                    'text' => 'Parents see results behind the code sent to their phone. On plans with Automatic exam results, each family is sent its child\'s result on WhatsApp.',
                ],
                [
                    'label' => 'Send results',
                    'text' => 'Sends each family not sent yet, through your WhatsApp.',
                ],
                [
                    'label' => 'Print report cards',
                    'text' => 'A parent copy and a school copy for each student of the section.',
                ],
            ],
        ],
    ],
];
