<?php

// Guide (Roman Urdu): Homework Diary. Labels match the screen exactly.

return [
    'title' => 'Homework Diary',
    'summary' => 'Har section ka roz ka homework, har subject ki ek line, WhatsApp par walidain ko.',
    'sections' => [
        [
            'id' => 'write',
            'heading' => 'Diary likhna',
            'items' => [
                [
                    'label' => 'Section',
                    'text' => 'Jis section ki diary hai. Jo teachers sirf apni classes dekhte hain unhein sirf woh milti hain.',
                ],
                [
                    'label' => 'Day',
                    'text' => 'Jis din homework diya gaya. Teer se ek din peeche ya aage jayein.',
                ],
                [
                    'label' => 'Add homework',
                    'text' => 'Subject, kya karna hai aur kab tak, aur walidain ke liye note (agar chahein). Teacher sirf apne subjects likhta hai, class teacher sab.',
                ],
            ],
        ],
        [
            'id' => 'send',
            'heading' => 'Bhejna',
            'items' => [
                [
                    'label' => 'Send to parents',
                    'text' => 'Har bachay ke walidain ko ek WhatsApp, din ke subjects aur un ka link. Ek din mein ek hi dafa; baad mein dali line sirf link par nazar aati hai.',
                ],
            ],
        ],
    ],
];
