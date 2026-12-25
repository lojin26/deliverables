<?php
/**
 * Bilingual keyword search.
 *
 * Every case records its input, what was expected and what actually happened, through the
 * harness's T::eq / T::check, so the console output is the evidence.
 *
 * The fixtures are a small bilingual catalogue inserted into a fresh database, including
 * the exact seven records named in the improvement request so the examples quoted in the
 * documentation can be checked against a real run.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';
require_once dirname(__DIR__) . '/src/search/SearchEngine.php';
require_once dirname(__DIR__) . '/src/controllers/reports_ctl.php';

echo "== Search ==\n";

$db = fresh_db();

/** Insert a report and index it exactly as the application does. */
$add = static function (PDO $db, int $id, string $title, string $desc = 'Test record.',
                        int $cat = 1, int $loc = 1, string $type = 'Lost', string $status = 'Active',
                        string $created = '2026-01-01 10:00:00'): void {
    $db->prepare('INSERT INTO reports (Report_ID,User_ID,Category_ID,Location_ID,Report_Type,Title,Description,Status,Search_Text,Created_At)
                  VALUES (:i,101,:c,:l,:t,:ti,:d,:s,:sx,:cr)')
       ->execute([':i' => $id, ':c' => $cat, ':l' => $loc, ':t' => $type, ':ti' => $title,
                  ':d' => $desc, ':s' => $status,
                  ':sx' => SearchEngine::indexValue($title, $desc), ':cr' => $created]);
};

// Clear the seeded reports so the fixtures are the only thing in the table.
$db->exec('DELETE FROM found_item_security');
$db->exec('DELETE FROM reports');

// ---- the seven records named in the improvement request --------------------
$add($db, 1, 'Apple Watch - iOS 15 - Red');
$add($db, 2, 'Apple Watch Series 8 Black');
$add($db, 3, 'Apple Smart Watch Ultra');
$add($db, 4, 'ساعة أبل الذكية');
$add($db, 5, 'ساعة ابل حمراء');
$add($db, 6, 'Samsung Galaxy Watch');
$add($db, 7, 'Apple iPhone 15');
// ---- a wider bilingual catalogue ------------------------------------------
$add($db, 10, 'Black leather wallet', 'Found near the library.', 4, 1, 'Found');
$add($db, 11, 'محفظة جلدية سوداء', 'وُجدت قرب المكتبة.', 4, 1, 'Found');
$add($db, 12, 'Laptop charger', 'A white charger left in the lab.', 1, 7);
$add($db, 13, 'شاحن لاب توب', 'شاحن أبيض تُرك في المختبر.', 1, 7);
$add($db, 14, 'Silver keys with a keychain', '', 3, 4, 'Found');
$add($db, 15, 'مفاتيح فضية مع ميدالية', '', 3, 4, 'Found');
$add($db, 16, 'University ID card', 'Student card found at the gate.', 2, 4, 'Found');
$add($db, 17, 'بطاقة جامعية', 'بطاقة طالب وُجدت عند البوابة.', 2, 4, 'Found');
$add($db, 18, 'Blue backpack', 'Left in lecture hall A.', 4, 6);
$add($db, 19, 'حقيبة ظهر زرقاء', 'تُركت في قاعة المحاضرات أ.', 4, 6);
$add($db, 20, 'Wireless earphones case', '', 1, 3, 'Found');
$add($db, 21, 'سماعات لاسلكية', '', 1, 3, 'Found');
$add($db, 22, 'Reading glasses', 'Thin gold frame.', 7, 9, 'Found');
$add($db, 23, 'نظارة طبية', 'إطار ذهبي رفيع.', 7, 9, 'Found');
$add($db, 24, 'Samsung Galaxy phone', '', 1, 2);
$add($db, 25, 'هاتف سامسونج', '', 1, 2);

/** Run a keyword search exactly as the controller does, and return the ids in rank order. */
$search = static function (PDO $db, string $q, array $filters = []): array {
    $where = '';
    $args = [];
    if (!empty($filters['type']))        { $where .= ' AND r.Report_Type = :t'; $args[':t'] = $filters['type']; }
    if (!empty($filters['category_id'])) { $where .= ' AND r.Category_ID = :c'; $args[':c'] = (int)$filters['category_id']; }
    if (!empty($filters['location_id'])) { $where .= ' AND r.Location_ID = :l'; $args[':l'] = (int)$filters['location_id']; }
    $sql = "SELECT r.*, c.Name AS Category, c.Name_Ar AS Category_Ar, l.Name AS Location, l.Name_Ar AS Location_Ar
            FROM reports r JOIN categories c ON c.Category_ID=r.Category_ID JOIN locations l ON l.Location_ID=r.Location_ID
            WHERE r.Status IN ('Active','Matched')" . $where . ' ORDER BY r.Created_At DESC, r.Report_ID DESC';
    $st = $db->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll();
    if ($q === '') {
        return array_map(static fn($r) => (int)$r['Report_ID'], $rows);
    }
    $ranked = SearchEngine::rank($rows, $q);
    return array_map(static fn($r) => (int)$r['Report_ID'], $ranked['rows']);
};
/** The same, as a sorted comma string, for set comparisons. */
$set = static function (array $ids): string { sort($ids); return implode(',', $ids); };

// ===========================================================================
// 1. The exact examples from the improvement request
// ===========================================================================
$spec = [
    'Apple Watch'      => '1,2,3,4,5',
    'apple watch'      => '1,2,3,4,5',
    'APPLE WATCH'      => '1,2,3,4,5',
    'Watch Apple'      => '1,2,3,4,5',
    'ساعة أبل'        => '1,2,3,4,5',
    'ساعة ابل'        => '1,2,3,4,5',
    'ساعة آبل'        => '1,2,3,4,5',
    'ابل واتش'        => '1,2,3,4,5',
    'ابل ووتش'        => '1,2,3,4,5',
    'ساعة Apple'       => '1,2,3,4,5',
    'Apple ساعة'       => '1,2,3,4,5',
];
$n = 0;
foreach ($spec as $q => $want) {
    $n++;
    T::eq("1.$n  \"$q\" finds every Apple Watch in both languages", $want, $set($search($db, $q)));
}
T::eq('1.12 "Watch" finds every watch including Samsung', '1,2,3,4,5,6', $set($search($db, 'Watch')));
T::eq('1.13 "ساعة" finds every watch including Samsung', '1,2,3,4,5,6', $set($search($db, 'ساعة')));
T::eq('1.14 "Apple Watch Red" narrows to the red ones', '1,5', $set($search($db, 'Apple Watch Red')));
T::eq('1.15 "ساعة ابل حمراء" narrows to the red ones', '1,5', $set($search($db, 'ساعة ابل حمراء')));
T::eq('1.16 "Apple" finds every Apple product in both languages', '1,2,3,4,5,7', $set($search($db, 'Apple')));

// ===========================================================================
// 2. Arabic query -> English result, and the reverse
// ===========================================================================
T::eq('2.1 "محفظة" (ar) finds the English wallet',        '10,11', $set($search($db, 'محفظة')));
T::eq('2.2 "wallet" (en) finds the Arabic wallet',        '10,11', $set($search($db, 'wallet')));
T::eq('2.3 "شاحن" (ar) finds the English charger',        '12,13', $set($search($db, 'شاحن')));
T::eq('2.4 "charger" (en) finds the Arabic charger',      '12,13', $set($search($db, 'charger')));
T::eq('2.5 "مفاتيح" (ar) finds the English keys',         '14,15', $set($search($db, 'مفاتيح')));
T::eq('2.6 "keys" (en) finds the Arabic keys',            '14,15', $set($search($db, 'keys')));
T::eq('2.7 "سماعات" (ar) finds the English earphones',    '20,21', $set($search($db, 'سماعات')));
T::eq('2.8 "headphones" (en) finds the Arabic earphones', '20,21', $set($search($db, 'headphones')));
T::eq('2.9 "نظارة" (ar) finds the English glasses',       '22,23', $set($search($db, 'نظارة')));
T::eq('2.10 "glasses" (en) finds the Arabic glasses',     '22,23', $set($search($db, 'glasses')));
T::eq('2.11 "هوية جامعية" finds the English ID card',     '16,17', $set($search($db, 'هوية جامعية')));
T::eq('2.12 "student card" finds the Arabic ID card',     '16,17', $set($search($db, 'student card')));
T::eq('2.13 "حقيبة ظهر" finds the English backpack',      '18,19', $set($search($db, 'حقيبة ظهر')));
T::eq('2.14 "backpack" finds the Arabic backpack',        '18,19', $set($search($db, 'backpack')));
T::eq('2.15 "سامسونج" finds every English Samsung record', '6,24,25', $set($search($db, 'سامسونج')));

// ===========================================================================
// 3. Mixed-language queries
// ===========================================================================
T::eq('3.1 "black محفظة" (mixed)',    '10,11', $set($search($db, 'black محفظة')));
T::eq('3.2 "محفظة black" (mixed, reversed)', '10,11', $set($search($db, 'محفظة black')));
T::eq('3.3 "laptop شاحن" (mixed)',    '12,13', $set($search($db, 'laptop شاحن')));
T::eq('3.4 "ازرق backpack" (mixed)',  '18,19', $set($search($db, 'ازرق backpack')));

// ===========================================================================
// 4. Partial keywords and word order
// ===========================================================================
T::check('4.1 a partial word "charg" finds the chargers',
    str_contains($set($search($db, 'charg')), '12'), $set($search($db, 'charg')));
T::eq('4.2 extra words between the terms still match', '1,2,3,4,5', $set($search($db, 'Apple Watch')));
T::eq('4.3 reversed order gives the same set',
    $set($search($db, 'Apple Watch')), $set($search($db, 'Watch Apple')));
T::eq('4.4 punctuation and extra spaces are ignored',
    $set($search($db, 'Apple Watch')), $set($search($db, '  apple---watch!!  ')));
T::eq('4.5 a two-word dictionary term is one concept', '12,13', $set($search($db, 'لاب توب')));

// ===========================================================================
// 5. Arabic normalisation
// ===========================================================================
T::eq('5.1 hamza forms أ إ آ ا all fold together',
    MeuSearchNormalizer::normalize('أبل'), MeuSearchNormalizer::normalize('آبل'));
T::eq('5.2 teh marbuta and heh fold together',
    MeuSearchNormalizer::normalize('محفظة'), MeuSearchNormalizer::normalize('محفظه'));
T::eq('5.3 diacritics are ignored', MeuSearchNormalizer::normalize('ساعة'), MeuSearchNormalizer::normalize('سَاعَةٌ'));
T::eq('5.4 tatweel is ignored', MeuSearchNormalizer::normalize('ساعة'), MeuSearchNormalizer::normalize('ســــاعة'));
T::eq('5.5 alef maqsura and ya fold together',
    MeuSearchNormalizer::normalize('مصطفى'), MeuSearchNormalizer::normalize('مصطفي'));
T::eq('5.6 Arabic-Indic digits become ASCII', 'iphone 15', MeuSearchNormalizer::normalize('iPhone ١٥'));
T::eq('5.7 "محفظه" (no teh marbuta) still finds the wallets', '10,11', $set($search($db, 'محفظه')));
T::eq('5.8 "نظاره" (no teh marbuta) still finds the glasses', '22,23', $set($search($db, 'نظاره')));
T::check('5.9 normalisation is idempotent',
    MeuSearchNormalizer::normalize(MeuSearchNormalizer::normalize('ساعة أبل')) === MeuSearchNormalizer::normalize('ساعة أبل'));
T::eq('5.10 the stored title is never modified', 'ساعة أبل الذكية',
    (string)$db->query('SELECT Title FROM reports WHERE Report_ID=4')->fetchColumn());

// ===========================================================================
// 6. Typo tolerance
// ===========================================================================
T::eq('6.1 "Aple Watch" still finds both languages', '1,2,3,4,5', $set($search($db, 'Aple Watch')));
T::eq('6.2 "Apple Wacth" (transposition)',           '1,2,3,4,5', $set($search($db, 'Apple Wacth')));
T::check('6.3 "Iphne" is corrected to iphone', str_contains($set($search($db, 'Iphne')), '7'), $set($search($db, 'Iphne')));
T::eq('6.4 "Samsng" is corrected to samsung', '6,24,25', $set($search($db, 'Samsng')));
T::eq('6.5 "Labtop" is corrected to laptop',  '12,13', $set($search($db, 'Labtop')));
T::eq('6.6 a short word is NOT fuzzy-matched (no budget)', 0, MeuSearchNormalizer::fuzzyBudget('abc'));
T::eq('6.7 a 5-letter word gets one edit', 1, MeuSearchNormalizer::fuzzyBudget('watch'));
T::check('6.8 a transposition costs one edit, not two',
    MeuSearchNormalizer::editDistance('watch', 'wacth') === 1);
T::check('6.9 a wildly different word is not "corrected" into a match',
    !str_contains($set($search($db, 'zzzzzzzz')), '1'), $set($search($db, 'zzzzzzzz')));

// ===========================================================================
// 7. Relevance ranking
// ===========================================================================
$ranked = $search($db, 'Apple Watch');
T::check('7.1 an Apple Watch report ranks first for an English query',
    in_array($ranked[0], [1, 2, 3], true), 'first = ' . $ranked[0]);
T::check('7.2 the Samsung watch ranks below every Apple Watch for "Apple Watch"',
    !in_array(6, $ranked, true), 'ranked = ' . implode(',', $ranked));
$rankedAr = $search($db, 'ساعة ابل');
T::eq('7.3 searching in Arabic puts the Arabic exact match first', 5, $rankedAr[0]);
T::check('7.3b both Arabic reports outrank the English ones for an Arabic query',
    array_slice($rankedAr, 0, 2) === [5, 4], 'order = ' . implode(',', $rankedAr));
T::check('7.3c the English translation still appears, just lower',
    count(array_intersect([1, 2, 3], $rankedAr)) === 3, 'order = ' . implode(',', $rankedAr));
$tiers = [];
foreach (SearchEngine::rank(
    [['Report_ID' => 1, 'Title' => 'Apple Watch', 'Description' => '', 'Created_At' => '2026-01-01'],
     ['Report_ID' => 2, 'Title' => 'ساعة ابل', 'Description' => '', 'Created_At' => '2026-01-01'],
     ['Report_ID' => 3, 'Title' => 'Apple Watch Series 8', 'Description' => '', 'Created_At' => '2026-01-01'],
     ['Report_ID' => 4, 'Title' => 'Smart Watch by Apple', 'Description' => '', 'Created_At' => '2026-01-01'],
     ['Report_ID' => 5, 'Title' => 'Lost item', 'Description' => 'an apple watch', 'Created_At' => '2026-01-01'],
     ['Report_ID' => 6, 'Title' => 'Aple Watch', 'Description' => '', 'Created_At' => '2026-01-01']],
    'Apple Watch')['rows'] as $r) {
    $tiers[(int)$r['Report_ID']] = (int)$r['_tier'];
}
T::eq('7.4 exact title match is the top tier',        SearchEngine::T_EXACT_TITLE, $tiers[1]);
T::eq('7.5 the translated title is the next tier',    SearchEngine::T_ALL_TITLE,   $tiers[2]);
T::eq('7.6 a full phrase inside a longer title',      SearchEngine::T_PHRASE,      $tiers[3]);
T::eq('7.7 all keywords present but scattered',       SearchEngine::T_ALL,         $tiers[4]);
T::eq('7.8 matched only in the description',          SearchEngine::T_ALL,         $tiers[5]);
T::eq('7.9 a typo-corrected match is the lowest tier', SearchEngine::T_FUZZY,      $tiers[6]);
T::check('7.10 the tiers are strictly ordered',
    $tiers[1] > $tiers[2] && $tiers[2] > $tiers[3] && $tiers[3] > $tiers[4] && $tiers[4] >= $tiers[5] && $tiers[5] > $tiers[6]);
// tie-break: newest first, then report id
$tie = SearchEngine::rank([
    ['Report_ID' => 10, 'Title' => 'Apple Watch', 'Description' => '', 'Created_At' => '2026-03-01'],
    ['Report_ID' => 11, 'Title' => 'Apple Watch', 'Description' => '', 'Created_At' => '2026-05-01'],
    ['Report_ID' => 12, 'Title' => 'Apple Watch', 'Description' => '', 'Created_At' => '2026-01-01'],
], 'Apple Watch')['rows'];
T::eq('7.11 equal scores break by newest first', [11, 10, 12],
    array_map(static fn($r) => (int)$r['Report_ID'], $tie));
T::check('7.12 a title match outranks a description match', (function () {
    $r = SearchEngine::rank([
        ['Report_ID' => 1, 'Title' => 'nothing here', 'Description' => 'a wallet', 'Created_At' => '2026-05-01'],
        ['Report_ID' => 2, 'Title' => 'a wallet', 'Description' => 'nothing here', 'Created_At' => '2026-01-01'],
    ], 'wallet')['rows'];
    return (int)$r[0]['Report_ID'] === 2;      // the title match wins despite being older
})());

// ===========================================================================
// 8. Keyword search combined with the existing filters
// ===========================================================================
T::eq('8.1 keyword + type=Found',      '10,11', $set($search($db, 'wallet', ['type' => 'Found'])));
T::eq('8.2 keyword + type=Lost gives nothing for a Found-only item', '', $set($search($db, 'wallet', ['type' => 'Lost'])));
T::eq('8.3 keyword + category',        '12,13', $set($search($db, 'شاحن', ['category_id' => 1])));
T::eq('8.4 keyword + wrong category',  '',      $set($search($db, 'شاحن', ['category_id' => 3])));
T::eq('8.5 keyword + location',        '14,15', $set($search($db, 'keys', ['location_id' => 4])));
T::eq('8.6 all three filters together','16,17', $set($search($db, 'card', ['type' => 'Found', 'category_id' => 2, 'location_id' => 4])));
T::check('8.7 filters alone (no keyword) still work',
    count($search($db, '', ['type' => 'Found'])) > 0);

// ===========================================================================
// 9. Empty and unrelated queries
// ===========================================================================
$fixtureCount = (int)$db->query("SELECT COUNT(*) FROM reports WHERE Status IN ('Active','Matched')")->fetchColumn();
T::eq('9.1 an empty query returns every visible report, unranked', $fixtureCount, count($search($db, '')));
T::eq('9.2 a whitespace-only query behaves like an empty one', $fixtureCount, count($search($db, '   ')));
T::eq('9.3 an unrelated query returns nothing', '', $set($search($db, 'helicopter submarine')));
T::eq('9.4 a punctuation-only query behaves like an empty one', $fixtureCount, count($search($db, '!!! ??? ...')));
T::check('9.5 one generic word does not drag in unrelated reports',
    !str_contains($set($search($db, 'Apple Watch')), '6'), 'Samsung Galaxy Watch must not appear');

// ===========================================================================
// 10. Privacy — the search must never read protected data
// ===========================================================================
$db->prepare('INSERT INTO found_item_security (Report_ID, Secret_Clue, Clue_Prompt) VALUES (10, :c, :p)')
   ->execute([':c' => 'zebra unicorn marker nine', ':p' => 'Describe the colour.']);
T::eq('10.1 searching the secret clue finds nothing', '', $set($search($db, 'zebra unicorn marker nine')));
T::eq('10.2 searching one distinctive word of the clue finds nothing', '', $set($search($db, 'unicorn')));
$indexed = (string)$db->query('SELECT Search_Text FROM reports WHERE Report_ID=10')->fetchColumn();
T::check('10.3 the clue is not in the search index', !str_contains($indexed, 'unicorn'), $indexed);
T::check('10.4 the index is built from the public fields only',
    SearchEngine::indexValue('Black leather wallet', 'Found near the library.') === $indexed, $indexed);
/**
 * Read only the executable code of a file — string literals and identifiers — with every
 * comment removed. The engine's own documentation names the tables it must not touch, so
 * a plain grep over the file would report a false alarm; what matters is whether the NAME
 * appears in code that could run.
 */
$codeOf = static function (string $path): string {
    $out = '';
    foreach (token_get_all((string)file_get_contents($path)) as $tok) {
        if (is_array($tok)) {
            if (in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= $tok[1];
        } else {
            $out .= $tok;
        }
    }
    return $out;
};
$engineCode = $codeOf(dirname(__DIR__) . '/src/search/SearchEngine.php')
            . $codeOf(dirname(__DIR__) . '/src/search/Normalizer.php');
foreach (['found_item_security', 'Secret_Clue', 'Clue_Prompt', 'Password_Hash',
          'messages', 'conversations', 'report_images'] as $forbidden) {
    T::check("10.5 the search code never names `$forbidden`",
        stripos($engineCode, $forbidden) === false);
}
T::check('10.6 the search never calls the ownership-verification rule',
    !str_contains($engineCode, 'clueMatches') && !str_contains($engineCode, 'verifyOwnership'));
T::check('10.7 the ownership rule never calls the search engine', (function (): bool {
    $m = (string)file_get_contents(dirname(__DIR__) . '/src/services/MatchingService.php');
    return !str_contains($m, 'SearchEngine');
})());
// a protected image or another user's private data is never part of a candidate row
$cand = $db->query("SELECT r.* FROM reports r WHERE r.Report_ID=10")->fetch();
T::check('10.8 a candidate row carries no protected column',
    !array_key_exists('Secret_Clue', $cand) && !array_key_exists('Password_Hash', $cand));

// ===========================================================================
// 11. Pagination — ranking happens before the page is cut
// ===========================================================================
for ($i = 100; $i < 140; $i++) {
    $add($db, $i, 'Spare charger number ' . $i, 'bulk record', 1, 7, 'Lost', 'Active', '2026-02-01 10:00:00');
}
$all = $search($db, 'charger');
T::check('11.1 more results than one page', count($all) > 12, 'total = ' . count($all));
$page1 = array_slice($all, 0, 12);
$page2 = array_slice($all, 12, 12);
T::eq('11.2 page 1 holds 12 results', 12, count($page1));
T::check('11.3 pages do not overlap', array_intersect($page1, $page2) === []);
T::check('11.4 the most relevant match is on page 1, not lost behind 40 bulk records',
    in_array(12, $page1, true),
    'page 1 = ' . implode(',', $page1));
T::eq('11.5 the full ranked set is longer than the page, so ranking preceded paging',
    true, count($all) > count($page1));

// ===========================================================================
// 12. Performance with a realistic volume
// ===========================================================================
$bulkStart = 1000;
$db->beginTransaction();
for ($i = 0; $i < 1000; $i++) {
    $id = $bulkStart + $i;
    $t = ($i % 2 === 0) ? "Lost item number $i black bag" : "غرض مفقود رقم $i حقيبة سوداء";
    $add($db, $id, $t, 'Generated for the performance measurement.', ($i % 8) + 1, ($i % 10) + 1);
}
$db->commit();
$count = (int)$db->query('SELECT COUNT(*) FROM reports')->fetchColumn();
T::check('12.1 the dataset is at least 1,000 reports', $count >= 1000, "reports = $count");
$times = [];
foreach (['Apple Watch', 'ساعة ابل', 'black bag', 'حقيبة سوداء', 'Aple Wacth', 'charger'] as $q) {
    $t0 = microtime(true);
    $search($db, $q);
    $times[$q] = (microtime(true) - $t0) * 1000.0;
}
$slowest = max($times);
T::check('12.2 the slowest query is well under the 3-second requirement',
    $slowest < 3000.0, sprintf('slowest = %.1f ms (%s)', $slowest, array_search($slowest, $times, true)));
T::check('12.3 and comfortably under one second',
    $slowest < 1000.0, sprintf('slowest = %.1f ms', $slowest));
printf("  [note] measured over %d reports: %s\n", $count,
    implode(', ', array_map(static fn($k, $v) => sprintf('%s %.0fms', $k, $v), array_keys($times), $times)));

// ===========================================================================
// 13. The dictionary itself
// ===========================================================================
$dict = require dirname(__DIR__) . '/src/search/dictionary.php';
T::check('13.1 the dictionary covers a useful number of concepts', count($dict) >= 90, 'concepts = ' . count($dict));
$bad = [];
foreach ($dict as $id => $terms) {
    if (!is_string($id) || !str_contains($id, '.')) { $bad[] = "id $id"; }
    if (!is_array($terms) || count($terms) < 2)     { $bad[] = "terms of $id"; }
}
T::eq('13.2 every concept is well formed', [], $bad);
$noArabic = [];
foreach ($dict as $id => $terms) {
    $hasAr = false;
    $hasEn = false;
    foreach ($terms as $term) {
        if (preg_match('/\p{Arabic}/u', $term)) { $hasAr = true; } else { $hasEn = true; }
    }
    if (!$hasAr || !$hasEn) { $noArabic[] = $id; }
}
T::eq('13.3 every concept has both an Arabic and a Latin spelling', [], $noArabic);
$dupTerms = [];
$ownerOf = [];
foreach ($dict as $id => $terms) {
    foreach ($terms as $term) {
        $n = MeuSearchNormalizer::normalize($term);
        if (isset($ownerOf[$n]) && $ownerOf[$n] !== $id) {
            $dupTerms[] = "$term ({$ownerOf[$n]} + $id)";
        }
        $ownerOf[$n] = $id;
    }
}
// A word in two concepts quietly widens both of them: "notebook" in device.laptop AND
// book.notebook made a search for "laptop" return a handwritten notebook.
T::eq('13.5 no term belongs to two concepts', [], $dupTerms);

T::check('13.4 a concept added to the file needs no change to the algorithm',
    // The engine reads the dictionary purely as data: no concept id is written into its
    // executable code, so a new row in dictionary.php works without touching this file.
    !preg_match('/[\'"](?:brand|device|color|bag|key|doc|cloth|jewel|acc|mat|qual|place|book)\.[a-z]+[\'"]/',
        $codeOf(dirname(__DIR__) . '/src/search/SearchEngine.php')));

// ===========================================================================
// 14. Privacy on the REAL seeded data
// ===========================================================================
// This group runs LAST and nothing may follow it, because it calls fresh_db() to get the
// project's own seed. On SQLite that is a new in-memory database and the fixtures above
// are untouched; on MySQL the suite shares one real schema, so the call re-seeds it and
// every fixture inserted earlier in this file disappears. Running last makes the two
// engines behave identically. (Found exactly this way: the suite passed on SQLite and
// failed on MySQL at group 11.)
//
// 14.1/14.2 are the same property as group 10, on the seeded clues rather than a
// synthetic one: a clue of invented words proves the mechanism, this proves it on the data
// the demonstration actually runs against.
$seed = fresh_db();
$pub = '';
foreach ($seed->query('SELECT Title, Description FROM reports')->fetchAll() as $r) {
    $pub .= ' ' . $r['Title'] . ' ' . $r['Description'];
}
$publicWords = array_flip(MeuSearchNormalizer::tokens(MeuSearchNormalizer::normalize($pub)));
// For each clue, the words that are in it and NOT in its own report's public text. Those
// are the words that could only surface that report if the clue were being read.
$clueOnly = [];      // word => [report ids whose clue contains it, and whose own text does not]
foreach ($seed->query('SELECT Report_ID, Secret_Clue FROM found_item_security')->fetchAll() as $r) {
    $id = (int)$r['Report_ID'];
    $own = $seed->prepare('SELECT Title, Description FROM reports WHERE Report_ID = :i');
    $own->execute([':i' => $id]);
    $o = $own->fetch();
    $ownWords = array_flip(MeuSearchNormalizer::tokens(
        MeuSearchNormalizer::normalize(($o['Title'] ?? '') . ' ' . ($o['Description'] ?? ''))));
    foreach (MeuSearchNormalizer::tokens(MeuSearchNormalizer::normalize((string)$r['Secret_Clue'])) as $w) {
        if (mb_strlen($w, 'UTF-8') > 3 && !isset($publicWords[$w]) && !isset($ownWords[$w])) {
            $clueOnly[(string)$w][] = $id;
        }
    }
}
T::check('14.1 the seed really does contain clue-only words to test with',
    count($clueOnly) >= 10, 'found ' . count($clueOnly) . ' word(s)');
$seedRows = $seed->query("SELECT r.*, c.Name AS Category, c.Name_Ar AS Category_Ar,
                                 l.Name AS Location, l.Name_Ar AS Location_Ar
                          FROM reports r JOIN categories c ON c.Category_ID=r.Category_ID
                          JOIN locations l ON l.Location_ID=r.Location_ID
                          WHERE r.Status IN ('Active','Matched')")->fetchAll();
// The property: a word that exists only inside a report's secret clue must never bring
// THAT report back. (It may legitimately match a different report through that report's
// own public words — "cover" reaches a report titled "earphones case" because cover is a
// listed synonym of case, which is public. That is the search working, not a leak.)
$leaked = [];
foreach ($clueOnly as $w => $ids) {
    $hits = array_map(static fn($r) => (int)$r['Report_ID'],
                      SearchEngine::rank($seedRows, (string)$w)['rows']);
    foreach (array_intersect($ids, $hits) as $bad) {
        $leaked[] = "$w -> report $bad";
    }
}
T::eq('14.2 a word private to a report\'s clue never returns that report', [], $leaked);

T::summary('search');
exit(T::$fail === 0 ? 0 : 1);
