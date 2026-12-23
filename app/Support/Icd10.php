<?php

namespace App\Support;

/**
 * ICD-10 diagnosis codes for a visit or an admission: the coded field kept
 * unencrypted so diagnoses can be searched and counted, beside the doctor's
 * own encrypted note.
 *
 * Not the full classification: WHO's list is ~14,000 codes and its terms of
 * reuse inside software are WHO's to grant, so it isn't bundled. COMMON is a
 * short list of codes seen often in Pakistani OPDs, with short names written
 * here, for the picker; any code in the ICD-10 format is accepted as typed.
 */
final class Icd10
{
    /** @var array<string, string> code => short name */
    public const COMMON = [
        'A01.0' => 'Typhoid fever',
        'A09' => 'Gastroenteritis / diarrhoea, infectious',
        'A15.0' => 'Tuberculosis of lung',
        'A90' => 'Dengue fever',
        'A91' => 'Dengue haemorrhagic fever',
        'B15.9' => 'Hepatitis A',
        'B16.9' => 'Hepatitis B, acute',
        'B18.1' => 'Hepatitis B, chronic',
        'B18.2' => 'Hepatitis C, chronic',
        'B34.9' => 'Viral infection',
        'B54' => 'Malaria',
        'B82.9' => 'Intestinal worms',
        'B86' => 'Scabies',
        'D50.9' => 'Iron deficiency anaemia',
        'D64.9' => 'Anaemia',
        'E03.9' => 'Hypothyroidism',
        'E05.9' => 'Hyperthyroidism',
        'E11.9' => 'Type 2 diabetes',
        'E10.9' => 'Type 1 diabetes',
        'E55.9' => 'Vitamin D deficiency',
        'E66.9' => 'Obesity',
        'E78.5' => 'High cholesterol / lipids',
        'E86' => 'Dehydration',
        'F32.9' => 'Depression',
        'F41.9' => 'Anxiety',
        'G43.9' => 'Migraine',
        'G44.2' => 'Tension headache',
        'G40.9' => 'Epilepsy',
        'H10.9' => 'Conjunctivitis',
        'H66.9' => 'Otitis media (ear infection)',
        'I10' => 'Hypertension',
        'I20.9' => 'Angina',
        'I21.9' => 'Heart attack (acute MI)',
        'I50.9' => 'Heart failure',
        'I63.9' => 'Stroke (infarction)',
        'J00' => 'Common cold',
        'J02.9' => 'Sore throat (pharyngitis)',
        'J03.9' => 'Tonsillitis',
        'J01.9' => 'Sinusitis, acute',
        'J06.9' => 'Upper respiratory infection',
        'J11.1' => 'Influenza',
        'J18.9' => 'Pneumonia',
        'J20.9' => 'Bronchitis, acute',
        'J30.4' => 'Allergic rhinitis',
        'J44.9' => 'COPD',
        'J45.9' => 'Asthma',
        'K21.9' => 'Acid reflux (GERD)',
        'K29.7' => 'Gastritis',
        'K30' => 'Dyspepsia (indigestion)',
        'K35.8' => 'Appendicitis, acute',
        'K40.9' => 'Inguinal hernia',
        'K59.0' => 'Constipation',
        'K80.2' => 'Gallstones',
        'L20.9' => 'Eczema (atopic dermatitis)',
        'L50.9' => 'Urticaria (hives)',
        'L70.0' => 'Acne',
        'M17.9' => 'Knee osteoarthritis',
        'M54.5' => 'Low back pain',
        'M54.2' => 'Neck pain',
        'M79.1' => 'Muscle pain (myalgia)',
        'M06.9' => 'Rheumatoid arthritis',
        'N18.9' => 'Chronic kidney disease',
        'N20.0' => 'Kidney stone',
        'N39.0' => 'Urinary tract infection',
        'N92.6' => 'Irregular periods',
        'N94.6' => 'Painful periods',
        'O80' => 'Normal delivery',
        'O82' => 'Caesarean delivery',
        'O21.0' => 'Morning sickness, mild',
        'R05' => 'Cough',
        'R10.4' => 'Abdominal pain',
        'R11' => 'Nausea and vomiting',
        'R50.9' => 'Fever',
        'R51' => 'Headache',
        'R42' => 'Dizziness',
        'S06.0' => 'Concussion',
        'S52.5' => 'Fractured wrist (radius)',
        'S93.4' => 'Sprained ankle',
        'T14.1' => 'Open wound',
        'T78.4' => 'Allergy',
        'Z00.0' => 'General check-up',
        'Z23' => 'Vaccination',
        'Z34.9' => 'Antenatal check (normal pregnancy)',
    ];

    /** Letter, two characters, then an optional dot and up to four more (A09, E11.9, S52.501). */
    public const PATTERN = '/^[A-TV-Z][0-9][0-9AB](\.[0-9A-TV-Z]{1,4})?$/';

    public static function normalize(?string $code): ?string
    {
        $code = strtoupper(trim((string) $code));

        return $code === '' ? null : $code;
    }

    public static function isValid(?string $code): bool
    {
        $code = self::normalize($code);

        return $code !== null && preg_match(self::PATTERN, $code) === 1;
    }

    /** The short name for a common code, or null for one typed in. */
    public static function label(?string $code): ?string
    {
        return self::COMMON[self::normalize($code) ?? ''] ?? null;
    }

    /**
     * Common codes matching a code or a word, at most $limit.
     *
     * @return array<string, string>
     */
    public static function search(string $term, int $limit = 12): array
    {
        $term = mb_strtolower(trim($term));

        if ($term === '') {
            return array_slice(self::COMMON, 0, $limit, true);
        }

        return array_slice(array_filter(
            self::COMMON,
            fn (string $name, string $code) => str_starts_with(mb_strtolower($code), $term) || str_contains(mb_strtolower($name), $term),
            ARRAY_FILTER_USE_BOTH,
        ), 0, $limit, true);
    }
}
