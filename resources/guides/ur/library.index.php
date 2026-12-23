<?php

// Guide (Roman Urdu): Library: Issue & Return. Labels match the screen exactly.

return [
    'title' => 'Library: Issue & Return',
    'summary' => 'Students ko kitabein dein, wapas lein, aur late fine lein agar aap ne on kiya ho.',
    'sections' => [
        [
            'id' => 'issue',
            'heading' => 'Kitab dena',
            'items' => [
                [
                    'label' => 'Student',
                    'text' => 'Naam ya roll number se dhoondein. Sirf active students kitab le sakte hain.',
                ],
                [
                    'label' => 'Book number',
                    'text' => 'Kitab par likha accession number. Ya title se kitab dhoondein aur shelf par mojood copy chunein.',
                ],
                [
                    'label' => 'Issue',
                    'text' => 'Due date tak de deta hai. Student apni had se zyada kitabein nahin le sakta.',
                ],
            ],
        ],
        [
            'id' => 'return',
            'heading' => 'Wapas lena',
            'items' => [
                [
                    'label' => 'Take back',
                    'text' => 'Wapsi darj karta hai. Der ho aur fine on ho to fine nazar aata hai aur agle fee voucher par lagta hai. Aap kam kar sakte hain, zyada nahin.',
                ],
                [
                    'label' => 'Renew',
                    'text' => 'Aaj se ek aur muddat, jab tak der na hui ho aur renewals baqi hon.',
                ],
                [
                    'label' => 'Mark lost',
                    'text' => 'Copy shelf se nikal jati hai. Kitab ki qeemat agle voucher par family se le sakte hain.',
                ],
            ],
        ],
    ],
];
