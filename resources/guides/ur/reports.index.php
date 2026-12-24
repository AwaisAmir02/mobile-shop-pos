<?php

// Guide (Roman Urdu): the Reports hub and the reports it opens. Labels stay in English, exactly as on screen.
// Each report screen opens this guide at its own section (Guide::SHARED).

return [
    'title' => 'Reports',
    'summary' => 'Har report jo aap khol sakte hain, ek jagah. Sirf woh reports nazar aati hain jo aap ke karobar ki qisam aur aap ki ijazat wali screens se mutalliq hain.',
    'sections' => [
        [
            'id' => 'hub',
            'heading' => 'Report dhoondna',
            'intro' => 'Cards groups mein hain: Sales & profit, Stock & purchasing, phir aap ke karobar ki apni reports (online, services, school ya food), People aur Accounts. Har report mein tareekhein chuni ja sakti hain, aur aksar Export se PDF ya Excel ban sakti hai.',
        ],
        [
            'id' => 'sales',
            'heading' => 'Sales report',
            'intro' => 'Kisi bhi tareekhon ki sales, customer, cashier, payment ke tareeqe, category ya product ke hisaab se, har din ya mahine ke total ke saath.',
            'items' => [
                ['label' => 'Total Outstanding', 'text' => 'Dikhai gayi sales par aaj tak kitna baqi hai. Tareekh ya filter na ho to customers ka saara baqaya.'],
                ['label' => 'Returns', 'text' => 'Is muddat mein wapas liya gaya saman, us din gina jata hai jis din wapas aaya.'],
                ['label' => 'Matching Items', 'text' => 'Category ya product chunne par: sirf un lines ki sale. Baqi totals un poori invoices ke hain jin mein woh lines hain.'],
                ['label' => 'Group by', 'text' => 'Har din ya har mahine ki ek row.'],
            ],
        ],
        [
            'id' => 'purchases',
            'heading' => 'Purchase report',
            'intro' => 'Is muddat mein kya khareeda gaya, vendor, product ya receipt ke hisaab se. Receipt woh lines hain jo ek Stock In par ek saath save hui.',
            'items' => [
                ['label' => 'Paid', 'text' => 'Is muddat ki khareedari par kitna ada ho chuka.'],
                ['label' => 'Owed', 'text' => 'Un par aaj tak kitna baqi hai, debit notes se pehle.'],
                ['label' => 'Returned to Vendors', 'text' => 'Isi muddat mein vendors ko wapas bheja gaya saman, aur us ke baad bachi khareedari.'],
            ],
        ],
        [
            'id' => 'sales-returns',
            'heading' => 'Sales returns',
            'intro' => 'Is muddat ki har wapsi: us ki qeemat kaise di gayi (cash, store credit, exchange ya customer ke baqaye se kam), aur saman stock mein wapas gaya ya write-off hua. Cancelled chun kar cancel ki gayi wapsiyan dekhein; woh kabhi total mein nahi ginti.',
        ],
        [
            'id' => 'stock',
            'heading' => 'Stock in hand',
            'intro' => 'Har product ka aaj ka stock aur us ki qeemat cost par aur bechne ki qeemat par, har category ke total ke saath. Low stock ya Out of stock chun kar dekhein kya mangwana hai. Stock poori shop ka hai, kisi ek branch ka nahi.',
        ],
        [
            'id' => 'stock-movements',
            'heading' => 'Stock movements',
            'intro' => 'Stock ki har tabdeeli: aaya, bika, wapas hua, write-off hua, banaya gaya, recipe mein laga ya adjust hua, har ek apne document ki tareekh par, batch, cost aur darj karne wale ke saath. Ek product chun kar muddat ke shuru aur aakhir ka stock dekhein. Tracking shuru hone se pehle ka stock nahin dikh sakta: report wahan Not available likhti hai.',
            'items' => [
                ['label' => 'Balance After', 'text' => 'Woh row darj hone ke foran baad product ka stock.'],
            ],
        ],
        [
            'id' => 'promotions',
            'heading' => 'Promotions',
            'intro' => 'Is muddat mein istemal hui har promotion: kitni invoices par lagi, un lines ki sale kitni hui, aur kitni chhoot di.',
        ],
        [
            'id' => 'services',
            'heading' => 'Job cards, appointments aur client visits',
            'items' => [
                ['label' => 'Job Cards', 'text' => 'Is muddat mein aaye units: abhi workshop mein, ready, deliver ya cancel, waade ki tareekh se late, parts aur labour ke saath.'],
                ['label' => 'Appointments', 'text' => 'Staff ke hisaab se bookings aur walk-ins: serve hue, nahi aaye (no-show) aur cancel. No-show rate un appointments mein se hai jo khatam ho chuki.'],
                ['label' => 'Client Visits', 'text' => 'Har client ke is muddat ke visits (woh din jab bill par service thi ya check-in hua), services par kharch, aur aakhri baar kab aaya.'],
            ],
        ],
        [
            'id' => 'production',
            'heading' => 'Production',
            'intro' => 'Is muddat mein kya banaya gaya, us ke ingredients ki cost, woh kami jo recipe ko chahiye thi magar stock mein nahi thi, aur kitna bik gaya, write-off hua ya abhi shelf par hai.',
        ],
        [
            'id' => 'catering',
            'heading' => 'Catering events',
            'intro' => 'Is muddat ka har event: bill kitna bana, khane ki cost kitni, munafa kul aur fi mehmaan. Jin events ka bill abhi nahi bana un ke liye rakhe gaye deposits dikhte hain.',
        ],
        [
            'id' => 'staff-utilisation',
            'heading' => 'Staff utilisation',
            'tool' => 'projects',
            'intro' => 'Har active staff member ke liye: woh kitne ghante kaam kar sakte the (kaam ke din guna din ke ghante jo aap chunein, join karne ke din se), Timesheets par kitne ghante likhe, un mein se kitne chargeable the, kitne khali rahe, kin projects par kaam kiya aur un ke kitne tasks abhi khule hain. Chhuttiyan is mein se nahi ghattin.',
        ],
        [
            'id' => 'courier',
            'heading' => 'Parcel report',
            'intro' => 'Deliver aur wapas hue parcels: din, shipper, city ya rider ke hisab se, collect hua COD aur aap ke charges. Rider ki line mein har koshish ginti hai.',
        ],
        [
            'id' => 'courier-network',
            'heading' => 'Network report',
            'intro' => 'Branches wale courier ke liye, sirf head office dekhta hai. By branch: har branch ne kitne book, deliver aur wapas kiye, delivery mein kitne din lagte hain, aur abhi kya der se hai, gum hai ya COD kahan ruka hai. By route: do branches ke darmiyan trips, raaste ke ghante aur gum parcels.',
        ],
    ],
];
