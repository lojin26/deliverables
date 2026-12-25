<?php
/**
 * The campus locations, as DATA — the single source of truth for this institution.
 *
 * This one file feeds three things that would otherwise drift apart:
 *   1. the rows in the `locations` table (Migrator::upsertLocations() writes them, through tools/migrate.php, and
 *      tests/test_locations.php asserts that sql/seed.sql agrees with this file);
 *   2. the <select> on the report form and the search filters, which read the table;
 *   3. the keyword search, which uses `terms` to understand how people actually type a
 *      place — in Arabic or English, in full or in shorthand.
 *
 * Replacing this list for another campus is a matter of editing this file and running
 * the migration. No algorithm changes.
 *
 * ---------------------------------------------------------------------------
 * `code`   A stable identifier that does NOT depend on the auto-increment value a
 *          particular installation happened to assign. The migration matches on it, so
 *          running the migration twice updates in place instead of inserting duplicates,
 *          and two installations agree about what "BLD_M1" means even if their
 *          Location_ID numbers differ.
 *
 * `terms`  Every spelling a student might type. Normalisation (src/search/Normalizer.php)
 *          already handles hamza forms, teh marbuta, diacritics, tatweel and Arabic-Indic
 *          digits, so `بوابة ١` and `البوابه 1` both reduce to a form listed here — the
 *          list carries real alternatives (shorthand, common misspellings, the Arabic
 *          rendering of a Latin letter), not mechanical variations.
 *
 * `hint`  OPTIONAL. One well-known landmark at that place, for the six the university's own
 *          building directory names (supplied in MEU_Desktop/campus-reference.json). It is a
 *          DISPLAY aid only and is deliberately NOT added to `terms`:
 *
 *            - the search behaviour above is covered by 114 assertions, and widening the term
 *              list would change results that are currently asserted;
 *            - M1's landmark is the student hub and its food court, while the Central Cafeteria
 *              is a SEPARATE location with its own id. Making "food" or "cafeteria" reach M1
 *              would quietly merge two places that the project keeps apart on purpose.
 *
 *          So a hint helps somebody recognise a building in a drop-down; it never decides a
 *          search result.
 *
 * TWO RULES THE TERMS MUST OBEY, both enforced by tests/test_locations.php:
 *
 *  - **No bare single letter, ever.** `A` on its own is handled separately, by
 *    SearchEngine::bareDesignator(), which fires only when the *whole query* is that
 *    designator. Putting "a" in this list would make the English article "a" in
 *    "a black wallet" resolve to Building A.
 *  - **No term may belong to two locations.** `m1` must never reach Building M2.
 */
declare(strict_types=1);

