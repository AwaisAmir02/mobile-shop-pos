<?php

namespace App\Services\WhatsApp;

class TemplateLibrary
{
    public const VERSION = 'v1';

    public static function definitions(): array
    {
        return [
            'order_update' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Update on your order {{1}} from {{2}}: {{3}}',
                    'ur' => '{{2}} se aapke order {{1}} ki update: {{3}}',
                ],
                'examples' => ['WA-00012', 'Ali Mobiles', 'Your order is out for delivery.'],
            ],
            // Health group (HealthAlerts): the clinic and the time only, never a doctor, a test or a result.
            'health_appointment_reminder' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Hi {{1}}, a reminder of your appointment at {{2}} on {{3}}. Reply to this message if you need to change it.',
                    'ur' => 'Assalam o Alaikum {{1}}, {{2}} mein aapki appointment {{3}} ko hai. Waqt badalna ho to isi message ka jawab dein.',
                ],
                'examples' => ['Asad', 'City Clinic', 'Sat 29 Nov at 4:00 PM'],
            ],
            'health_record_ready' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Hi {{1}}, a new record from {{2}} is ready. You can open it here with a code sent to your phone: {{3}}',
                    'ur' => 'Assalam o Alaikum {{1}}, {{2}} se ek naya record tayyar hai. Aap ke phone par aane wale code se yahan khol sakte hain: {{3}}',
                ],
                'examples' => ['Asad', 'City Clinic', 'https://hisabokitab.pk/k/abc123'],
            ],
            'repair_ready' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Hi {{1}}, your {{2}} repair ({{3}}) at {{4}} is ready for pickup. {{5}}',
                    'ur' => 'Assalam o Alaikum {{1}}, {{4}} par aapka {{2}} repair ({{3}}) tayyar hai, aa kar le jayein. {{5}}',
                ],
                'examples' => ['Ahmed', 'Mobile', 'REP-00041', 'Ali Mobiles', 'Amount remaining: Rs 1,200.'],
            ],
            'payment_reminder' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => "Hi {{1}}, a friendly reminder from {{2}} about your pending balance: {{3}}.\n\nTotal due: Rs {{4}}\n\nIf you have already paid, please ignore this message. Thank you!",
                    'ur' => "Assalam o Alaikum {{1}}, {{2}} ki taraf se aapke baaki hisaab ki yaad dehani: {{3}}.\n\nKul baaki: Rs {{4}}\n\nAgar pehle hi ada kar chuke hain to is message ko nazar andaz karein. Shukriya!",
                ],
                'examples' => ['Bilal', 'Ali Mobiles', 'You bought iPhone 13 (INV-00012) - Rs 5,000 remaining; Udhaar - Rs 2,000 remaining', '7,000'],
            ],
            // The reminder with the customer's own ledger link ({{5}}). A separate template so the
            // approved one above keeps working until Meta approves this one.
            'payment_reminder_link' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => "Hi {{1}}, a friendly reminder from {{2}} about your pending balance: {{3}}.\n\nTotal due: Rs {{4}}\n\nSee your account and pay here: {{5}}\n\nIf you have already paid, please ignore this message. Thank you!",
                    'ur' => "Assalam o Alaikum {{1}}, {{2}} ki taraf se aapke baaki hisaab ki yaad dehani: {{3}}.\n\nKul baaki: Rs {{4}}\n\nApna hisaab dekhein aur yahan ada karein: {{5}}\n\nAgar pehle hi ada kar chuke hain to is message ko nazar andaz karein. Shukriya!",
                ],
                'examples' => ['Bilal', 'Ali Mobiles', 'You bought iPhone 13 (INV-00012) - Rs 5,000 remaining; Udhaar - Rs 2,000 remaining', '7,000', 'https://hisabokitab.com/k/Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4z'],
            ],
            'restock_alert' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Good news! {{1}} is back in stock at {{2}} for Rs {{3}}. Reply HI to order on WhatsApp.',
                    'ur' => 'Khushkhabri! {{1}} {{2}} par wapas stock mein aa gaya hai, Rs {{3}}. Order ke liye HI likhein.',
                ],
                'examples' => ['Samsung 25W Charger', 'Ali Mobiles', '2,500'],
            ],
            'review_request' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Hi {{1}}, thank you for your order {{2}} from {{3}}! How was your experience?',
                    'ur' => 'Assalam o Alaikum {{1}}, {{3}} se order {{2}} karne ka shukriya! Aapka tajurba kaisa raha?',
                ],
                'examples' => ['Sana', 'WA-00012', 'Ali Mobiles'],
                'buttons' => [
                    'en' => ['Excellent', 'Good', 'Not happy'],
                    'ur' => ['Zabardast', 'Acha', 'Khush nahi'],
                ],
                'button_payloads' => ['rate:5', 'rate:4', 'rate:2'],
            ],
            // Services group: sent automatically by services:reminders (ServiceReminders).
            'appointment_reminder' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Hi {{1}}, a reminder of your appointment at {{2}} on {{3}} for {{4}}. Reply to this message if you need to change it.',
                    'ur' => 'Assalam o Alaikum {{1}}, {{2}} par aapki appointment {{3}} ko hai: {{4}}. Waqt badalna ho to isi message ka jawab dein.',
                ],
                'examples' => ['Hina', 'Glow Salon', 'Sat 29 Nov at 4:00 PM', 'Haircut, Facial'],
            ],
            'membership_renewal' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Hi {{1}}, your {{2}} at {{3}} ends on {{4}}. Renew at the counter to keep it running. Thank you!',
                    'ur' => 'Assalam o Alaikum {{1}}, {{3}} par aapki {{2}} {{4}} ko khatam ho rahi hai. Jari rakhne ke liye counter par renew karwa lein. Shukriya!',
                ],
                'examples' => ['Bilal', 'Monthly membership', 'Iron Gym', '30 Nov 2026'],
            ],
            'service_due' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Hi {{1}}, your {{2}} is due for its next service at {{3}} ({{4}}). Reply to book a time. Thank you!',
                    'ur' => 'Assalam o Alaikum {{1}}, aapke {{2}} ki agli service {{3}} par due hai ({{4}}). Waqt lene ke liye jawab dein. Shukriya!',
                ],
                'examples' => ['Ahmed', 'Honda CD70 (LEB-1234)', 'Khan Autos', 'due 1 Dec 2026'],
            ],
            // Salon / gym booking page: a full time freed up for the first person on its waitlist (Waitlist::offerNext).
            'waitlist_opening' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Hi {{1}}, a place has opened at {{2}} for {{3}} on {{4}}. It is held for you for a short while. Book it here: {{5}}',
                    'ur' => 'Assalam o Alaikum {{1}}, {{2}} par {{3}} ke liye {{4}} ko jagah khali hui hai. Thori der ke liye aap ke liye rakhi hai. Yahan book karein: {{5}}',
                ],
                'examples' => ['Hina', 'Glow Salon', 'Yoga class', 'Sat 29 Nov at 7:00 AM', 'https://hisabokitab.pk/b/abc123/w/def456'],
            ],
            // Education group: sent automatically by school:alerts (SchoolAlerts).
            'absence_alert' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => 'Assalam o Alaikum {{1}}, {{2}} was marked absent at {{3}} today ({{4}}). If you did not expect this, please contact the school.',
                    'ur' => 'Assalam o Alaikum {{1}}, {{2}} aaj ({{4}}) {{3}} mein ghair hazir thay. Agar aap ko is ka ilm nahin tha to baraye meharbani school se rabta karein.',
                ],
                'examples' => ['Bilal Ahmed', 'Ayesha', 'Bright Future School', 'Mon 1 Dec'],
            ],
            // A new fee voucher, and the same as a reminder shortly before its due date.
            'fee_voucher' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => "Assalam o Alaikum {{1}}, {{2}}: {{3}}.

