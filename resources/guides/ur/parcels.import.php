<?php

// Guide (Roman Urdu): Upload Parcels. Labels match the screen exactly.

return [
    'title' => 'Upload Parcels',
    'summary' => 'Shipper ki poori file ek saath book karein.',
    'sections' => [
        [
            'id' => 'upload',
            'heading' => 'Upload',
            'items' => [
                [
                    'label' => 'Download Template',
                    'text' => 'File ke zaroori columns. Shipper ki apni export bhi aksar chalti hai agar headings milti julti hon.',
                ],
                [
                    'label' => 'Book Parcels',
                    'text' => 'Har theek row book hoti hai. Masle wali rows wajah ke saath dikhai jati hain aur chor di jati hain.',
                ],
                [
                    'label' => 'Order number',
                    'text' => 'Jis row ka order number us shipper ke liye pichle 30 din mein book ho chuka ho woh chor di jati hai, is liye theek ki hui file dobara bhej sakte hain.',
                ],
            ],
        ],
    ],
];
