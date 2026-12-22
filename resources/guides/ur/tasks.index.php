<?php

// Guide (Roman Urdu): Tasks. Labels match the screen exactly.

return [
    'title' => 'Tasks',
    'summary' => 'Har project par kya karna hai, kaun karega aur kab tak.',
    'sections' => [
        [
            'id' => 'views',
            'heading' => 'Teen tarah se dekhein',
            'items' => [
                [
                    'label' => 'List',
                    'text' => 'Aap ke active projects ke saare tasks, jo pehle due hai woh upar. Project, shakhs ya status chun kar kam karein. Khatam shuda project ke tasks us project ke page se khulte hain.',
                ],
                [
                    'label' => 'Board',
                    'text' => 'To do, In progress aur Done ka ek ek column. Card ko doosre column mein kheench lein, ya us ke menu se move karein.',
                ],
                [
                    'label' => 'My tasks',
                    'text' => 'Sirf woh tasks jo aap ko diye gaye. Aap ka login Staff par aap ke staff record se juda hona chahiye.',
                ],
            ],
        ],
        [
            'id' => 'task',
            'heading' => 'Ek task',
            'items' => [
                [
                    'label' => 'New Task',
                    'text' => 'Likhein kya karna hai aur kis project par. Kaun karega, due date aur details baad mein bhi ho sakti hain.',
                ],
                [
                    'label' => 'Who',
                    'text' => 'Aap ke staff mein se koi. Woh project ki team mein aa jata hai, taake sirf apne projects dekhne wala role bhi yeh project dekh sake.',
                ],
                [
                    'label' => 'Log hours',
                    'text' => 'Timesheets kholta hai, yeh task pehle se chuna hua.',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'Jis ne task banaya, aur jis ke paas Sales access hai. Us par likhe ghante project par rehte hain.',
                ],
            ],
        ],
    ],
];