Amount due: Rs {{4}}, by {{5}}.

See it and pay here: {{6}}

If you have already paid, please ignore this message. Thank you!",
                    'ur' => "Assalam o Alaikum {{1}}, {{2}}: {{3}}.

Baaki raqam: Rs {{4}}, {{5}} tak.

Yahan dekhein aur ada karein: {{6}}

Agar pehle hi ada kar chuke hain to is message ko nazar andaz karein. Shukriya!",
                ],
                'examples' => ['Bilal Ahmed', 'Bright Future School', 'December 2026 fee voucher FV-000123 for Ayesha, Ali', '7,500', '10 Dec 2026', 'https://hisabokitab.com/k/Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4z'],
            ],
            // A child's exam result (Education P2). The link opens the family's page; the report card needs the code sent to their phone.
            'exam_result' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => "Assalam o Alaikum {{1}}, {{2}}'s {{3}} result: {{4}}/{{5}} ({{6}}%), position {{7}}. Report card: {{8}}",
                    'ur' => 'Assalam o Alaikum {{1}}, {{2}} ka {{3}} result: {{4}}/{{5}} ({{6}}%), position {{7}}. Report card: {{8}}',
                ],
                'examples' => ['Bilal Ahmed', 'Ayesha', 'Mid-term 2026', '412', '500', '82.4', '3rd', 'https://hisabokitab.com/k/Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4z'],
            ],
            'homework_diary' => [
                'category' => 'UTILITY',
                'body' => [
                    'en' => "Assalam o Alaikum {{1}}, {{2}}'s homework diary for {{3}} is ready: {{4}}. Read it here: {{5}}",
                    'ur' => 'Assalam o Alaikum {{1}}, {{2}} ki {{3}} ki homework diary tayyar hai: {{4}}. Yahan parhein: {{5}}',
                ],
                'examples' => ['Bilal Ahmed', 'Ayesha', 'Mon 4 Jan', 'Maths, English and Urdu', 'https://hisabokitab.com/k/Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4z'],
            ],
        ];
    }

    public static function name(string $key): string
    {
        return 'hok_'.$key.'_'.self::VERSION;
    }

    public static function definition(string $key): array
    {
        return self::definitions()[$key] ?? throw new \InvalidArgumentException("Unknown template {$key}");
    }

    public static function createPayload(string $key, string $language): array
    {
        $definition = self::definition($key);

        $components = [[
            'type' => 'BODY',
            'text' => $definition['body'][$language],
            'example' => ['body_text' => [$definition['examples']]],
        ]];

        if (isset($definition['buttons'][$language])) {
            $components[] = [
                'type' => 'BUTTONS',
                'buttons' => array_map(fn (string $text) => ['type' => 'QUICK_REPLY', 'text' => $text], $definition['buttons'][$language]),
            ];
        }

        return [
            'name' => self::name($key),
            'language' => $language,
            'category' => $definition['category'],
            'components' => $components,
        ];
    }

    public static function sanitizeParam(string $value): string
    {
        $value = preg_replace('/[\r\n\t]+/', ' ', $value);
        $value = preg_replace('/ {4,}/', '   ', $value);

        return mb_substr(trim($value) !== '' ? trim($value) : '-', 0, 1000);
    }
}