return [
    'LIB_CENTRAL' => [
        'en' => 'Central Library',
        'ar' => 'المكتبة المركزية',
        // Only the SPECIFIC forms belong here. The bare word "library" (and 'مكتبة')
        // stays in dictionary.php as the general concept place.library, which is matched
        // against the whole report text — and that text includes the location name, so
        // searching "Library" still finds every report filed at the Central Library while
        // ALSO finding one whose description mentions a library. A location concept is
        // matched against the location field alone, which is too narrow for a word that
        // people use descriptively.
        'terms' => [
            'central library', 'main library', 'the central library',
            'المكتبة المركزية', 'المكتبه المركزيه', 'مكتبة مركزية', 'مكتبه مركزيه',
        ],
    ],
    'BLD_A' => ['en' => 'Building A', 'ar' => 'مبنى A', 'hint' => ['en' => 'Faculty of Pharmacy', 'ar' => 'كلية الصيدلة'],
        'terms' => [
        'building a', 'bldg a', 'block a', 'مبنى a', 'مبني a',
        'مبنى اي', 'مبني اي', 'مبنى أ', 'مبنى ا', 'مبني ا', 'عمارة a',
    ]],
    'BLD_B' => ['en' => 'Building B', 'ar' => 'مبنى B', 'hint' => ['en' => 'Admission and Registration', 'ar' => 'القبول والتسجيل'],
        'terms' => [
        'building b', 'bldg b', 'block b', 'مبنى b', 'مبني b',
        'مبنى بي', 'مبني بي', 'مبنى ب', 'مبني ب', 'عمارة b',
    ]],
    'BLD_C' => ['en' => 'Building C', 'ar' => 'مبنى C', 'terms' => [
        'building c', 'bldg c', 'block c', 'مبنى c', 'مبني c',
        'مبنى سي', 'مبني سي', 'مبنى ج', 'مبني ج', 'عمارة c',
    ]],
    'BLD_D' => ['en' => 'Building D', 'ar' => 'مبنى D', 'terms' => [
        'building d', 'bldg d', 'block d', 'مبنى d', 'مبني d',
        'مبنى دي', 'مبني دي', 'مبنى د', 'مبني د', 'عمارة d',
    ]],
    'BLD_E' => ['en' => 'Building E', 'ar' => 'مبنى E', 'terms' => [
        'building e', 'bldg e', 'block e', 'مبنى e', 'مبني e',
        'مبنى اي e', 'مبنى هـ', 'مبنى ه', 'مبني ه', 'عمارة e',
    ]],
    'BLD_F' => ['en' => 'Building F', 'ar' => 'مبنى F', 'terms' => [
        'building f', 'bldg f', 'block f', 'مبنى f', 'مبني f',
        'مبنى اف', 'مبني اف', 'مبنى و', 'عمارة f',
    ]],
    'BLD_G' => ['en' => 'Building G', 'ar' => 'مبنى G', 'hint' => ['en' => 'Faculty of Nursing', 'ar' => 'كلية التمريض'],
        'terms' => [
        'building g', 'bldg g', 'block g', 'مبنى g', 'مبني g',
        'مبنى جي', 'مبني جي', 'مبنى ز', 'عمارة g',
    ]],
    'BLD_H' => ['en' => 'Building H', 'ar' => 'مبنى H', 'hint' => ['en' => 'Faculty of Media', 'ar' => 'كلية الإعلام'],
        'terms' => [
        'building h', 'bldg h', 'block h', 'مبنى h', 'مبني h',
        'مبنى اتش', 'مبني اتش', 'مبنى ح', 'عمارة h',
    ]],
    // M1 and M2 are the pair most at risk of being confused with each other. Their
    // designators are two characters, which the normaliser keeps intact and the fuzzy
    // rule refuses to "correct" (no edit budget under four characters), so m1 can never
    // reach m2. tests/test_locations.php asserts exactly that.
    'BLD_M1' => ['en' => 'Building M1', 'ar' => 'مبنى M1', 'hint' => ['en' => 'Student Hub and Food Court', 'ar' => 'المركز الطلابي وساحة الطعام'],
        'terms' => [
        'building m1', 'bldg m1', 'block m1', 'm1', 'مبنى m1', 'مبني m1',
        'مبنى ام1', 'مبني ام1', 'مبنى ام 1', 'عمارة m1',
    ]],
    'BLD_M2' => ['en' => 'Building M2', 'ar' => 'مبنى M2', 'terms' => [
        'building m2', 'bldg m2', 'block m2', 'm2', 'مبنى m2', 'مبني m2',
        'مبنى ام2', 'مبني ام2', 'مبنى ام 2', 'عمارة m2',
    ]],
    'BLD_N' => ['en' => 'Building N', 'ar' => 'مبنى N', 'hint' => ['en' => 'Faculty of Information Technology', 'ar' => 'كلية تكنولوجيا المعلومات'],
        'terms' => [
        'building n', 'bldg n', 'block n', 'مبنى n', 'مبني n',
        'مبنى ان', 'مبني ان', 'مبنى ن', 'مبني ن', 'عمارة n',
    ]],
    'CAF_CENTRAL' => [
        'en' => 'Central Cafeteria',
        'ar' => 'الكافتيريا المركزية',
        // As with the library: the generic words (cafeteria, canteen, مقصف) live in
        // dictionary.php under place.cafeteria and match the whole text.
        'terms' => [
            'central cafeteria', 'main cafeteria', 'the central cafeteria',
            'الكافتيريا المركزية', 'الكافتيريا المركزيه', 'كافتيريا مركزية',
        ],
    ],
    'BUS_OPS' => [
        'en' => 'Bus Operations Building',
        'ar' => 'مبنى حركة الباصات',
        'terms' => [
            // 'bus' alone is deliberately absent — it belongs to place.bus, so that a
            // search for "bus pass" finds the lost bus pass rather than only the reports
            // filed at this building.
            'bus operations building', 'bus operations', 'bus building', 'buses building',
            'bus office',
            'مبنى حركة الباصات', 'مبني حركه الباصات', 'مبنى حركه الباصات',
            'حركة الباصات', 'حركه الباصات', 'الباصات', 'باصات', 'مبنى الباصات',
        ],
    ],
    'GATE_1' => [
        'en' => 'Gate 1',
        'ar' => 'البوابة 1',
        'terms' => [
            'gate 1', 'gate one', 'gate1', 'first gate', 'gate no 1', 'gate number 1',
            'البوابة 1', 'البوابه 1', 'بوابة 1', 'بوابه 1', 'البوابة الاولى',
            'البوابه الاولى', 'بوابة رقم 1', 'بوابه رقم 1',
        ],
    ],
    'GATE_2' => [
        'en' => 'Gate 2',
        'ar' => 'البوابة 2',
        'terms' => [
            'gate 2', 'gate two', 'gate2', 'second gate', 'gate no 2', 'gate number 2',
            'البوابة 2', 'البوابه 2', 'بوابة 2', 'بوابه 2', 'البوابة الثانية',
            'البوابه الثانيه', 'بوابة رقم 2', 'بوابه رقم 2',
        ],
    ],
];
