<?php

// Guide (Roman Urdu): Proposals. Labels match the screen exactly.

return [
    'title' => 'Proposals',
    'summary' => 'Likhein ke client ke liye kya kaam karenge aur kitne mein, unhein link bhejein, aur maan jayein to project shuru karein.',
    'sections' => [
        [
            'id' => 'write',
            'heading' => 'Proposal likhna',
            'items' => [
                [
                    'label' => 'New Proposal',
                    'text' => 'Apne kisi client ke liye, ya Someone new: un ka naam likh dein. Naya shakhs clients mein tab aata hai jab aap project shuru karte hain.',
                ],
                [
                    'label' => 'Scope',
                    'text' => 'Kaam ke har hisse ki heading aur tafseel. Jis hisse ki qeemat ho wo milestone ban jata hai jis ka bill banta hai. Sirf likhai ke liye qeemat khali chhor dein, jaise kya shamil nahi.',
                ],
                [
                    'label' => 'Open until',
                    'text' => 'Accept karne ka aakhri din. Is ke baad link khulta hai lekin client accept nahi kar sakta jab tak aap nayi tareekh na dein.',
                ],
            ],
        ],
        [
            'id' => 'accept',
            'heading' => 'Jab client accept kare',
            'items' => [
                [
                    'label' => 'Share on WhatsApp',
                    'text' => 'Private link bhejta hai. Wo proposal parh kar apna poora naam likhte hain aur accept karte hain, login ke baghair. Link copy bhi kar sakte hain.',
                ],
                [
                    'label' => 'Accepted by',
                    'text' => 'Jo naam unhon ne likha, tareekh aur waqt, aur IP address jahan se accept kiya. Accept hone ke baad proposal badla nahi ja sakta.',
                ],
                [
                    'label' => 'Start project',
                    'text' => 'Har qeemat wale hisse ka milestone aur aap ki di hui due date ke saath project bana deta hai.',
                ],
                [
                    'label' => 'Withdraw',
                    'text' => 'Khula proposal wapas le leta hai. Link par likha aata hai ke wapas le liya gaya aur accept nahi ho sakta.',
                ],
            ],
        ],
    ],
];
