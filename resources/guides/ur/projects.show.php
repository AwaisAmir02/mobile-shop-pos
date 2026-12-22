<?php

// Guide (Roman Urdu): Project. Labels match the screen exactly.

return [
    'title' => 'Project',
    'summary' => 'Is ke milestones, kitna bill hua, aur un invoices par kitna baqi hai.',
    'sections' => [
        [
            'id' => 'milestones',
            'heading' => 'Milestones',
            'items' => [
                [
                    'label' => 'Bill',
                    'text' => 'Us milestone ki invoice sales tax ke saath banata hai, baghair payment. Aam invoice ki tarah ada hoti hai; cancel karne par milestone dobara bill ho sakta hai.',
                ],
                [
                    'label' => 'Change milestones',
                    'text' => 'Jo milestones abhi bill nahin hue unhein badalta, barhata ya hatata hai. Bill shuda waise hi rehte hain, aur milestone par likhe ghante usi par rehte hain.',
                ],
                [
                    'label' => 'Received',
                    'text' => 'Client ne project ki invoices par kitna ada kiya, sales tax samait. Client ka kaata hua income tax saath mein alag dikhta hai, received mein nahin ginta.',
                ],
                [
                    'label' => 'Tasks',
                    'text' => 'Kitne tasks ho gaye aur kitne late hain, aur board ka link. Tab dikhta hai jab aap ke plan mein task board ho.',
                ],
                [
                    'label' => 'Team',
                    'text' => 'Project par kaun kaam karta hai. Settings mein "Only their own projects" wala role sirf wohi projects dekhta hai jin ki team mein us ke log hain.',
                ],
                [
                    'label' => 'Completed',
                    'text' => 'Project band karta hai. Jo milestones tab tak bill nahin hue woh waise hi rehte hain.',
                ],
                [
                    'label' => "Today's rate",
                    'text' => 'Bairooni currency wala project: us din ek unit ke rupay. Agla milestone isi par bill hota hai, sales tax ke baghair (services ki export). Invoice par currency mein payment ka rupay ka farq exchange gain ya loss ban jata hai.',
                ],
            ],
        ],
        [
            'id' => 'hours',
            'heading' => 'Ghanton ka bill',
            'items' => [
                [
                    'label' => 'Set an hourly rate',
                    'text' => 'Band rehta hai jab tak aap rate na rakhein. Phir project par likhe ghante milestones ke saath saath bill ho sakte hain. Milestone wale ghante us ki qeemat mein shamil hain, is mein nahin aate.',
                ],
                [
                    'label' => 'Bill hours',
                    'text' => 'Jo ghante bill karne hain un par tick karein; sab ek invoice par jate hain. Khud ba khud kuch bill nahin hota. Invoice cancel karne par dobara bill ho sakte hain.',
                ],
                [
                    'label' => "Don't charge these",
                    'text' => 'Tick wale ghante kabhi bill nahin hote magar project ki cost mein ginte hain. Put back se wapas aa jate hain.',
                ],
            ],
        ],
        [
            'id' => 'deliverables',
            'heading' => 'Deliverables',
            'items' => [
                [
                    'label' => 'Add deliverable',
                    'text' => '25 MB tak ki file ya link, ek milestone ya poore project ke liye. Files private hain: sirf wohi download kar sakte hain jo project khol sakte hain.',
                ],
                [
                    'label' => 'Add a new version',
                    'text' => 'Jab kaam badle. Purane versions, aur har ek par client ka jawab, history mein rehte hain.',
                ],
                [
                    'label' => 'Approved',
                    'text' => 'Client ne haan kar di. Kis ne jawab diya, yahan likhein. Is ke liye Sales access chahiye, kyunke is se milestone bill ho sakta hai.',
                ],
                [
                    'label' => 'Changes requested',
                    'text' => 'Likhein ke client kya badalwana chahta hai, phir kaam ho jaye to naya version dalein.',
                ],
                [
                    'label' => 'Wait for the client’s approval',
                    'text' => 'Band rehta hai jab tak aap is project par on na karein. Phir milestone tab hi bill hota hai jab us par di hui har cheez approve ho. Kuch na diya ho to milestone par Client approved dabayein. Bill aap khud hi dabate hain.',
                ],
                [
                    'label' => 'Client portal',
                    'text' => 'Client portal ke saath client khud sign in kar ke jawab deta hai. Login client ke page par banayein. Har file, link aur note dalte hi unhein dikh jata hai.',
                ],
                [
                    'label' => 'Files kept 12 months',
                    'text' => 'Project complete ya cancel hone ke baad files 12 mahine rehti hain, phir hata di jati hain. Taqreeban 30 din pehle owner ko email jati hai. Links aur approvals rehte hain.',
                ],
            ],
        ],
        [
            'id' => 'profit',
            'heading' => 'Profit',
            'items' => [
                [
                    'label' => 'Profit',
                    'text' => 'Milestones aur ghanton ka bill (rupay, sales tax se pehle), minus Timesheets par likhe ghante har ghante ki cost par aur project par lage expenses. Staff ke waqt ki cost aur profit sirf Payroll access walon ko dikhte hain.',
                ],
            ],
        ],
    ],
];
