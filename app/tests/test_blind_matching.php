<?php
/** Acceptance: blind ownership matching (FR-11, FR-12). >= 10 distinct cases. */
declare(strict_types=1);
require __DIR__ . '/harness.php';
echo "== Blind matching ==\n";

// report 502 = Found keychain owned by user 102; secret clue "blue leather keychain with a dolphin"
$CLUE_OK = 'blue leather keychain with a dolphin';

// 1. correct full description -> verified
$db = fresh_db(); $m = new MatchingService($db);
$c = $m->startClaim(502, 101);
T::eq('1 correct description -> verified', 'verified', $m->verifyOwnership((int)$c['Match_ID'], $CLUE_OK)['result']);

// 2. incorrect description -> incorrect
$db = fresh_db(); $m = new MatchingService($db);
$c = $m->startClaim(502, 101);
T::eq('2 incorrect description -> incorrect', 'incorrect', $m->verifyOwnership((int)$c['Match_ID'], 'a black wallet')['result']);

// 3. partial description (missing a keyword) -> incorrect
$db = fresh_db(); $m = new MatchingService($db);
$c = $m->startClaim(502, 101);
T::eq('3 partial description -> incorrect', 'incorrect', $m->verifyOwnership((int)$c['Match_ID'], 'blue keychain')['result']);

// 4. empty description -> incorrect
$db = fresh_db(); $m = new MatchingService($db);
$c = $m->startClaim(502, 101);
T::eq('4 empty description -> incorrect', 'incorrect', $m->verifyOwnership((int)$c['Match_ID'], '   ')['result']);

// 5. public category/location words alone -> incorrect (cannot establish ownership)
$db = fresh_db(); $m = new MatchingService($db);
$c = $m->startClaim(502, 101);
T::eq('5 public info only -> incorrect', 'incorrect', $m->verifyOwnership((int)$c['Match_ID'], 'keys library floor 2')['result']);

// 6. case/punctuation-insensitive correct -> verified
$db = fresh_db(); $m = new MatchingService($db);
$c = $m->startClaim(502, 101);
T::eq('6 messy-but-correct -> verified', 'verified', $m->verifyOwnership((int)$c['Match_ID'], '  A Blue, LEATHER keychain -- dolphin!! ')['result']);

// 7. failed claim by user 103 then legitimate claim by 101; report stays Active until verified
$db = fresh_db(); $m = new MatchingService($db);
$bad = $m->startClaim(502, 103); $m->verifyOwnership((int)$bad['Match_ID'], 'red umbrella');
$statusAfterFail = $db->query("SELECT Status FROM reports WHERE Report_ID=502")->fetchColumn();
$good = $m->startClaim(502, 101); $r = $m->verifyOwnership((int)$good['Match_ID'], $CLUE_OK);
T::eq('7a report Active after a failed claim', 'Active', $statusAfterFail);
T::eq('7b legitimate claim later -> verified', 'verified', $r['result']);
T::eq('7c report Matched after verify', 'Matched', $db->query("SELECT Status FROM reports WHERE Report_ID=502")->fetchColumn());

// 8. self-claim blocked (owner 102 claims own found report 502)
$db = fresh_db(); $m = new MatchingService($db);
$blocked = false; try { $m->startClaim(502, 102); } catch (RuntimeException $e) { $blocked = true; }
T::check('8 self-claim blocked', $blocked);

// 9. lockout after MAX_CLAIM_ATTEMPTS failed attempts -> rejected
$db = fresh_db(); $m = new MatchingService($db);
$c = $m->startClaim(502, 101);
$last = '';
for ($i = 0; $i < 5; $i++) { $last = $m->verifyOwnership((int)$c['Match_ID'], 'wrong guess ' . $i)['result']; }
T::eq('9 lockout after 5 attempts -> rejected', 'rejected', $last);
T::eq('9b match status Rejected', 'Rejected', $db->query("SELECT Status FROM matches_ WHERE Match_ID=".(int)$c['Match_ID'])->fetchColumn());
T::eq('9c found report still Active (rejected != report status)', 'Active', $db->query("SELECT Status FROM reports WHERE Report_ID=502")->fetchColumn());

// 10. one verified per found item: after 101 verifies, 103's correct answer cannot also verify
$db = fresh_db(); $m = new MatchingService($db);
$c1 = $m->startClaim(502, 101); $m->verifyOwnership((int)$c1['Match_ID'], $CLUE_OK);
$c2 = $m->startClaim(502, 103); $r2 = $m->verifyOwnership((int)$c2['Match_ID'], $CLUE_OK);
T::check('10 competing verified blocked', in_array($r2['result'], ['competing'], true), 'result=' . $r2['result']);
T::eq('10b only one Verified match for item 502', 1, (int)$db->query("SELECT COUNT(*) FROM matches_ WHERE Found_Report_ID=502 AND Status='Verified'")->fetchColumn());

// 11. premature chat access: no conversation exists before verification; unrelated user not a participant
$db = fresh_db(); $m = new MatchingService($db); $h = new HandoverService($db);
$c = $m->startClaim(502, 101); // pending, not verified
T::eq('11 no conversation before verification', 0, (int)$db->query("SELECT COUNT(*) FROM conversations")->fetchColumn());
T::eq('11b premature handover confirm blocked (not_verified)', 'not_verified', $h->confirm((int)$c['Match_ID'], 101)['result']);
$m->verifyOwnership((int)$c['Match_ID'], $CLUE_OK);
T::eq('11c conversation created after verification', 1, (int)$db->query("SELECT COUNT(*) FROM conversations")->fetchColumn());

// 12. unrelated third user (105) is not a participant of the verified match
$db = fresh_db(); $m = new MatchingService($db); $h = new HandoverService($db);
$c = $m->startClaim(502, 101); $m->verifyOwnership((int)$c['Match_ID'], $CLUE_OK);
T::check('12 unrelated user not a participant', !$h->isParticipant((int)$c['Match_ID'], 105));
T::check('12b claimant IS a participant', $h->isParticipant((int)$c['Match_ID'], 101));
T::check('12c owner IS a participant', $h->isParticipant((int)$c['Match_ID'], 102));

// 13. protected image hidden before verification, visible to verified claimant
$db = fresh_db(); $m = new MatchingService($db); $up = new UploadService($db);
$db->exec("INSERT INTO report_images (Report_ID, File_Path, Is_Protected) VALUES (502, '502/secret.jpg', 1)");
$img = $db->query("SELECT * FROM report_images WHERE Report_ID=502")->fetch();
$unrelated = ['User_ID' => 105, 'Role' => 'Student'];
$claimant  = ['User_ID' => 101, 'Role' => 'Student'];
T::check('13 protected image hidden from unrelated user', !$up->canView($img, $unrelated));
$c = $m->startClaim(502, 101); $m->verifyOwnership((int)$c['Match_ID'], $CLUE_OK);
T::check('13b protected image visible to verified claimant', $up->canView($img, $claimant));

// ===========================================================================
// 14 onwards — NATURAL OWNERSHIP ANSWERS.
//
// The defect these groups were written against: clueMatches() required EVERY significant
// word of the finder's private clue to appear in the answer, in the same language and the
// same spelling. A real owner who typed "iphon 15 max red" for the clue
// "apple iphone 15 pro max 256G RED" was refused; so was anyone answering in Arabic.
//
// Every case below goes through the real claim flow — ResponseService::respondMine(),
// which is what the "Prove ownership" form's controller calls, and through it
// MatchingService::startClaim() and verifyOwnership() — on a fresh in-memory database, so
// the one-winner rule is never bent to make room for the next example.
// ===========================================================================

/**
 * A fresh database holding one synthetic FOUND report: public text, a private clue and a
 * protected image. The finder is the seeded user 102.
 *
 * @return array{0:PDO,1:int} the connection and the new report id
 */
function bm_listing(string $clue, string $title = 'Phone', string $desc = 'Phone',
                    ?string $prompt = null, int $categoryId = 1, int $locationId = 2): array
{
    $db = fresh_db();
    $db->prepare("INSERT INTO reports (User_ID, Category_ID, Location_ID, Report_Type, Title, Description, Status)
                  VALUES (102, :c, :l, 'Found', :t, :d, 'Active')")
       ->execute([':c' => $categoryId, ':l' => $locationId, ':t' => $title, ':d' => $desc]);
    $rid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO found_item_security (Report_ID, Secret_Clue, Clue_Prompt) VALUES (:r, :c, :p)')
       ->execute([':r' => $rid, ':c' => $clue, ':p' => $prompt]);
    $db->prepare('INSERT INTO report_images (Report_ID, File_Path, Is_Protected) VALUES (:r, :f, 1)')
       ->execute([':r' => $rid, ':f' => $rid . '/proof.jpg']);
    return [$db, $rid];
}

/** Submit an answer exactly as the "Prove ownership" form's controller does. */
function bm_answer(PDO $db, int $reportId, int $claimantId, string $answer): array
{
    $svc = new ResponseService($db);
    $report = pdo_row_on($db, 'SELECT * FROM reports WHERE Report_ID = :r', [':r' => $reportId]);
    $user = pdo_row_on($db, 'SELECT User_ID, Full_Name, Role FROM users WHERE User_ID = :u', [':u' => $claimantId]);
    return $svc->respondMine($report, $user, [
        'message' => '', 'attachment_id' => null, 'answer' => $answer, 'linked_lost_id' => null,
    ]);
}

/** Everything a claim changes, read back from the database. */
function bm_state(PDO $db, int $reportId, int $claimantId): array
{
    $m = pdo_row_on($db, 'SELECT * FROM matches_ WHERE Found_Report_ID = :r AND Claimant_ID = :u',
        [':r' => $reportId, ':u' => $claimantId]);
    $img = pdo_row_on($db, 'SELECT * FROM report_images WHERE Report_ID = :r', [':r' => $reportId]);
    return [
        'match'    => $m === null ? 'none' : (string)$m['Status'],
        'attempts' => $m === null ? 0 : (int)$m['Attempt_Count'],
        'report'   => (string)pdo_one_on($db, 'SELECT Status FROM reports WHERE Report_ID = :r', [':r' => $reportId]),
        'chats'    => (int)pdo_one_on($db,
            'SELECT COUNT(*) FROM conversations c JOIN matches_ m ON m.Match_ID = c.Match_ID WHERE m.Found_Report_ID = :r',
            [':r' => $reportId]),
        'custody'  => (int)pdo_one_on($db,
            'SELECT COUNT(*) FROM custody k JOIN matches_ m ON m.Match_ID = k.Match_ID WHERE m.Found_Report_ID = :r',
            [':r' => $reportId]),
        'image'    => (new UploadService($db))->canView($img, ['User_ID' => $claimantId, 'Role' => 'Student']),
    ];
}

const BM_VERIFIED = ['match' => 'Verified', 'attempts' => 0, 'report' => 'Matched', 'chats' => 1, 'custody' => 1, 'image' => true];
const BM_REFUSED  = ['match' => 'Pending',  'attempts' => 1, 'report' => 'Active',  'chats' => 0, 'custody' => 0, 'image' => false];

const BM_PHONE_CLUE    = 'apple iphone 15 pro max 256G RED';
const BM_PHONE_CLUE_AR = 'ايفون ١٥ برو ماكس ٢٥٦ جيجا احمر';

// ---------------------------------------------------------------------------
// 14. The required examples. The only public description is "Phone".
// ---------------------------------------------------------------------------
foreach ([
    'iphon 15 max red',
    'ايفون ١٥ برو ماكس احمر',
    'آيفون 15 برو ماكس أحمر',
    'RED iPhone 15 Max',
    'ايفون 15 max red',
    'iPhone 15 Pro Max 256 GB red',
] as $i => $answer) {
    [$db, $rid] = bm_listing(BM_PHONE_CLUE);
    $res = bm_answer($db, $rid, 101, $answer);
    T::eq('14.' . ($i + 1) . ' verifies: ' . $answer, 'verified', $res['result']);
    T::eq('14.' . ($i + 1) . 'b claim Verified, report Matched, chat and custody case opened, image unlocked',
        BM_VERIFIED, bm_state($db, $rid, 101));
}

// ---------------------------------------------------------------------------
// 15. The reverse direction: an Arabic clue, answered in English, Arabic and both.
// ---------------------------------------------------------------------------
foreach ([
    'iphon 15 max red',
    'iPhone 15 Pro Max 256GB red',
    'أيفون ١٥ ماكس أحمر',
    'ايفون 15 برو max 256 جيجا red',
] as $i => $answer) {
    [$db, $rid] = bm_listing(BM_PHONE_CLUE_AR);
    $res = bm_answer($db, $rid, 101, $answer);
    T::eq('15.' . ($i + 1) . ' Arabic clue verifies: ' . $answer, 'verified', $res['result']);
    T::eq('15.' . ($i + 1) . 'b state after verification', BM_VERIFIED, bm_state($db, $rid, 101));
}

// ---------------------------------------------------------------------------
// 16. The required refusals. Each leaves the report available and everything locked.
// ---------------------------------------------------------------------------
foreach ([
    'iphone'                                  => 'one detail is not evidence',
    'red phone'                               => 'a colour and the public category word',
    'ايفون ١٥'                                => 'two details out of six',
    'iPhone 14 Pro Max 256GB red'             => 'a conflicting generation',
    'iPhone 15 Pro Max 256GB blue'            => 'a conflicting colour',
    'iPhone 15 Pro Max 128GB red'             => 'a conflicting capacity',
    'iPhone 15 Pro Max red blue black white'  => 'a list of colours',
    'phone phone phone mobile هاتف موبايل phone' => 'repeated generic words',
    'iphone samsung huawei red blue black white gold 64 128 256 512 pro max plus ultra'
                                              => 'a long list of guesses',
    'ايفون ١٤ برو ماكس ٢٥٦ جيجا احمر'          => 'a conflicting generation, in Arabic',
    'آيفون ١٥ برو ماكس ٢٥٦ جيجا أزرق'          => 'a conflicting colour, in Arabic',
] as $answer => $why) {
    [$db, $rid] = bm_listing(BM_PHONE_CLUE);
    $res = bm_answer($db, $rid, 101, (string)$answer);
    T::eq('16 refused (' . $why . '): ' . $answer, 'incorrect', $res['result']);
    T::eq('16b report still Active, claim still Pending, no chat, no custody case, image locked (' . $why . ')',
        BM_REFUSED, bm_state($db, $rid, 101));
}
// Blank input never becomes a claim through the form's service, and counts as a failed
// attempt on the legacy route, which calls verifyOwnership() directly.
[$db, $rid] = bm_listing(BM_PHONE_CLUE);
$res = bm_answer($db, $rid, 101, "   \t ");
T::eq('16c a blank answer is refused before it becomes a claim', 'refused', $res['result']);
T::eq('16d and nothing was created for it', 'none', bm_state($db, $rid, 101)['match']);
$m = new MatchingService($db);
$c = $m->startClaim($rid, 101);
T::eq('16e a blank answer straight to verifyOwnership() is incorrect', 'incorrect',
    $m->verifyOwnership((int)$c['Match_ID'], '  ')['result']);
T::eq('16f punctuation only is incorrect too', 'incorrect',
    $m->verifyOwnership((int)$c['Match_ID'], '?!… -- ،،')['result']);

// ---------------------------------------------------------------------------
// 17. A failed claim does not spend the report, and the attempt limit still closes a claim.
// ---------------------------------------------------------------------------
[$db, $rid] = bm_listing(BM_PHONE_CLUE);
bm_answer($db, $rid, 103, 'iPhone 15 Pro Max 256GB blue');          // somebody else's phone
T::eq('17.1 the report is still Active after a refused claim', 'Active', bm_state($db, $rid, 103)['report']);
$res = bm_answer($db, $rid, 101, 'ايفون ١٥ برو ماكس احمر');          // the real owner, afterwards
T::eq('17.2 the real owner can still verify afterwards', 'verified', $res['result']);
T::eq('17.3 the refused claimant gained no access', false, bm_state($db, $rid, 103)['image']);
T::eq('17.4 exactly one claim is Verified', 1,
    (int)pdo_one_on($db, "SELECT COUNT(*) FROM matches_ WHERE Found_Report_ID = :r AND Status = 'Verified'", [':r' => $rid]));

[$db, $rid] = bm_listing(BM_PHONE_CLUE);
$last = '';
foreach (['iphone', 'iphone 15', 'red iphone', 'iphone 14 pro max red', 'iphone 15 pro max blue'] as $guess) {
    $last = bm_answer($db, $rid, 101, $guess)['result'];
}
T::eq('17.5 five near-miss answers close the claim', 'rejected', $last);
T::eq('17.6 the claim is Rejected with five attempts recorded',
    ['Rejected', 5], [bm_state($db, $rid, 101)['match'], bm_state($db, $rid, 101)['attempts']]);
$m = new MatchingService($db);
$claim = pdo_row_on($db, 'SELECT * FROM matches_ WHERE Found_Report_ID = :r AND Claimant_ID = 101', [':r' => $rid]);
T::eq('17.7 a correct answer after the lockout does not reopen it', 'locked',
    $m->verifyOwnership((int)$claim['Match_ID'], 'iphon 15 max red')['result']);
T::eq('17.8 and the report is still available to other claimants', 'Active', bm_state($db, $rid, 101)['report']);

// ---------------------------------------------------------------------------
// 18. Not a phone rule: a keychain, a watch, a bag, a hoodie and a card — both languages.
// ---------------------------------------------------------------------------
foreach ([
    // [clue, public title, category, answer, expected, label]
    ['blue leather keychain with a dolphin', 'Keys', 3, 'ميدالية مفاتيح جلد أزرق عليها دلفين', 'verified', 'English clue, Arabic answer'],
    ['ميدالية مفاتيح جلد أزرق عليها دلفين', 'Keys', 3, 'blue leather keychain with a dolphin', 'verified', 'Arabic clue, English answer'],
    ['blue leather keychain with a dolphin', 'Keys', 3, 'a dolphin keychain, leather, blue colour', 'verified', 'reordered'],
    ['blue leather keychain with a dolphin', 'Keys', 3, 'blue lether keychain with a dolphn', 'verified', 'one typing slip in each of two ordinary words'],
    ['blue leather keychain with a dolphin', 'Keys', 3, 'blue keychain with a dalphn', 'incorrect', 'two slips in one short word are another word, not a typo'],
    ['blue leather keychain with a dolphin', 'Keys', 3, 'ميدالية زرقاء', 'incorrect', 'insufficient evidence, in Arabic'],
    ['blue leather keychain with a dolphin', 'Keys', 3, 'red leather keychain with a dolphin', 'incorrect', 'a conflicting colour'],
    ['ساعة كاسيو سوداء عليها خدش على الزجاج وسير جلد بني', 'Watch', 7, 'black casio watch, scratch on the glass, brown leather strap', 'verified', 'Arabic clue, English answer'],
    ['black casio watch with a scratch on the glass and a brown leather strap', 'Watch', 7, 'ساعة كاسيو سوداء عليها خدش وسير بني', 'verified', 'English clue, partial Arabic answer'],
    ['black backpack with a broken zipper and a red ribbon on the handle', 'Bag', 4, 'شنطة ظهر سوداء السحاب مكسور وعليها شريطة حمراء', 'verified', 'English clue, Arabic answer'],
    ['black backpack with a broken zipper and a red ribbon on the handle', 'Bag', 4, 'black backpack', 'incorrect', 'only what anyone can see'],
    ['grey hoodie size M with a small coffee stain', 'Hoodie', 6, 'هودي رمادي مقاس M عليه بقعة قهوة', 'verified', 'English clue, Arabic answer'],
    ['grey hoodie size M with a small coffee stain', 'Hoodie', 6, 'grey hoodie with a coffee stain', 'verified', 'size omitted, the rest strong'],
    ['grey hoodie size M with a small coffee stain', 'Hoodie', 6, 'grey hoodie size XXL with a small coffee stain', 'incorrect', 'a conflicting size'],
    ['بطاقة جامعية رقمها ينتهي ب ٤٨٢١', 'Card', 2, 'my student card, number ends with 4821', 'verified', 'Arabic clue, English answer'],
    ['بطاقة جامعية رقمها ينتهي ب ٤٨٢١', 'Card', 2, 'my student card, number ends with 4812', 'incorrect', 'identifier digits transposed'],
    // a word spelled the way it sounds ("ph" as "f", "ck" as "k", a doubled letter) is one slip
    ['blue leather keychain with a dolphin', 'Keys', 3, 'blue keychain with a dolfin', 'verified', 'a word spelled the way it sounds is one slip'],
    ['apple iphone 15 pro max 256G RED', 'Phone', 1, 'ifone 15 max red', 'verified', 'the model name spelled the way it sounds'],
    ['black zara jacket with a ripped pocket and a striped lining', 'Jacket', 6, 'blak zara jaket, riped poket, stripped lining', 'verified',
        'several sound-alike slips at once'],
    ['black wallet with a ticket for the 23 bus and a photo of a cat', 'Wallet', 7, 'black wallet, tiket for bus 23, cat foto', 'verified',
        'ticket and photo by sound'],
    ['silver bracelet engraved with initials ph', 'Bracelet', 7, 'silver bracelet engraved with initials f', 'incorrect',
        'initials are never read by sound'],
    // the word for the kind of thing is evidence, but never the detail that settles it
    ['blue leather keychain with a dolphin', 'Keys', 3, 'blue leather keychain', 'incorrect', 'everything but the distinctive detail'],
    ['blue leather keychain with a dolphin', 'Keys', 3, 'blue keychain with a dolphin', 'verified', 'the material left out, the distinctive detail given'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('18.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 19. Public information is never evidence — translated, misspelled or repeated.
//     The listing already shows the phone's whole specification; the private clue is a
//     distinctive mark. Only the mark proves anything.
// ---------------------------------------------------------------------------
$PUB_TITLE = 'iPhone 15 Pro Max 256GB red';
$PUB_DESC  = 'A red Apple iPhone 15 Pro Max, 256 GB, found in Building A.';
$PUB_HINT  = 'Describe any marks or stickers on it.';
$MARK_CLUE = 'small crack on the top left corner and a cat sticker on the back';
foreach ([
    ['iPhone 15 Pro Max 256GB red', 'incorrect', 'the public title, word for word'],
    ['ايفون ١٥ برو ماكس ٢٥٦ جيجا احمر', 'incorrect', 'the public title, translated'],
    ['aple iphon 15 pro max 256 gb red building a', 'incorrect', 'the public text, misspelled'],
    ['red apple iphone 15 pro max 256gb with marks and stickers', 'incorrect', 'the public text plus the hint'],
    ['electronics phone found in building a', 'incorrect', 'category and location'],
    ['cracked top left corner, cat sticker on the back', 'verified', 'the private mark'],
    ['ايفون ١٥ برو ماكس احمر، فيه كسر في الزاوية اليسرى من فوق وملصق قطة على الظهر', 'verified', 'public text plus the private mark, in Arabic'],
] as $i => [$answer, $want, $label]) {
    [$db, $rid] = bm_listing($MARK_CLUE, $PUB_TITLE, $PUB_DESC, $PUB_HINT);
    T::eq('19.' . ($i + 1) . ' ' . $label . ' -> ' . $want, $want, bm_answer($db, $rid, 101, $answer)['result']);
}
// The same answer that verifies when the listing says only "Phone" must NOT verify when
// the listing itself already says all of it.
[$db, $rid] = bm_listing(BM_PHONE_CLUE, $PUB_TITLE, $PUB_DESC);
T::eq('19.8 an answer made only of what the listing shows cannot verify, even when it equals the clue',
    'incorrect', bm_answer($db, $rid, 101, 'apple iphone 15 pro max 256G RED')['result']);
// A clue that mixes the two: its public half is not evidence, its private half is.
$MIXED = 'apple iphone 15 pro max 256G RED with a cat sticker on the back';
foreach ([
    ['iphone 15 pro max 256gb red', 'incorrect', 'the public half of a mixed clue'],
    ['ايفون ١٥ برو ماكس ٢٥٦ جيجا احمر', 'incorrect', 'the public half, translated'],
    ['cat sticker on the back', 'verified', 'the private half alone'],
] as $i => [$answer, $want, $label]) {
    [$db, $rid] = bm_listing($MIXED, $PUB_TITLE, $PUB_DESC);
    T::eq('19.' . ($i + 9) . ' ' . $label . ' -> ' . $want, $want, bm_answer($db, $rid, 101, $answer)['result']);
}
// Every public field counts, not only the title: the hint, the category and the location, in
// both languages. Each clue below is nothing but one field's own words (recorded directly,
// as an older report might hold it) and is typed back exactly — and each is shown to verify
// on a listing that does NOT show those words, so the refusal is the field's doing.
foreach ([
    // [clue = answer, title, description, hint, category, location, expected, what is public]
    ['black leather', 'Found item', 'An item was handed in.', 'Is it the black leather one?', 8, 2, 'incorrect', 'the hint'],
    ['black leather', 'Found item', 'An item was handed in.', 'Describe it.', 8, 2, 'verified', 'the same words, not in the hint'],
    ['keys', 'Found item', 'An item was handed in.', null, 3, 2, 'incorrect', 'the category'],
    ['مفاتيح', 'Found item', 'An item was handed in.', null, 3, 2, 'incorrect', 'the category, in Arabic'],
    ['keys', 'Found item', 'An item was handed in.', null, 8, 2, 'verified', 'the same word, another category'],
    ['cafeteria', 'Found item', 'An item was handed in.', null, 8, 13, 'incorrect', 'the location'],
    ['الكافتيريا', 'Found item', 'An item was handed in.', null, 8, 13, 'incorrect', 'the location, in Arabic'],
    ['cafeteria', 'Found item', 'An item was handed in.', null, 8, 2, 'verified', 'the same word, another location'],
    ['umbrella', 'Found item', 'A black umbrella was handed in.', null, 8, 2, 'incorrect', 'the description'],
    ['umbrella', 'Found item', 'An item was handed in.', null, 8, 2, 'verified', 'the same word, not in the description'],
] as $i => [$clue, $title, $desc, $hint, $cat, $loc, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $desc, $hint, $cat, $loc);
    T::eq('19.' . ($i + 12) . ' a clue that is only ' . $label . ', typed back -> ' . $want, $want,
        bm_answer($db, $rid, 101, $clue)['result']);
}

// ---------------------------------------------------------------------------
// 20. Omission is allowed; contradiction, negation and a missing identifier are not.
// ---------------------------------------------------------------------------
$BRACELET = 'silver bracelet engraved with initials ng';
foreach ([
    [$BRACELET, 'Bracelet', 7, 'silver bracelet, NG engraved on it', 'verified', 'the identifier, reworded'],
    [$BRACELET, 'Bracelet', 7, 'اسوارة فضية محفور عليها الحروف NG', 'verified', 'the identifier, in an Arabic sentence'],
    [$BRACELET, 'Bracelet', 7, 'silver bracelet engraved with initials ab', 'incorrect', 'wrong initials'],
    [$BRACELET, 'Bracelet', 7, 'silver bracelet engraved with initials', 'incorrect', 'the engraved initials left out'],
    [$BRACELET, 'Bracelet', 7, 'silver bracelet engraved with initials ng nc nq ab', 'incorrect', 'a list of initials'],
    [BM_PHONE_CLUE, 'Phone', 1, 'iPhone 15 Pro Max 256GB, not red', 'incorrect', 'a negated detail'],
    [BM_PHONE_CLUE, 'Phone', 1, 'ايفون ١٥ برو ماكس ٢٥٦ جيجا مش احمر', 'incorrect', 'a negated detail, in Arabic'],
    [BM_PHONE_CLUE, 'Phone', 1, 'iPhone 15 or 14 Pro Max red', 'incorrect', 'two generations offered'],
    [BM_PHONE_CLUE, 'Phone', 1, 'iPhone 15 Pro Max red or blue', 'incorrect', 'two colours offered'],
    [BM_PHONE_CLUE, 'Phone', 1, 'samsung galaxy 15 pro max 256gb red', 'incorrect', 'a conflicting brand and model family'],
    [BM_PHONE_CLUE, 'Phone', 1, 'iPhone 15 Plus 256GB red', 'incorrect', 'a conflicting variant'],
    [BM_PHONE_CLUE, 'Phone', 1, 'red iPhone 15 Pro Max, no case on it', 'verified', 'negating something the clue never mentions'],
    ['black bag, no logo, torn left strap', 'Bag', 4, 'black bag with a torn left strap and no logo', 'verified', 'a recorded absence, repeated'],
    ['black bag, no logo, torn left strap', 'Bag', 4, 'black bag with a big logo and a torn left strap', 'incorrect', 'a recorded absence, contradicted'],
    ['black bag, no logo, torn left strap', 'Bag', 4, 'black bag with a torn right strap', 'incorrect', 'left against right'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('20.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 21. Typo tolerance is for ordinary words only. Numbers, codes and capacities are exact.
// ---------------------------------------------------------------------------
$GALAXY = 'samsung galaxy a52 black with a cracked corner';
foreach ([
    [$GALAXY, 'samsng galaxy a52 blak, craked corner', 'verified', 'typos in three ordinary words'],
    [$GALAXY, 'samsung galaxy a53 black with a cracked corner', 'incorrect', 'a model code one character off'],
    [$GALAXY, 'samsung galaxy a25 black with a cracked corner', 'incorrect', 'a model code transposed'],
    [BM_PHONE_CLUE, 'iphone 16 pro max 256gb red', 'incorrect', 'a generation one digit off'],
    [BM_PHONE_CLUE, 'iphone 15 pro max 265gb red', 'incorrect', 'a capacity transposed'],
    [BM_PHONE_CLUE, 'ايفونن ١٥ برو ماكس احمر', 'verified', 'an Arabic typo in an ordinary word'],
] as $i => [$clue, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue);
    T::eq('21.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 22. Each concept counts once: repetition, synonyms and translations add nothing.
// ---------------------------------------------------------------------------
foreach ([
    'iphone iphone ايفون آيفون red red أحمر حمراء' => 'the same two details eight times',
    'apple apple ابل آبل iphone phone هاتف'        => 'a brand its model already implies',
    'red أحمر حمراء احمر RED Red'                  => 'one colour six ways',
] as $answer => $why) {
    [$db, $rid] = bm_listing(BM_PHONE_CLUE);
    T::eq('22 refused (' . $why . ')', 'incorrect', bm_answer($db, $rid, 101, (string)$answer)['result']);
}

// ---------------------------------------------------------------------------
// 23. Nothing about the comparison leaves the server.
// ---------------------------------------------------------------------------
[$db, $rid] = bm_listing(BM_PHONE_CLUE);
$log = new ActivityLog($db);
$svc = new ResponseService($db, new MatchingService($db, $log), new NotificationService($db), $log);
$report = pdo_row_on($db, 'SELECT * FROM reports WHERE Report_ID = :r', [':r' => $rid]);
$user = pdo_row_on($db, 'SELECT User_ID, Full_Name, Role FROM users WHERE User_ID = 101');
$miss = $svc->respondMine($report, $user, ['message' => 'hello', 'attachment_id' => null,
    'answer' => 'iPhone 15 Pro Max 256GB blue', 'linked_lost_id' => null]);
$hit = $svc->respondMine($report, $user, ['message' => 'hello', 'attachment_id' => null,
    'answer' => 'iphon 15 max red', 'linked_lost_id' => null]);
T::eq('23.1 a refused answer reports only the generic outcome fields',
    ['attempts_left', 'error', 'match_id', 'ok', 'response_id', 'result'], (function (array $r): array {
        $k = array_keys($r); sort($k); return $k;
    })($miss));
T::eq('23.2 so does a verified one', ['attempts_left', 'error', 'match_id', 'ok', 'response_id', 'result'],
    (function (array $r): array { $k = array_keys($r); sort($k); return $k; })($hit));
T::eq('23.3 the refusal carries the remaining attempts and nothing else numeric', 4, (int)$miss['attempts_left']);
$dump = '';
foreach (['activity_log', 'notifications', 'report_responses', 'matches_', 'messages', 'custody', 'custody_events'] as $table) {
    foreach (pdo_all_on($db, "SELECT * FROM $table") as $row) {
        $dump .= ' ' . implode(' ', array_map('strval', array_filter($row, 'is_scalar')));
    }
}
$dumpLower = mb_strtolower($dump);
foreach (['256', 'pro max', 'iphon', 'blue', 'apple'] as $needle) {
    T::check("23.4 no stored row anywhere contains the clue or answer fragment “{$needle}”",
        !str_contains($dumpLower, $needle));
}
T::check('23.5 the activity log recorded the attempts by action name only',
    (int)pdo_one_on($db, "SELECT COUNT(*) FROM activity_log WHERE Action IN ('CLAIM_ATTEMPT_FAILED','CLAIM_VERIFIED')") === 2);

// ---------------------------------------------------------------------------
// 24. The 255-character cap is still enforced before anything is compared.
// ---------------------------------------------------------------------------
[$db, $rid] = bm_listing(BM_PHONE_CLUE);
$padded = str_repeat('x ', 128) . 'iphone 15 pro max 256gb red';   // the real answer starts at character 257
T::eq('24.1 details typed beyond the 255-character cap are never read', 'incorrect',
    bm_answer($db, $rid, 101, $padded)['result']);
[$db, $rid] = bm_listing(BM_PHONE_CLUE);
T::eq('24.2 an answer of exactly the right details inside the cap verifies', 'verified',
    bm_answer($db, $rid, 101, 'iphone 15 pro max 256gb red')['result']);

// ===========================================================================
// 25 onwards — THE REAL ENDPOINTS, OVER HTTP.
//
// Everything above calls the service the controller calls. These groups go one layer
// further out: a real PHP web server is started on a loopback port against a scratch
// database, and each case is the conversation a browser has — sign in, open the report,
// read the CSRF token out of the form, POST the answer, follow the redirect and read the
// page that comes back. Three routes reach verifyOwnership() and each one is driven:
// reports/respond (the "Prove ownership" form), claim/verify (the older route) and
// responses/verify (the owner of a LOST report answering somebody who found it).
//
// The server is handed DB_DSN and UPLOAD_DIR in its environment, which config.php reads
// before .env — so it can only ever open the scratch database created here. Group 30
// checks that the project's own database file was not touched.
// ===========================================================================

/** A throwaway copy of the site: its own database, upload folder and web server. */
final class BmSite
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    public ?PDO $db = null;
    public string $dir = '';
    public bool $up = false;
    public string $seen = '';            // every page received, for the leak checks
    public int $requests = 0;
    private int $port = 0;
    private string $pass;                // throwaway; scratch accounts only, never printed
    /** @var resource|null */
    private $proc = null;
    /** @var array<string, array<string,string>> one cookie jar per person */
    private array $jar = [];
    /** @var array<string,int> */
    private array $ids = [];

    public function __construct()
    {
        global $ROOT;
        $this->pass = bin2hex(random_bytes(12));
        $this->dir = sys_get_temp_dir() . '/clf_blind_http_' . bin2hex(random_bytes(4));
        @mkdir($this->dir . '/uploads', 0770, true);
        if (test_engine() === 'mysql') {
            [$dsn, $user, $pass] = [(string)getenv('TEST_DB_DSN'), (string)getenv('TEST_DB_USER'), (string)getenv('TEST_DB_PASS')];
            $this->db = fresh_db();
        } else {
            [$dsn, $user, $pass] = ['sqlite:' . $this->dir . '/site.sqlite', '', ''];
            $this->db = Database::connect($dsn);
            run_sql_file($this->db, $ROOT . '/sql/schema.sqlite.sql');
            run_sql_file($this->db, $ROOT . '/sql/seed.sql');
        }
        $probe = @stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            return;
        }
        $name = (string)stream_socket_get_name($probe, false);
        fclose($probe);
        $this->port = (int)substr($name, (int)strrpos($name, ':') + 1);

        $env = array_merge(getenv(), [
            'DB_DSN' => $dsn, 'DB_USER' => $user, 'DB_PASS' => $pass,
            'UPLOAD_DIR' => $this->dir . '/uploads',
            'APP_DEBUG' => '0', 'DEMO_MODE' => '1', 'MAX_CLAIM_ATTEMPTS' => '5', 'MEU_EMAIL_DOMAINS' => 'meu.edu.jo',
        ]);
        $log = ['file', $this->dir . '/server.log', 'a'];
        $proc = @proc_open(
            [PHP_BINARY, '-d', 'error_log=' . $this->dir . '/php-errors.log', '-S', '127.0.0.1:' . $this->port, '-t', $ROOT . '/public'],
            [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => $log, 2 => $log],
            $pipes, $ROOT, $env
        );
        if (!is_resource($proc)) {
            return;
        }
        $this->proc = $proc;
        $deadline = microtime(true) + 10.0;
        do {
            $c = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $en, $es, 0.25);
            if ($c !== false) {
                fclose($c);
                $this->up = true;
                break;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
    }

    public function stop(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc);
            proc_close($this->proc);
        }
        $this->proc = null;
        $this->db = null;
        $this->up = false;
        // Only ever the folder this object made, under the system temp directory.
        if ($this->dir !== '' && str_starts_with($this->dir, sys_get_temp_dir()) && str_contains($this->dir, '/clf_blind_http_')
            && is_dir($this->dir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->dir);
        }
        $this->dir = '';
    }

    /** Everything the server wrote: its access log and PHP's error log. */
    public function logs(): string
    {
        return (string)@file_get_contents($this->dir . '/server.log') . "\n" . (string)@file_get_contents($this->dir . '/php-errors.log');
    }

    /** The scratch account of this name, created and signed in on first use. */
    public function person(string $as, string $role = 'Student'): int
    {
        if (!isset($this->ids[$as])) {
            $email = 'bm.' . $as . '@meu.edu.jo';
            $this->db->prepare(
                "INSERT INTO users (Full_Name, Email, Password_Hash, Role, Account_Status, Email_Verified_At)
                 VALUES (:n, :e, :h, :r, 'Active', :t)"
            )->execute([':n' => 'Test ' . ucfirst($as), ':e' => $email, ':r' => $role,
                        ':h' => password_hash($this->pass, PASSWORD_BCRYPT, ['cost' => 4]), ':t' => gmdate('Y-m-d H:i:s')]);
            $this->ids[$as] = (int)$this->db->lastInsertId();
            $page = $this->get($as, 'login');
            $this->post($as, 'login', [], ['_csrf' => self::token($page['body']), 'email' => $email, 'password' => $this->pass]);
        }
        return $this->ids[$as];
    }

    /**
     * A FOUND report by $finder with a private clue and a protected photograph on disk.
     * @return array{0:int,1:int} report id, image id
     */
    public function listing(string $finder, string $clue, string $title = 'Phone', string $desc = 'Phone',
                            ?string $hint = null, int $categoryId = 1, int $locationId = 2): array
    {
        $this->db->prepare("INSERT INTO reports (User_ID, Category_ID, Location_ID, Report_Type, Title, Description, Status)
                            VALUES (:u, :c, :l, 'Found', :t, :d, 'Active')")
                 ->execute([':u' => $this->person($finder), ':c' => $categoryId, ':l' => $locationId, ':t' => $title, ':d' => $desc]);
        $rid = (int)$this->db->lastInsertId();
        $this->db->prepare('INSERT INTO found_item_security (Report_ID, Secret_Clue, Clue_Prompt) VALUES (:r, :c, :p)')
                 ->execute([':r' => $rid, ':c' => $clue, ':p' => $hint]);
        $this->db->prepare('INSERT INTO report_images (Report_ID, File_Path, Is_Protected) VALUES (:r, :f, 1)')
                 ->execute([':r' => $rid, ':f' => $rid . '/proof.png']);
        $img = (int)$this->db->lastInsertId();
        @mkdir($this->dir . '/uploads/' . $rid, 0770, true);
        file_put_contents($this->dir . '/uploads/' . $rid . '/proof.png', base64_decode(self::PNG));
        return [$rid, $img];
    }

    /** A LOST report by $owner. */
    public function lost(string $owner, string $title, string $desc = 'I lost it on campus.', int $categoryId = 1): int
    {
        $this->db->prepare("INSERT INTO reports (User_ID, Category_ID, Location_ID, Report_Type, Title, Description, Status)
                            VALUES (:u, :c, 2, 'Lost', :t, :d, 'Active')")
                 ->execute([':u' => $this->person($owner), ':c' => $categoryId, ':t' => $title, ':d' => $desc]);
        return (int)$this->db->lastInsertId();
    }

    public function get(string $as, string $route, array $params = []): array
    {
        return $this->send($as, 'GET', $route, $params);
    }

    /** @param bool $form true sends multipart/form-data with the empty file input a browser adds */
    public function post(string $as, string $route, array $params, array $fields, bool $form = false): array
    {
        return $this->send($as, 'POST', $route, $params, $fields, $form);
    }

    /** GET the page a redirect points at. */
    public function follow(string $as, array $res): array
    {
        parse_str((string)parse_url($res['location'], PHP_URL_QUERY), $q);
        $route = (string)($q['r'] ?? '');
        unset($q['r']);
        return $res['status'] === 302 && $route !== '' ? $this->get($as, $route, $q) : ['status' => 0, 'location' => '', 'type' => '', 'body' => ''];
    }

    /** The route a redirect points at. */
    public static function routeOf(array $res): string
    {
        parse_str((string)parse_url($res['location'], PHP_URL_QUERY), $q);
        return (string)($q['r'] ?? '');
    }

    /** The CSRF token a page's forms carry. */
    public static function token(string $html): string
    {
        return preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $html, $m) === 1 ? $m[1] : '';
    }

    /** @return array{status:int, location:string, type:string, body:string} */
    private function send(string $as, string $method, string $route, array $params, array $fields = [], bool $form = false): array
    {
        $out = ['status' => 0, 'location' => '', 'type' => '', 'body' => ''];
        if (!$this->up) {
            return $out;
        }
        $head = [$method . ' /index.php?' . http_build_query(['r' => $route] + $params) . ' HTTP/1.1',
                 'Host: 127.0.0.1:' . $this->port, 'Connection: close', 'Accept: text/html,*/*', 'Accept-Language: en'];
        $body = '';
        if ($method === 'POST') {
            if ($form) {
                $b = '----clfTest' . bin2hex(random_bytes(8));
                foreach ($fields as $k => $v) {
                    $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
                }
                $body .= "--$b\r\nContent-Disposition: form-data; name=\"image\"; filename=\"\"\r\n"
                       . "Content-Type: application/octet-stream\r\n\r\n\r\n--$b--\r\n";
                $head[] = 'Content-Type: multipart/form-data; boundary=' . $b;
            } else {
                $body = http_build_query($fields);
                $head[] = 'Content-Type: application/x-www-form-urlencoded';
            }
            $head[] = 'Content-Length: ' . strlen($body);
        }
        $cookies = [];
        foreach ($this->jar[$as] ?? [] as $k => $v) {
            $cookies[] = $k . '=' . $v;
        }
        if ($cookies) {
            $head[] = 'Cookie: ' . implode('; ', $cookies);
        }
        $sock = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $en, $es, 10);
        if ($sock === false) {
            return $out;
        }
        stream_set_timeout($sock, 30);
        fwrite($sock, implode("\r\n", $head) . "\r\n\r\n" . $body);
        $raw = (string)stream_get_contents($sock);
        fclose($sock);
        $this->requests++;

        [$h, $payload] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $h);
        $out['status'] = preg_match('#^HTTP/\S+ (\d{3})#', $lines[0], $m) === 1 ? (int)$m[1] : 0;
        $chunked = false;
        foreach (array_slice($lines, 1) as $line) {
            [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
            $k = strtolower(trim($k));
            $v = trim($v);
            if ($k === 'set-cookie') {
                [$ck, $cv] = array_pad(explode('=', explode(';', $v, 2)[0], 2), 2, '');
                if ($cv === '' || $cv === 'deleted') {
                    unset($this->jar[$as][trim($ck)]);
                } else {
                    $this->jar[$as][trim($ck)] = $cv;
                }
            } elseif ($k === 'location') {
                $out['location'] = $v;
            } elseif ($k === 'content-type') {
                $out['type'] = $v;
            } elseif ($k === 'transfer-encoding' && stripos($v, 'chunked') !== false) {
                $chunked = true;
            }
        }
        if ($chunked) {
            $plain = '';
            while (preg_match('/^([0-9a-fA-F]+)[^\r\n]*\r\n/', $payload, $cm) === 1 && hexdec($cm[1]) > 0) {
                $plain .= substr($payload, strlen($cm[0]), (int)hexdec($cm[1]));
                $payload = substr($payload, strlen($cm[0]) + (int)hexdec($cm[1]) + 2);
            }
            $payload = $plain;
        }
        $out['body'] = $payload;
        if (!str_starts_with($out['type'], 'image/')) {
            $this->seen .= "\n" . $payload;
        }
        return $out;
    }
}

/** Which of the application's own outcome messages a page shows. */
function bm_http_says(string $html): string
{
    $known = [
        'verified' => t('claim.verified'), 'rejected' => t('claim.rejected'), 'locked' => t('claim.locked'),
        'competing' => t('claim.competing'), 'closed' => t('claim.closed'), 'blank' => t('respond.err.answer_required'),
        'own' => t('respond.refuse.own_report'), 'matched' => t('respond.refuse.already_matched'),
        'self' => t('val.self_claim'), 'not_private' => t('val.clue_not_private'), 'sent' => t('respond.sent'),
    ];
    for ($n = 0; $n <= 5; $n++) {
        $known['incorrect:' . $n] = t('claim.incorrect', ['count' => $n]);
    }
    $found = [];
    foreach ($known as $name => $message) {
        if (str_contains($html, e($message))) {
            $found[] = $name;
        }
    }
    return implode('+', $found);
}

/**
 * One person answers one found report through a real endpoint, and everything a browser
 * and the database show afterwards is read back.
 */
function bm_http_claim(BmSite $site, string $as, int $rid, int $img, string $answer, string $route = 'reports/respond'): array
{
    $uid = $site->person($as);
    $page = $site->get($as, 'reports/view', ['id' => $rid]);
    $photoBefore = $site->get($as, 'image', ['id' => $img])['status'];
    $token = BmSite::token($page['body']);
    $res = $route === 'claim/verify'
        ? $site->post($as, 'claim/verify', ['report_id' => $rid], ['_csrf' => $token, 'answer' => $answer])
        : $site->post($as, 'reports/respond', [], ['_csrf' => $token, 'report_id' => (string)$rid, 'answer' => $answer, 'message' => ''], true);
    $landing = $site->follow($as, $res);
    $m = pdo_row_on($site->db, 'SELECT * FROM matches_ WHERE Found_Report_ID = :r AND Claimant_ID = :u', [':r' => $rid, ':u' => $uid]);
    return [
        'form'     => str_contains($page['body'], 'name="answer"'),
        'before'   => $photoBefore,
        'http'     => $res['status'],
        'to'       => BmSite::routeOf($res),
        'says'     => bm_http_says($landing['body']),
        'match'    => $m === null ? 'none' : (string)$m['Status'],
        'attempts' => $m === null ? 0 : (int)$m['Attempt_Count'],
        'report'   => (string)pdo_one_on($site->db, 'SELECT Status FROM reports WHERE Report_ID = :r', [':r' => $rid]),
        'chats'    => (int)pdo_one_on($site->db,
            'SELECT COUNT(*) FROM conversations c JOIN matches_ m ON m.Match_ID = c.Match_ID WHERE m.Found_Report_ID = :r', [':r' => $rid]),
        'custody'  => (int)pdo_one_on($site->db,
            'SELECT COUNT(*) FROM custody k JOIN matches_ m ON m.Match_ID = k.Match_ID WHERE m.Found_Report_ID = :r', [':r' => $rid]),
        'photo'    => $site->get($as, 'image', ['id' => $img])['status'],
        'chat'     => $m === null ? 0 : $site->get($as, 'chat', ['match_id' => (int)$m['Match_ID']])['status'],
    ];
}

// What a browser sees and the database holds after a verified claim, and after a refused one.
// 'before' is the protected photograph requested before answering; 'photo' the same request after.
const BM_HTTP_VERIFIED = ['form' => true, 'before' => 404, 'http' => 302, 'to' => 'chat', 'says' => 'verified',
    'match' => 'Verified', 'attempts' => 0, 'report' => 'Matched', 'chats' => 1, 'custody' => 1, 'photo' => 200, 'chat' => 200];
const BM_HTTP_REFUSED = ['form' => true, 'before' => 404, 'http' => 302, 'to' => 'reports/view', 'says' => 'incorrect:4',
    'match' => 'Pending', 'attempts' => 1, 'report' => 'Active', 'chats' => 0, 'custody' => 0, 'photo' => 404, 'chat' => 403];

$liveDb = $ROOT . '/data/app.sqlite';
$liveBefore = is_file($liveDb) ? md5_file($liveDb) : 'absent';

$site = new BmSite();
register_shutdown_function([$site, 'stop']);
T::check('25.0 a scratch web server is running on a loopback port (engine: ' . test_engine() . ')', $site->up);
T::check('25.0b a scratch account can sign in to it, so it is reading the scratch database',
    $site->person('finder') > 0 && $site->get('finder', 'dashboard')['status'] === 200);

// ---------------------------------------------------------------------------
// 25. reports/respond — the "Prove ownership" form. The required examples, both directions.
// ---------------------------------------------------------------------------
$n = 0;
foreach ([
    [BM_PHONE_CLUE, 'iphon 15 max red'],
    [BM_PHONE_CLUE, 'ايفون ١٥ برو ماكس احمر'],
    [BM_PHONE_CLUE, 'آيفون 15 برو ماكس أحمر'],
    [BM_PHONE_CLUE, 'RED iPhone 15 Max'],
    [BM_PHONE_CLUE, 'ايفون 15 max red'],
    [BM_PHONE_CLUE, 'iPhone 15 Pro Max 256 GB red'],
    [BM_PHONE_CLUE_AR, 'iphon 15 max red'],
    [BM_PHONE_CLUE_AR, 'ايفون ١٥ برو ماكس احمر'],
] as $i => [$clue, $answer]) {
    [$rid, $img] = $site->listing('finder', $clue);
    T::eq('25.' . ($i + 1) . ' POST reports/respond verifies “' . $answer . '” against ' . ($clue === BM_PHONE_CLUE ? 'the English clue' : 'the Arabic clue')
        . ': redirect to the chat, claim Verified, report Matched, photo and chat unlocked',
        BM_HTTP_VERIFIED, bm_http_claim($site, 'owner' . intdiv($n++, 8), $rid, $img, $answer));
}

// ---------------------------------------------------------------------------
// 26. reports/respond — the required refusals. Generic feedback, report still available,
//     photograph and chat still locked.
// ---------------------------------------------------------------------------
foreach ([
    'iphone', 'red phone', 'ايفون ١٥', 'iPhone 14 Pro Max 256GB red', 'iPhone 15 Pro Max 256GB blue',
    'iPhone 15 Pro Max 128GB red', 'iPhone 15 Pro Max red blue black white',
    'phone phone phone mobile هاتف موبايل phone',
    'iphone samsung huawei red blue black white gold 64 128 256 512 pro max plus ultra',
] as $i => $answer) {
    [$rid, $img] = $site->listing('finder', BM_PHONE_CLUE);
    T::eq('26.' . ($i + 1) . ' POST reports/respond refuses “' . $answer . '”: generic message, claim Pending, report Active, nothing unlocked',
        BM_HTTP_REFUSED, bm_http_claim($site, 'owner' . intdiv($n++, 8), $rid, $img, $answer));
}
[$rid, $img] = $site->listing('finder', BM_PHONE_CLUE);
T::eq('26.10 a blank answer is turned away before it becomes a claim or costs an attempt',
    ['form' => true, 'before' => 404, 'http' => 302, 'to' => 'reports/view', 'says' => 'blank', 'match' => 'none',
     'attempts' => 0, 'report' => 'Active', 'chats' => 0, 'custody' => 0, 'photo' => 404, 'chat' => 0],
    bm_http_claim($site, 'owner' . intdiv($n++, 8), $rid, $img, "  \t "));

// The attempt limit, the one-winner rule and the self-claim rule, at the endpoint.
[$rid, $img] = $site->listing('finder', BM_PHONE_CLUE);
$seq = [];
foreach (['iphone', 'iphone 15', 'red iphone', 'iphone 14 pro max red', 'iphone 15 pro max blue', 'iphon 15 max red'] as $guess) {
    $r = bm_http_claim($site, 'guesser', $rid, $img, $guess);
    $seq[] = $r['says'] . '/' . $r['match'] . '/' . $r['attempts'];
}
T::eq('26.11 five wrong answers close the claim, and the right answer afterwards does not reopen it',
    ['incorrect:4/Pending/1', 'incorrect:3/Pending/2', 'incorrect:2/Pending/3', 'incorrect:1/Pending/4',
     'rejected/Rejected/5', 'locked/Rejected/5'], $seq);
T::eq('26.12 the report is still Active, so the real owner can still prove it', BM_HTTP_VERIFIED,
    bm_http_claim($site, 'owner' . intdiv($n++, 8), $rid, $img, 'ايفون ١٥ برو ماكس احمر'));
$late = bm_http_claim($site, 'latecomer', $rid, $img, 'iphon 15 max red');
T::eq('26.13 once somebody is verified, a second correct answer from another person is refused',
    ['matched', 'none', 0], [$late['says'], $late['match'], $late['photo'] === 200 ? 1 : 0]);
[$rid, $img] = $site->listing('finder', BM_PHONE_CLUE);
$own = bm_http_claim($site, 'finder', $rid, $img, 'apple iphone 15 pro max 256G RED');
T::eq('26.14 the finder cannot claim their own report, even with the clue word for word',
    ['own', 'none', 'Active'], [$own['says'], $own['match'], $own['report']]);

// ---------------------------------------------------------------------------
// 27. claim/verify — the older route reaches the same rule.
// ---------------------------------------------------------------------------
foreach ([
    ['iphon 15 max red', BM_HTTP_VERIFIED],
    ['ايفون ١٥ برو ماكس احمر', BM_HTTP_VERIFIED],
    ['iPhone 15 Pro Max 256GB blue', BM_HTTP_REFUSED],
    ['ايفون ١٥', BM_HTTP_REFUSED],
] as $i => [$answer, $want]) {
    [$rid, $img] = $site->listing('finder', BM_PHONE_CLUE);
    T::eq('27.' . ($i + 1) . ' POST claim/verify ' . ($want === BM_HTTP_VERIFIED ? 'verifies' : 'refuses') . ' “' . $answer . '”',
        $want, bm_http_claim($site, 'legacy', $rid, $img, $answer, 'claim/verify'));
}
[$rid, $img] = $site->listing('finder', BM_PHONE_CLUE_AR);
T::eq('27.5 POST claim/verify, Arabic clue, English answer', BM_HTTP_VERIFIED,
    bm_http_claim($site, 'legacy', $rid, $img, 'iphon 15 max red', 'claim/verify'));

// ---------------------------------------------------------------------------
// 28. responses/verify — somebody answers a LOST report with "I found it" and records a
//     clue; the owner of the lost report then proves the item is theirs.
// ---------------------------------------------------------------------------
$foundIt = static function (BmSite $site, string $finder, int $lostId, string $clue, string $hint = ''): array {
    $site->person($finder);
    $page = $site->get($finder, 'reports/view', ['id' => $lostId]);
    $res = $site->post($finder, 'reports/respond', [], [
        '_csrf' => BmSite::token($page['body']), 'report_id' => (string)$lostId, 'message' => 'I think I have it.',
        'location_id' => '', 'found_on' => '', 'clue' => $clue, 'clue_prompt' => $hint, 'existing_found_id' => '',
        'title' => '', 'description' => '',
    ], true);
    $row = pdo_row_on($site->db, "SELECT * FROM report_responses WHERE Report_ID = :r AND Kind = 'Found_It' AND Responder_ID = :u",
        [':r' => $lostId, ':u' => $site->person($finder)]);
    return ['says' => bm_http_says($site->follow($finder, $res)['body']), 'response' => $row === null ? 0 : (int)$row['Response_ID'],
            'found' => $row === null ? 0 : (int)$row['Linked_Report_ID']];
};
$ownerVerifies = static function (BmSite $site, string $owner, int $lostId, array $sent, string $answer): array {
    $page = $site->get($owner, 'responses/verify', ['id' => $sent['response']]);
    $res = $site->post($owner, 'responses/verify', ['id' => $sent['response']], ['_csrf' => BmSite::token($page['body']), 'answer' => $answer]);
    $m = pdo_row_on($site->db, 'SELECT * FROM matches_ WHERE Found_Report_ID = :r AND Claimant_ID = :u',
        [':r' => $sent['found'], ':u' => $site->person($owner)]);
    return [
        'form'     => str_contains($page['body'], 'name="answer"') && str_contains($page['body'], e(t('respond.answer_help'))),
        'to'       => BmSite::routeOf($res),
        'says'     => bm_http_says($site->follow($owner, $res)['body']),
        'match'    => $m === null ? 'none' : (string)$m['Status'],
        'attempts' => $m === null ? 0 : (int)$m['Attempt_Count'],
        'lost'     => (string)pdo_one_on($site->db, 'SELECT Status FROM reports WHERE Report_ID = :r', [':r' => $lostId]),
        'found'    => (string)pdo_one_on($site->db, 'SELECT Status FROM reports WHERE Report_ID = :r', [':r' => $sent['found']]),
        'chats'    => (int)pdo_one_on($site->db,
            'SELECT COUNT(*) FROM conversations c JOIN matches_ m ON m.Match_ID = c.Match_ID WHERE m.Found_Report_ID = :r', [':r' => $sent['found']]),
    ];
};
$BM_OWNER_VERIFIED = ['form' => true, 'to' => 'chat', 'says' => 'verified', 'match' => 'Verified', 'attempts' => 0,
                      'lost' => 'Matched', 'found' => 'Matched', 'chats' => 1];

$lostId = $site->lost('loser1', 'Lost phone');
$sent = $foundIt($site, 'helper', $lostId, BM_PHONE_CLUE, 'Describe the phone');
T::eq('28.1 the "I found it" form records the response and the private clue',
    ['sent', BM_PHONE_CLUE], [$sent['says'], (string)pdo_one_on($site->db,
        'SELECT Secret_Clue FROM found_item_security WHERE Report_ID = :r', [':r' => $sent['found']])]);
T::eq('28.2 POST responses/verify verifies the owner’s natural English answer', $BM_OWNER_VERIFIED,
    $ownerVerifies($site, 'loser1', $lostId, $sent, 'iphon 15 max red'));

$lostId = $site->lost('loser2', 'Lost phone');
$sent = $foundIt($site, 'helper', $lostId, BM_PHONE_CLUE);
T::eq('28.3 POST responses/verify refuses a conflicting colour with the generic message; both reports stay Active',
    ['form' => true, 'to' => 'reports/responses', 'says' => 'incorrect:4', 'match' => 'Pending', 'attempts' => 1,
     'lost' => 'Active', 'found' => 'Active', 'chats' => 0],
    $ownerVerifies($site, 'loser2', $lostId, $sent, 'iPhone 15 Pro Max 256GB blue'));
T::eq('28.4 a blank answer there is turned away and does not cost one of the five attempts',
    ['blank', 'Pending', 1], array_values(array_intersect_key(
        $ownerVerifies($site, 'loser2', $lostId, $sent, '   '), ['says' => 0, 'match' => 0, 'attempts' => 0])));
T::eq('28.5 and the same owner then verifies in Arabic, on the same claim',
    ['form' => true, 'to' => 'chat', 'says' => 'verified', 'match' => 'Verified', 'attempts' => 1,
     'lost' => 'Matched', 'found' => 'Matched', 'chats' => 1],
    $ownerVerifies($site, 'loser2', $lostId, $sent, 'ايفون ١٥ برو ماكس احمر'));

$lostId = $site->lost('loser3', 'هاتف مفقود', 'ضاع مني في الجامعة.');
$sent = $foundIt($site, 'helper', $lostId, BM_PHONE_CLUE_AR);
T::eq('28.6 POST responses/verify, Arabic clue, English answer', $BM_OWNER_VERIFIED,
    $ownerVerifies($site, 'loser3', $lostId, $sent, 'iphon 15 max red'));

// ---------------------------------------------------------------------------
// 29. A clue that only repeats the listing is refused when it is recorded, on both forms,
//     because nobody could ever be verified against it.
// ---------------------------------------------------------------------------
$lostId = $site->lost('loser4', 'Lost black wallet', 'A black wallet, lost near the library.', 3);
$reportsBefore = (int)pdo_one_on($site->db, 'SELECT COUNT(*) FROM reports');
$sent = $foundIt($site, 'helper', $lostId, 'محفظة سوداء');
T::eq('29.1 "I found it" with a clue that is only the lost report’s own title, translated: refused, nothing created',
    ['not_private', 0, $reportsBefore], [$sent['says'], $sent['response'], (int)pdo_one_on($site->db, 'SELECT COUNT(*) FROM reports')]);
$sent = $foundIt($site, 'helper', $lostId, 'black wallet with a torn corner and a gym card inside');
T::eq('29.2 the same form with a clue that adds private details is accepted', 'sent', $sent['says']);

$newFound = static function (BmSite $site, string $as, string $title, string $clue): array {
    $site->person($as);
    $page = $site->get($as, 'reports/new');
    $res = $site->post($as, 'reports/new', [], [
        '_csrf' => BmSite::token($page['body']), 'report_type' => 'Found', 'title' => $title, 'category_id' => '1',
        'location_id' => '2', 'description' => 'Found near the library entrance.', 'secret_clue' => $clue, 'clue_prompt' => '',
    ], true);
    return ['http' => $res['status'], 'says' => bm_http_says($res['body']), 'to' => BmSite::routeOf($res),
            'saved' => (int)pdo_one_on($site->db, 'SELECT COUNT(*) FROM found_item_security WHERE Secret_Clue = :c', [':c' => $clue])];
};
T::eq('29.3 the report form refuses a clue that is the public title in the other language, and saves nothing',
    ['http' => 200, 'says' => 'not_private', 'to' => '', 'saved' => 0],
    $newFound($site, 'helper', 'Black leather wallet', 'محفظة جلد لونها أسود'));
T::eq('29.4 the same report with a private mark added to the clue is saved',
    ['http' => 302, 'says' => '', 'to' => 'reports/view', 'saved' => 1],
    $newFound($site, 'helper', 'Black leather wallet', 'محفظة جلد لونها أسود فيها بطاقة نادي وزاويتها ممزقة'));

// ---------------------------------------------------------------------------
// 30. Nothing about the comparison left the server in any page, notification or log.
// ---------------------------------------------------------------------------
// The other pages a person might look for it on: the finder's response list and
// notifications, a claimant's own lists, and an administrator's screens.
[$rid, $img] = $site->listing('finder', BM_PHONE_CLUE, 'Phone', 'Phone', 'Describe the phone');
bm_http_claim($site, 'owner9', $rid, $img, 'iPhone 15 Pro Max 256GB blue');
bm_http_claim($site, 'owner9', $rid, $img, 'iphon 15 max red');
$site->person('boss', 'Admin');
$pages = [];
foreach ([['finder', 'reports/responses', ['id' => $rid]], ['finder', 'notifications', []], ['finder', 'reports/mine', []],
          ['finder', 'reports/view', ['id' => $rid]], ['owner9', 'responses/mine', []], ['owner9', 'matches/mine', []],
          ['owner9', 'notifications', []], ['boss', 'admin/activity', []], ['boss', 'admin/reports', []], ['boss', 'admin', []],
          ['boss', 'reports/view', ['id' => $rid]]] as [$who, $route, $params]) {
    $pages[$who . ' ' . $route] = $site->get($who, $route, $params)['status'];
}
T::eq('30.1 the finder’s, the claimant’s and the administrator’s pages all load', array_fill_keys(array_keys($pages), 200), $pages);

$everything = mb_strtolower($site->seen);
$leaks = [];
foreach ([BM_PHONE_CLUE, BM_PHONE_CLUE_AR, 'iphon 15 max red', 'ايفون ١٥ برو ماكس احمر', 'iPhone 15 Pro Max 256GB blue',
          'iPhone 15 Pro Max 128GB red', 'red blue black white', '256g', 'pro max', 'برو ماكس',
          'insufficient_evidence', 'contradiction', 'matched_weight', 'private_weight', 'unsupported', 'coverage'] as $needle) {
    if (str_contains($everything, mb_strtolower($needle))) {
        $leaks[] = $needle;
    }
}
T::eq('30.2 no page received in ' . ($site->requests > 0 ? 'any' : 'NO') . ' request shows the clue, an answer, a score or a reason', [], $leaks);
T::check('30.3 the pages were really read (more than 250 requests, more than a megabyte of HTML)',
    $site->requests > 250 && strlen($site->seen) > 1000000, $site->requests . ' requests, ' . strlen($site->seen) . ' bytes');

$logs = $site->logs();
$logLeaks = [];
foreach ([BM_PHONE_CLUE, BM_PHONE_CLUE_AR, 'iphon', 'ايفون', '256g', 'برو', 'ماكس', 'pro max', 'coverage', 'contradiction'] as $needle) {
    if (str_contains(mb_strtolower($logs), mb_strtolower($needle))) {
        $logLeaks[] = $needle;
    }
}
T::eq('30.4 the server’s access log and PHP’s error log hold no clue or answer text', [], $logLeaks);
T::check('30.5 the server logged the requests and no PHP warning, notice, deprecation or fatal error',
    str_contains($logs, 'reports%2Frespond') && preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)|Uncaught/i', $logs) !== 1,
    (string)(preg_match('/^.*(?:PHP (?:Warning|Notice|Deprecated|Fatal|Parse)|Uncaught).*$/mi', $logs, $lm) === 1 ? $lm[0] : ''));

$stored = '';
foreach (['activity_log', 'notifications', 'report_responses', 'matches_', 'messages', 'custody', 'custody_events'] as $table) {
    foreach (pdo_all_on($site->db, "SELECT * FROM $table") as $row) {
        $stored .= ' ' . implode(' ', array_map('strval', array_filter($row, 'is_scalar')));
    }
}
$storedLeaks = array_values(array_filter(['iphon', 'ايفون', 'pro max', 'برو', '256', 'blue'],
    static fn(string $w): bool => str_contains(mb_strtolower($stored), $w)));
T::eq('30.6 no row written by any of these requests holds clue or answer text', [], $storedLeaks);

$site->stop();
T::eq('30.7 the project’s own database file was not touched by any of this',
    $liveBefore, is_file($liveDb) ? md5_file($liveDb) : 'absent');

// ---------------------------------------------------------------------------
// 31. The attempt limit is taken BEFORE an answer is read, so answers that arrive together
//     cannot share one attempt. The earlier code read the counter, compared, then wrote
//     "what I read, plus one": on a server that runs requests in parallel, more than five
//     answers were compared.
// ---------------------------------------------------------------------------
[$db, $rid] = bm_listing(BM_PHONE_CLUE);
$m = new MatchingService($db, new ActivityLog($db));
$mid = (int)$m->startClaim($rid, 101)['Match_ID'];
$m->verifyOwnership($mid, 'iphone 15 pro max blue');
$m->verifyOwnership($mid, 'iphone 14');
T::eq('31.1 two wrong answers, then the right one: verified, and the right one did not cost an attempt',
    ['verified', 'Verified', 2],
    [$m->verifyOwnership($mid, 'iphon 15 max red')['result'], bm_state($db, $rid, 101)['match'], bm_state($db, $rid, 101)['attempts']]);

[$db, $rid] = bm_listing(BM_PHONE_CLUE);
$m = new MatchingService($db, new ActivityLog($db));
$mid = (int)$m->startClaim($rid, 101)['Match_ID'];
// The moment five answers are being checked at once: every attempt is already reserved.
$db->exec('UPDATE matches_ SET Attempt_Count = 5 WHERE Match_ID = ' . $mid);
T::eq('31.2 with every attempt reserved, a sixth answer is not compared at all — even the right one', 'locked',
    $m->verifyOwnership($mid, 'iphon 15 max red')['result']);
T::eq('31.3 and it verified nothing', ['Pending', 'Active', 0],
    [bm_state($db, $rid, 101)['match'], bm_state($db, $rid, 101)['report'], bm_state($db, $rid, 101)['chats']]);

// Twelve separate processes, one claim, twelve different wrong answers at the same instant.
$raceDir = sys_get_temp_dir() . '/clf_blind_race_' . bin2hex(random_bytes(4));
@mkdir($raceDir, 0770, true);
register_shutdown_function(static function () use ($raceDir): void {
    foreach (glob($raceDir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($raceDir);
});
if (test_engine() === 'mysql') {
    [$raceDsn, $raceUser, $racePass] = [(string)getenv('TEST_DB_DSN'), (string)getenv('TEST_DB_USER'), (string)getenv('TEST_DB_PASS')];
    $race = fresh_db();
} else {
    [$raceDsn, $raceUser, $racePass] = ['sqlite:' . $raceDir . '/race.sqlite', '', ''];
    $race = Database::connect($raceDsn);
    run_sql_file($race, $ROOT . '/sql/schema.sqlite.sql');
    run_sql_file($race, $ROOT . '/sql/seed.sql');
}
file_put_contents($raceDir . '/answer.php', <<<'WORKER'
<?php
// One answer to one claim, in its own process, through the application's own classes.
[$self, $harness, $dsn, $user, $pass, $matchId, $answer, $startAt] = $argv;
require $harness;
$db = Database::connect($dsn, $user, $pass);
Database::set($db);
$wait = (float)$startAt - microtime(true);
if ($wait > 0) {
    usleep((int)($wait * 1000000));
}
try {
    echo (new MatchingService($db, new ActivityLog($db)))->verifyOwnership((int)$matchId, $answer)['result'];
} catch (Throwable $e) {
    echo 'EXCEPTION ' . get_class($e);
}
WORKER);
$raceClaim = static function (PDO $race, string $clue): array {
    $race->prepare("INSERT INTO reports (User_ID, Category_ID, Location_ID, Report_Type, Title, Description, Status)
                    VALUES (102, 1, 2, 'Found', 'Phone', 'Phone', 'Active')")->execute();
    $rid = (int)$race->lastInsertId();
    $race->prepare('INSERT INTO found_item_security (Report_ID, Secret_Clue) VALUES (:r, :c)')->execute([':r' => $rid, ':c' => $clue]);
    return [$rid, (int)(new MatchingService($race))->startClaim($rid, 101)['Match_ID']];
};
$raceRun = static function (int $matchId, array $answers) use ($raceDir, $raceDsn, $raceUser, $racePass): array {
    $startAt = (string)(microtime(true) + 1.0);
    $procs = [];
    foreach ($answers as $answer) {
        $cmd = [PHP_BINARY, $raceDir . '/answer.php', __DIR__ . '/harness.php', $raceDsn, $raceUser, $racePass, (string)$matchId, $answer, $startAt];
        $procs[] = [proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
    }
    $out = [];
    foreach ($procs as [$proc, $pipes]) {
        $out[] = trim((string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    return array_count_values($out) + ['incorrect' => 0, 'rejected' => 0, 'locked' => 0, 'verified' => 0];
};

[$raceRid, $raceMid] = $raceClaim($race, BM_PHONE_CLUE);
$wrong = [];
foreach (['black', 'blue', 'white', 'green', 'gold', 'silver', 'pink', 'purple', 'yellow', 'orange', 'grey', 'brown'] as $colour) {
    $wrong[] = 'iphone 15 pro max 256gb ' . $colour;
}
$got = $raceRun($raceMid, $wrong);
T::eq('31.4 twelve wrong answers at the same instant (engine: ' . test_engine() . '): five were counted, seven were never compared',
    [5, 7, 0], [$got['incorrect'] + $got['rejected'], $got['locked'], $got['verified']]);
T::eq('31.5 the claim is closed with exactly five attempts on it', ['Rejected', 5],
    array_values(pdo_row_on($race, 'SELECT Status, Attempt_Count FROM matches_ WHERE Match_ID = :m', [':m' => $raceMid]) ?? []));
T::eq('31.6 the five attempts and the single lockout are what the activity log holds', [5, 1],
    [(int)pdo_one_on($race, "SELECT COUNT(*) FROM activity_log WHERE Entity_Type = 'Match' AND Entity_ID = :m
                                AND Action IN ('CLAIM_ATTEMPT_FAILED','CLAIM_REJECTED')", [':m' => $raceMid]),
     (int)pdo_one_on($race, "SELECT COUNT(*) FROM activity_log WHERE Entity_Type = 'Match' AND Entity_ID = :m
                                AND Action = 'CLAIM_REJECTED'", [':m' => $raceMid])]);
T::eq('31.7 and the right answer afterwards is locked out', 'locked',
    (new MatchingService($race))->verifyOwnership($raceMid, 'iphon 15 max red')['result']);

// The same burst with the right answer somewhere in it: whichever way the race falls, no
// more than five answers are ever compared and at most one claim is verified.
[$raceRid, $raceMid] = $raceClaim($race, BM_PHONE_CLUE);
$mixed = array_slice($wrong, 0, 11);
array_splice($mixed, 6, 0, ['iphon 15 max red']);
$got = $raceRun($raceMid, $mixed);
$row = pdo_row_on($race, 'SELECT Status, Attempt_Count FROM matches_ WHERE Match_ID = :m', [':m' => $raceMid]) ?? [];
T::check('31.8 eleven wrong answers and the right one at the same instant: never more than five compared, nothing over the limit',
    $got['incorrect'] + $got['rejected'] + $got['verified'] <= 5 && $got['verified'] <= 1 && (int)($row['Attempt_Count'] ?? 99) <= 5
    && array_sum($got) === 12 && in_array((string)($row['Status'] ?? ''), ['Verified', 'Rejected'], true),
    json_encode($got) . ' ' . json_encode($row));
T::eq('31.9 and a verified outcome and a conversation always come together', (string)($row['Status'] ?? '') === 'Verified' ? 1 : 0,
    (int)pdo_one_on($race, 'SELECT COUNT(*) FROM conversations WHERE Match_ID = :m', [':m' => $raceMid]));
$race = null;

// ---------------------------------------------------------------------------
// 32. A detail belongs to the part it describes; a number has a role; whatever was recorded
//     as engraved, numbered or counted has to be right.
// ---------------------------------------------------------------------------
$BAG  = 'black backpack with a red ribbon on the handle and a white logo';
$BOOK = 'calculus textbook 14th edition with a coffee stain on the cover';
$RING = 'silver ring engraved Lina inside';
$CARD = 'بطاقة جامعية الرقم الجامعي 20211847';
$CALC = 'casio fx-991ES calculator with a cracked screen';
$KEYS = '3 keys on a ring with a red tag';
$LONG = 'navy blue jansport backpack, broken left zipper, a yellow smiley keychain, a pharmacy notebook inside, '
      . 'a dent on the steel bottle in the side pocket and the initials RM on the tag';
foreach ([
    [$BAG, 'Bag', 4, 'black backpack, red ribbon on the handle, white logo', 'verified', 'parts and colours, reworded'],
    [$BAG, 'Bag', 4, 'شنطة ظهر سوداء عليها شريطة حمراء على المقبض وشعار أبيض', 'verified', 'the same, in Arabic'],
    [$BAG, 'Bag', 4, 'red backpack with a black ribbon on the handle and a white logo', 'incorrect', 'the right colours on the wrong parts'],
    [$BAG, 'Bag', 4, 'black backpack with a red ribbon on the handle and a blue logo', 'incorrect', 'one part in another colour'],
    [$BOOK, 'Book', 5, 'calculus book, edition 14, coffee stain on the cover', 'verified', 'an edition, reworded'],
    [$BOOK, 'Book', 5, 'كتاب كالكولس الطبعة ١٤ عليه بقعة قهوة على الغلاف', 'verified', 'an edition, in Arabic'],
    [$BOOK, 'Book', 5, 'calculus book 13th edition with a coffee stain on the cover', 'incorrect', 'another edition'],
    [$RING, 'Ring', 7, 'silver ring with Lina engraved inside', 'verified', 'an engraved name, reworded'],
    [$RING, 'Ring', 7, 'silver ring with an engraving inside', 'incorrect', 'the engraved name left out'],
    [$RING, 'Ring', 7, 'silver ring engraved Dina inside', 'incorrect', 'another name'],
    [$RING, 'Ring', 7, 'silver ring engraved لينا inside', 'incorrect', 'the name in another script than the one recorded'],
    [$CARD, 'Card', 2, 'my university card, student number 20211847', 'verified', 'a university number'],
    [$CARD, 'Card', 2, 'بطاقتي الجامعية رقمها ٢٠٢١١٨٤٧', 'verified', 'the same number in Arabic-Indic digits'],
    [$CARD, 'Card', 2, 'my university card, student number 20211874', 'incorrect', 'two digits swapped'],
    [$CARD, 'Card', 2, 'بطاقتي الجامعية', 'incorrect', 'the number left out'],
    [$CALC, 'Calculator', 1, 'Casio 991ES, the screen is cracked', 'verified', 'a model code without its series letters'],
    [$CALC, 'Calculator', 1, 'Casio fx-570ES, the screen is cracked', 'incorrect', 'another model'],
    [$KEYS, 'Keys', 3, 'three keys on a ring, red tag', 'verified', 'a count written as a word'],
    [$KEYS, 'Keys', 3, 'ثلاث مفاتيح في حلقة عليها بطاقة حمراء', 'verified', 'a count in Arabic'],
    [$KEYS, 'Keys', 3, '4 keys on a ring with a red tag', 'incorrect', 'another count'],
    [$LONG, 'Bag', 4, 'navy jansport bag, the left zipper is broken, yellow smiley keychain, initials RM on the tag', 'verified',
        'a long clue: most of its weight, nothing wrong'],
    [$LONG, 'Bag', 4, 'navy jansport bag with a broken zipper and a keychain', 'incorrect', 'a long clue without its initials'],
    [$LONG, 'Bag', 4, 'navy jansport bag, yellow smiley keychain, initials RM, plus a laptop, charger, umbrella, wallet, headphones, perfume and sunglasses inside',
        'incorrect', 'right details buried in invented ones'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('32.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 33. A clue has to say something the listing does not — the check both forms run before
//     a clue is stored, against the same public text an answer is later compared with.
// ---------------------------------------------------------------------------
$db = fresh_db();
$m = new MatchingService($db);
$pub = $m->listingText('Red iPhone 15 Pro Max', 'Found near the library.', 'Describe any marks', 1, 2);
T::check('33.1 the listing text carries the title, the hint, and the category and location in both languages',
    str_contains($pub, 'Red iPhone 15 Pro Max') && str_contains($pub, 'Describe any marks')
    && str_contains($pub, 'Electronics') && str_contains($pub, 'إلكترونيات'));
foreach ([
    ['red iphone 15 pro max', false, 'the title, reordered'],
    ['ايفون ١٥ برو ماكس احمر', false, 'the title, in Arabic'],
    ['aple iphon 15 pro max red', false, 'the title, misspelled'],
    ['electronics phone found near the library', false, 'the category and the description'],
    ['red iphone 15 pro max with a cat sticker on the back', true, 'the title plus one private mark'],
    ['كسر صغير في الزاوية', true, 'a private mark only, in Arabic'],
] as $i => [$clue, $want, $label]) {
    T::eq('33.' . ($i + 2) . ' ' . $label . ' -> ' . ($want ? 'accepted' : 'refused as not private'),
        $want, MatchingService::clueAddsPrivateDetail($clue, $pub));
}
// Every clue the project ships with says something its own listing does not, and verifies
// against its own words through the real claim flow.
$db = fresh_db();
$m = new MatchingService($db);
$seeded = pdo_all_on($db, 'SELECT f.Report_ID, f.Secret_Clue, f.Clue_Prompt, r.Title, r.Description, r.Category_ID, r.Location_ID, r.User_ID
                             FROM found_item_security f JOIN reports r ON r.Report_ID = f.Report_ID');
$weak = [];
$unanswerable = [];
foreach ($seeded as $row) {
    $text = $m->listingText((string)$row['Title'], (string)$row['Description'], (string)($row['Clue_Prompt'] ?? ''),
        (int)$row['Category_ID'], (int)$row['Location_ID']);
    if (!MatchingService::clueAddsPrivateDetail((string)$row['Secret_Clue'], $text)) {
        $weak[] = (int)$row['Report_ID'];
    }
    if (!MatchingService::clueMatches((string)$row['Secret_Clue'], (string)$row['Secret_Clue'], $text)) {
        $unanswerable[] = (int)$row['Report_ID'];
    }
}
T::check('33.8 there are seeded clues to check', count($seeded) >= 5, (string)count($seeded));
T::eq('33.9 every seeded clue adds private detail to its own listing', [], $weak);
T::eq('33.10 every seeded clue can be answered with its own words', [], $unanswerable);

// ---------------------------------------------------------------------------
// 34. Exactly what the listing shows is set aside — no more than that. "Apple" on the
//     listing does not make the model public; "ending 7730" does not make the whole number
//     public; and "phone" says nothing once the listing says "iPhone".
// ---------------------------------------------------------------------------
foreach ([
    ['iphone 15 pro max red', 'Apple phone', 1, 'iphone 15 pro max red', 'verified', 'the model is private when the listing shows only the maker'],
    ['iphone 15 pro max red', 'Apple phone', 1, 'apple phone', 'incorrect', 'only what the listing shows'],
    ['iphone 15 pro max red', 'Apple phone', 1, 'ابل هاتف', 'incorrect', 'only what the listing shows, in Arabic'],
    ['student card number 20217730', 'Student card, number ending 7730', 2, 'my student card 20217730', 'verified',
        'the whole number is private when the listing shows its ending'],
    ['student card number 20217730', 'Student card, number ending 7730', 2, 'student card ending 7730', 'incorrect',
        'the ending the listing already shows'],
    ['student card number 20217730', 'Student card, number ending 7730', 2, 'student card 20197730', 'incorrect',
        'another number with the same ending'],
    ['black phone case with a cat sticker', 'iPhone 15', 1, 'black phone', 'incorrect', '"phone" adds nothing to a listed iPhone'],
    ['black phone case with a cat sticker', 'iPhone 15', 1, 'black case, cat sticker', 'verified', 'the private part of that clue'],
    ['black phone with a cracked screen and a cat sticker', 'Electronics item', 1, 'black iphone, cracked screen, cat sticker', 'verified',
        'a model named where the clue says only "phone"'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('34.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ===========================================================================
// 35 onwards — WHAT AN INDEPENDENT REVIEW OF THE RULE FOUND.
//
// After the rule above was in place it was attacked on purpose: wrong answers written to
// slip through, and honest answers written the way people really type. Every group below
// pins one family of those findings, again through the real claim service, on a fresh
// database per answer. "verified" rows are owners who must not be turned away;
// "incorrect" rows are answers that must never open a claim.
// ===========================================================================

$Q_CAP = 'طاقية Nike سودا، الشعار أبيض، مكتوب عليها من جوا م.ع والمشبك مكسور';
$Q_RING = 'silver ring, R.K. engraved inside';
$Q_BOOK = 'كتاب كالكولس الطبعة الثامنة، مكتوب على أول صفحة اسم سلمى';
$Q_DELL = 'Grey Dell laptop in a grey felt sleeve, charger missing, Linux sticker on the lid';
$Q_TAB = 'تابلت سامسونج أسود، كفر كحلي عليه ملصق قمر، القلم ناقص';
$Q_BAG = 'navy Adidas backpack, broken front zipper, yellow umbrella in the side pocket';
$Q_PODS = 'AirPods Pro case only, no earbuds inside, no cover, small dent near the hinge';
$Q_SHAWL = 'شال صوف رمادي بخطوط حمرا عند الأطراف وفيه دبوس ذهبي';
$Q_NOTE = 'دفتر سلك غلافه أخضر، مادة الفيزياء، وفيه فاصل كتب أصفر';
$Q_DATED = 'silver ring with a blue stone, the date 2023 engraved inside';
$Q_HOLDER = 'brown leather card holder with a twenty dinar note folded behind the cards';
$Q_ANKER = 'White Anker power bank 20000 mAh with an orange cable and a cat sticker';
$Q_KEYS = 'خمس مفاتيح بحلقة معها ميدالية جلد بنية';
$Q_PARTS = 'Backpack with a navy body, orange zippers, grey straps, yellow inner lining and a black leather bottom';

// ---------------------------------------------------------------------------
// 35. Initials and names are exact, in the script they were recorded in; a thing recorded as
//     missing, absent or broken may be left out but never said to be there or to be fine.
// ---------------------------------------------------------------------------
foreach ([
    [$Q_CAP, 'طاقية', 6, 'طاقية نايك سودا وشعارها أبيض ومكتوب جواتها م.ع', 'verified', 'Arabic dotted initials are an identifier'],
    [$Q_CAP, 'طاقية', 6, 'طاقية Nike سودا، الشعار أبيض، مكتوب عليها من جوا س.ع والمشبك مكسور', 'incorrect', 'other Arabic initials'],
    [$Q_CAP, 'طاقية', 6, 'طاقية Nike سودا، الشعار أبيض، مكتوب عليها من جوا والمشبك مكسور', 'incorrect', 'the initials left out'],
    [$Q_CAP, 'طاقية', 6, 'Black Nike cap, white logo, M.A. written inside, broken clasp', 'incorrect', 'initials are not transliterated'],
    [$Q_CAP, 'طاقية', 6, 'Black Nike cap, white logo, م.ع written inside, broken clasp', 'verified', 'English answer, initials in their own script'],
    [$Q_RING, 'Ring', 7, 'silver ring with RK engraved inside', 'verified', 'the same initials without dots'],
    [$Q_RING, 'Ring', 7, 'silver ring with R. K. engraved inside', 'verified', 'the same initials spaced out'],
    [$Q_RING, 'Ring', 7, 'silver ring engraved R.H. inside', 'incorrect', 'other initials, no cue word'],
    [$Q_RING, 'Ring', 7, 'silver ring, engraved inside', 'incorrect', 'no initials at all'],
    [$Q_BOOK, 'كتاب', 5, 'كتاب كالكولس الطبعة الثامنة، مكتوب على أول صفحة اسم سلوى', 'incorrect', 'another name'],
    [$Q_BOOK, 'كتاب', 5, 'كتاب كالكولس الطبعة الثامنة ومكتوب اسم سلمى بأول صفحة', 'verified', 'the name, reordered'],
    [$Q_BOOK, 'كتاب', 5, 'كتاب كالكولس الطبعة الثامنة، مكتوب اسمي على أول صفحة', 'verified', 'the name left out, the rest strong'],
    ['blue notebook with the name Rose on the cover', 'Notebook', 5, 'blue notebook with the name Lily on the cover', 'incorrect', 'another name where the recorded one is also a word'],
    [$Q_DELL, 'Laptop', 1, 'grey Dell laptop, grey felt sleeve, no charger, Linux sticker on the lid', 'verified', 'missing = no'],
    [$Q_DELL, 'Laptop', 1, 'لابتوب Dell رمادي بكفر felt رمادي، بدون شاحن، وعليه ستيكر Linux', 'verified', 'missing = بدون'],
    [$Q_DELL, 'Laptop', 1, 'grey Dell laptop in a grey felt sleeve with its charger, Linux sticker on the lid', 'incorrect', 'says the missing charger is there'],
    [$Q_DELL, 'Laptop', 1, 'Charger missing, grey Dell laptop, grey felt sleeve, Linux sticker', 'verified', 'the absence said first'],
    [$Q_DELL, 'Laptop', 1, 'grey Dell laptop in a grey felt sleeve, charger mising, Linux sticker on the lid', 'verified', 'a slip in the word missing'],
    [$Q_DELL, 'Laptop', 1, 'grey Dell laptop, grey felt sleeve, the charger is not included, Linux sticker', 'verified', 'not included'],
    [$Q_DELL, 'Laptop', 1, 'grey Dell laptop, grey felt sleeve, Linux sticker on the lid', 'verified', 'the absence left out'],
    [$Q_TAB, 'تابلت', 1, 'تابلت سامسونج أسود، كفر كحلي عليه ملصق قمر، ومعه القلم', 'incorrect', 'says the missing pen is with it'],
    [$Q_TAB, 'تابلت', 1, 'تابلت سامسونج اسود بكفر كحلي عليه ملصق قمر والقلم مش معه', 'verified', 'مش معه'],
    [$Q_TAB, 'تابلت', 1, 'black Samsung tablet, navy cover with a moon sticker, no pen', 'verified', 'no pen'],
    ['جاكيت جينز أزرق، الزر العلوي مقطوع، وفي الجيب الداخلي سماعات بيضاء', 'جاكيت', 6, 'blue denim jacket, the top button is missing, white earphones in the inner pocket', 'verified', 'missing for a button recorded as cut off'],
    ['brown leather wallet with a torn corner and a photo of a cat', 'Wallet', 7, 'my wallet is missing since Monday, brown leather, torn corner, cat photo inside', 'verified', 'missing said of the item itself'],
    ['brown leather wallet with a torn corner and a photo of a cat', 'Lost item', 8, 'my wallet is missing since Monday, brown leather, torn corner, cat photo inside', 'verified', 'the same under a listing that does not name it'],
    ['black coat, one button missing, red lining', 'Coat', 6, 'black coat with brown buttons and a red lining, one is missing', 'verified', 'one of several missing'],
    [$Q_BAG, 'Backpack', 4, 'navy Adidas backpack with a yellow umbrella, the zippers all work fine, nothing is broken', 'incorrect', 'nothing is broken'],
    [$Q_BAG, 'Backpack', 4, 'navy Adidas backpack, front zipper is broken, yellow umbrella in the pocket', 'verified', 'the broken zipper confirmed'],
    [$Q_PODS, 'AirPods case', 1, 'AirPods Pro case in a black silicone cover, no earbuds, small dent near the hinge', 'incorrect', 'a cover where none is recorded'],
    [$Q_PODS, 'AirPods case', 1, 'AirPods Pro case, empty, no cover, small dent near the hinge', 'verified', 'case and cover are two things'],
    [$Q_PODS, 'AirPods case', 1, 'علبة AirPods Pro فاضية بدون سماعات وبدون cover، فيها dent صغيرة عند الـ hinge', 'verified', 'the same, mixed languages'],
    ['black laptop, no stickers, scratch on the lid', 'Laptop', 1, 'black laptop without any red sticker, scratch on the lid', 'verified', 'no red sticker denies the sticker'],
    ['black laptop, no stickers, scratch on the lid', 'Laptop', 1, 'black laptop with a red sticker, scratch on the lid', 'incorrect', 'a sticker where none is recorded'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('35.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 36. Stripes, subjects, years, amounts and counts are details like any other: another value
//     is a contradiction, a translation or a number written in words is not.
// ---------------------------------------------------------------------------
foreach ([
    [$Q_SHAWL, 'شال', 6, 'شال صوف رمادي بخطوط زرقا عند الأطراف وفيه دبوس ذهبي', 'incorrect', 'the stripes in another colour'],
    [$Q_SHAWL, 'شال', 6, 'grey wool shawl with red stripes at the edges and a gold pin', 'verified', 'translated'],
    [$Q_SHAWL, 'شال', 6, 'grey wool shawl with blue stripes at the edges and a gold pin', 'incorrect', 'translated, other stripes'],
    [$Q_NOTE, 'دفتر', 5, 'دفتر سلك غلافه أخضر، مادة الكيمياء، وفيه فاصل كتب أصفر', 'incorrect', 'another subject'],
    [$Q_NOTE, 'دفتر', 5, 'green spiral notebook for physics with a yellow bookmark', 'verified', 'translated'],
    ['Calculus textbook with a torn cover and a coffee stain', 'Book', 5, 'my maths book, torn cover, coffee stain', 'verified', 'the field for the subject'],
    ['Calculus textbook with a torn cover and a coffee stain', 'Book', 5, 'physics book with a torn cover and a coffee stain', 'incorrect', 'another subject'],
    [$Q_DATED, 'Ring', 7, 'silver ring, blue stone, engraved date 2021', 'incorrect', 'another year'],
    [$Q_DATED, 'Ring', 7, 'silver ring with a blue stone I bought in 2021, engraved 2023 inside', 'verified', 'a year in the story'],
    [$Q_DATED, 'Ring', 7, 'silver ring, blue stone, 2023 engraved inside', 'verified', 'the year'],
    [$Q_HOLDER, 'Card holder', 2, 'حاملة بطاقات جلد بني وفيها عشرين دينار مطوية ورا البطاقات', 'verified', 'twenty dinar in Arabic'],
    [$Q_HOLDER, 'Card holder', 2, 'brown leather card holder with a fifty dinar note folded behind the cards', 'incorrect', 'fifty for twenty'],
    [$Q_HOLDER, 'Card holder', 2, 'brown leather card holder, 20 JD note folded behind the cards', 'verified', 'digits for the number word'],
    ['apple iphone 15 pro max 256G RED', 'Phone', 1, 'iphone fifteen pro max red', 'verified', 'model number in words'],
    ['apple iphone 15 pro max 256G RED', 'Phone', 1, 'ايفون خمسطعش برو ماكس احمر', 'verified', 'model number in Arabic words'],
    ['apple iphone 15 pro max 256G RED', 'Phone', 1, 'iphone fourteen pro max red', 'incorrect', 'another model number in words'],
    [$Q_ANKER, 'Power bank', 1, 'white Anker power bank, 10000 or 20000 mAh, orange cable, cat sticker', 'incorrect', 'two capacities'],
    [$Q_ANKER, 'Power bank', 1, 'white Anker power bank 20000 mAh, orange cable, cat sticker', 'verified', 'the capacity'],
    [$Q_KEYS, 'مفاتيح', 3, 'أربع أو خمس مفاتيح معهم ميدالية جلد بنية', 'incorrect', 'four or five'],
    [$Q_KEYS, 'مفاتيح', 3, 'خمس مفاتيح وميدالية جلد بنية', 'verified', 'five'],
    [$Q_PARTS, 'School bag', 4, 'شنطة ظهر جسمها كحلي، السحابات برتقالية، الأحزمة رمادية، البطانة من جوا صفرا والقاعدة جلد أسود', 'verified', 'coloured parts, translated'],
    [$Q_PARTS, 'School bag', 4, 'backpack with a navy body, grey zippers and orange straps', 'incorrect', 'the colours of two parts swapped'],
    ['black iphone 13 with a clear case and a bus card inside the case', 'Phone', 1, 'ايفون 13 اسود بكفر شفاف وبطاقة باص جوا الكفر', 'verified', 'case = كفر'],
    ['black iphone 13 with a clear case and a bus card inside the case', 'Phone', 1, 'black iphone 13 with a red cover and a bus card inside', 'incorrect', 'the case in another colour, called a cover'],
    ['black wallet with a student card and a gym membership card', 'Wallet', 7, "I'd like it back, it is a black wallet with my student card and gym membership card", 'verified', "I'd is not an ID card"],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('36.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

$Q_X = 'apple iphone 15 pro max 256G RED';
$Q_IP13 = 'black iphone 13 with a cracked screen';
$Q_SHOE = 'black nike shoes size 42 with white laces';
$Q_A52 = 'samsung galaxy a52 black with a cracked corner';
$Q_DISK = 'toshiba 500 GB black with a scratch';
$Q_IPAD = 'iPad 9th generation 64GB silver';
$Q_VISA = 'Visa card ending 4417, blue, cracked corner';
$Q_UNI = 'بطاقة جامعية رقمها ينتهي ب ٤٨٢١';
$Q_TAG = '3 keys on a blue keychain, a yellow tag with the number 12';
$Q_LINA = 'engraved Lina 2019 inside, small diamond, thin band';
$Q_DATE = 'gold ring engraved 12.6.2019 inside with a small diamond';
$Q_NG = 'silver bracelet engraved with initials NG';
$Q_OMAR = 'casio fx-991ES plus, name Omar written on the back with a blue marker';
$Q_ALI = 'اسوارة فضة محفور عليها اسم علي وفيها قلب صغير';
$Q_MAY = 'silver bracelet with the name May engraved and a small heart';
$Q_DMG = 'cracked screen and a scratched back';
$Q_CAT13 = 'ايفون ١٣ أزرق كفر جلد بني عليه ستيكر قطة';
$Q_WATCH = 'black casio watch with a brown leather strap and a scratch on the glass';
$Q_PACK = 'black backpack, the right strap is torn, a NASA patch on the front pocket, a dent on the bottom';
$Q_WALL = 'wallpaper is a photo of a grey cat, clear case with a yellow smiley sticker';
$Q_HOOD = 'grey hoodie size M with a small coffee stain';
$Q_DENIM = 'light blue denim jacket with a torn sleeve';
$Q_PODS = 'white AirPods Pro 2 in a green silicone case, left earbud missing';
$Q_XIA = 'red xiaomi phone with a black case and a cracked screen';
$Q_KEYC = 'blue leather keychain with a dolphin';
$Q_S21 = 'black samsung galaxy s21 128gb, cracked screen, blue case with a cat sticker, scratch on the left corner, wallpaper is a photo of a beach, name Omar on the back';
$Q_HOODY = 'grey Nike hoodie, size M, bleach stain on the left sleeve, hole in the front pocket, initials S.H on the inside label';

// ---------------------------------------------------------------------------
// 37. A number belongs to the item or to the story of losing it. "At 3 pm", "row 3", "20%" and
//     a phone number are the story; a second generation, size, capacity, code, year or date
//     beside the right one is a guess. Units and separators may be written any usual way.
// ---------------------------------------------------------------------------
foreach ([
    [$Q_X, 'Phone', 1, 'red iphone 15 pro max, lost it around 3 pm', 'verified', 'a time of day is the story'],
    [$Q_X, 'Phone', 1, 'red iphone 15 pro max, my number is 079 555 1234', 'verified', 'a phone number is the story'],
    [$Q_X, 'Phone', 1, 'red iphone 15 pro max, battery was at 20%', 'verified', 'a percentage is the story'],
    [$Q_X, 'Phone', 1, 'red iphone 15 pro max, I sat in row 3', 'verified', 'a row number is the story'],
    [$Q_X, 'Phone', 1, 'ايفون 15 برو ماكس احمر ضاع مني قبل 3 ايام', 'verified', 'days ago, in Arabic'],
    [$Q_X, 'Phone', 1, 'ايفون 15 برو ماكس احمر ضاع الساعة 3', 'verified', 'an hour, in Arabic'],
    [$Q_X, 'Phone', 1, 'red iphone 15 pro max 128', 'incorrect', 'a bare number that reads as another capacity'],
    [$Q_X, 'Phone', 1, 'iphone 15 pro max 128/256 red', 'incorrect', 'two capacities with a slash'],
    [$Q_X, 'Phone', 1, 'iphone 15 pro max ram 128 ram 256 red', 'incorrect', 'capacities dressed as RAM'],
    [$Q_X, 'Phone', 1, 'iphone 15 pro max १२८gb red', 'incorrect', 'another capacity in Devanagari digits'],
    [$Q_X, 'Phone', 1, 'ايفون ال١٥ برو ماكس احمر و٢٥٦ جيجا', 'verified', 'Arabic particles glued to the digits'],
    [$Q_IP13, 'Phone', 1, 'black iphone 13 cracked screen', 'verified', 'the generation'],
    [$Q_IP13, 'Phone', 1, 'black iphone 12 13 cracked screen', 'incorrect', 'two generations side by side'],
    [$Q_IP13, 'Phone', 1, 'iphone 13 or 14 black cracked screen', 'incorrect', 'two generations with "or"'],
    [$Q_IP13, 'Phone', 1, 'ايفون 13 او 14 اسود الشاشة مكسورة', 'incorrect', 'the same in Arabic'],
    [$Q_SHOE, 'Shoes', 6, 'black nike shoes 42 white laces', 'verified', 'a size without the word'],
    [$Q_SHOE, 'Shoes', 6, 'black nike shoes 40 41 42 43 44 white laces', 'incorrect', 'a run of sizes'],
    [$Q_SHOE, 'Shoes', 6, 'black nike shoes eu 43 uk 42 white laces', 'incorrect', 'two sizes with labels'],
    [$Q_SHOE, 'Shoes', 6, 'black nike 43 with white laces', 'incorrect', 'another size beside the brand'],
    [$Q_A52, 'Phone', 1, 'samsung galaxy a52 black cracked corner', 'verified', 'a model code'],
    [$Q_A52, 'Phone', 1, 'samsung galaxy a52 a53 black cracked corner', 'incorrect', 'two model codes'],
    [$Q_A52, 'Phone', 1, 'samsung galaxy black model a53 cracked corner', 'incorrect', 'another model code, away from the name'],
    ['Samsung Galaxy S23 Ultra black with a cracked corner', 'Phone', 1, 'samsung galaxy s23ultra black, cracked corner', 'verified', 'a code and a variant typed as one word'],
    [$Q_DISK, 'Hard disk', 1, 'toshiba 500gb black with a scratch', 'verified', 'the capacity'],
    [$Q_DISK, 'Hard disk', 1, 'toshiba 1tb black with a scratch', 'incorrect', 'a terabyte is another capacity'],
    [$Q_DISK, 'Hard disk', 1, 'توشيبا 1 تيرا اسود وعليه خدش', 'incorrect', 'the same in Arabic'],
    ['blue Stanley bottle 1 liter with a dent and a cat sticker', 'Bottle', 8, 'blue stanley 1000 ml bottle, dent, cat sticker', 'verified', 'a litre in millilitres'],
    ['grey HP laptop 15.6 inch with a cracked hinge and a star sticker', 'Laptop', 1, 'grey hp laptop 15,6 inch, cracked hinge, star sticker', 'verified', 'a decimal comma'],
    ['white Anker power bank 20000 mAh with a cat sticker', 'Power bank', 1, 'white anker power bank 20.000 mAh with a cat sticker', 'verified', 'a thousands separator'],
    [$Q_IPAD, 'Tablet', 1, 'ipad 9 silver', 'verified', 'the generation as a bare model number'],
    [$Q_IPAD, 'Tablet', 1, 'ايباد الجيل التاسع فضي', 'verified', 'the generation as an Arabic ordinal'],
    [$Q_IPAD, 'Tablet', 1, 'ipad 10 silver', 'incorrect', 'another generation'],
    [$Q_VISA, 'Bank card', 2, 'blue visa 4417 cracked corner', 'verified', 'the last digits without "ending"'],
    [$Q_VISA, 'Bank card', 2, 'blue visa 4418 cracked corner', 'incorrect', 'other last digits'],
    [$Q_UNI, 'Card', 2, 'بطاقتي الجامعية رقمها ينتهي ب٤٨٢١', 'verified', 'the particle written onto the number'],
    [$Q_UNI, 'Card', 2, 'بطاقتي الجامعية رقمها ينتهي بـ4821', 'verified', 'the same with a tatweel and Latin digits'],
    [$Q_UNI, 'Card', 2, 'بطاقتي الجامعية رقمها ينتهي ب٤٨٢٢', 'incorrect', 'another ending'],
    [$Q_TAG, 'Keys', 3, '3 keys, blue keychain, yellow tag no 12', 'verified', '"no 12" is a number, not a denial'],
    [$Q_TAG, 'Keys', 3, '3 keys, blue keychain, yellow tag number twelve', 'verified', 'the number in words'],
    [$Q_TAG, 'Keys', 3, '3 مفاتيح بميدالية زرقا وعليها تاغ اصفر نمرة ١٢', 'verified', 'the number in Arabic'],
    [$Q_TAG, 'Keys', 3, '3 keys, blue keychain, yellow tag no 13', 'incorrect', 'another number'],
    ['blue notebook, last 2 pages are torn', 'Notebook', 5, 'blue notebook, the last two pages are torn', 'verified', 'a count in words'],
    [$Q_LINA, 'Ring', 7, 'Lina 2019 engraved inside, small diamond, thin band', 'verified', 'a name and a year'],
    [$Q_LINA, 'Ring', 7, 'Lina 2018 engraved inside, with a small diamond, thin band', 'incorrect', 'another year'],
    [$Q_LINA, 'Ring', 7, 'Lina 2015 2016 2017 2018 2019 2020 2021 engraved inside, small diamond, thin band', 'incorrect', 'a run of years'],
    [$Q_LINA, 'Ring', 7, 'engraved Lina Sara 2019 inside, small diamond, thin band', 'incorrect', 'a second name'],
    [$Q_DATE, 'Ring', 7, 'gold ring engraved 12-6-2019 inside, small diamond', 'verified', 'a date with other separators'],
    [$Q_DATE, 'Ring', 7, 'gold ring engraved 12.06.2019 inside, small diamond', 'verified', 'a date with a leading zero'],
    [$Q_DATE, 'Ring', 7, 'gold ring engraved 13.6.2019 inside, small diamond', 'incorrect', 'another date'],
    ['iphone 13 serial number ends with 4821', 'Phone', 1, 'iphone 12 serial number ends with 4821', 'incorrect', 'the right serial on another generation'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('37.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 38. One engraved letter, a pair of initials however they are spaced, and a written name are
//     identifiers: exact, never guessed from a list, and never dropped.
// ---------------------------------------------------------------------------
foreach ([
    ['silver ring engraved S inside', 'Ring', 7, 'silver ring, the letter S engraved inside', 'verified', 'one engraved letter'],
    ['silver ring engraved S inside', 'Ring', 7, 'silver ring, engraved M inside', 'incorrect', 'another letter'],
    ['silver ring engraved S inside', 'Ring', 7, 'silver ring, engraved inside', 'incorrect', 'the letter left out'],
    ['خاتم فضة محفور عليه حرف ب', 'خاتم', 7, 'خاتم فضة عليه حرف ب محفور', 'verified', 'one Arabic letter'],
    ['خاتم فضة محفور عليه حرف ب', 'خاتم', 7, 'خاتم فضة محفور عليه حرف م', 'incorrect', 'another Arabic letter'],
    ['silver ring with initials am engraved inside', 'Ring', 7, 'silver ring, AM engraved inside', 'verified', 'initials typed in small letters'],
    ['silver ring with initials am engraved inside', 'Ring', 7, 'silver ring with initials rk engraved inside', 'incorrect', 'other initials in small letters'],
    [$Q_NG, 'Bracelet', 7, 'silver bracelet engraved with initials N G', 'verified', 'initials spaced'],
    [$Q_NG, 'Bracelet', 7, 'silver bracelet engraved with initials N. G.', 'verified', 'initials dotted and spaced'],
    [$Q_NG, 'Bracelet', 7, 'silver bracelet engraved with initials N-G', 'verified', 'initials with a hyphen'],
    [$Q_NG, 'Bracelet', 7, 'silver bracelet engraved with initials N&G', 'verified', 'initials with an ampersand'],
    [$Q_NG, 'Bracelet', 7, 'silver bracelet, NG engraved on it', 'verified', 'initials before the word that announces them'],
    [$Q_NG, 'Bracelet', 7, 'silver, NG', 'verified', 'the identifier alone carries the answer'],
    [$Q_NG, 'Bracelet', 7, 'silver bracelet engraved with initials N C', 'incorrect', 'one letter wrong'],
    [$Q_NG, 'Bracelet', 7, 'silver ab ng', 'incorrect', 'the right initials beside a wrong pair'],
    [$Q_NG, 'Bracelet', 7, 'silver, aa ab ah am ar as ma mh mk mm ms na ng', 'incorrect', 'a list of initials'],
    ['silver bracelet engraved with initials IT', 'Bracelet', 7, 'silver bracelet engraved with initials it', 'verified', 'initials that are also a word'],
    ['silver bracelet engraved with initials XL', 'Bracelet', 7, 'silver bracelet with initials xl', 'verified', 'initials that are also a size'],
    ['silver bracelet engraved with initials HP', 'Bracelet', 7, 'silver bracelet with initials ab', 'incorrect', 'initials that are also a brand, answered wrongly'],
    [$Q_OMAR, 'Calculator', 1, 'casio fx-991es plus, Omar is written on the back with a blue marker', 'verified', 'a written name without the word "name"'],
    [$Q_OMAR, 'Calculator', 1, 'casio fx-991es plus, Ahmad is written on the back with a blue marker', 'incorrect', 'another written name'],
    [$Q_OMAR, 'Calculator', 1, 'casio fx-991es plus, it says Ahmad on the back in blue marker', 'incorrect', 'another name after "it says"'],
    [$Q_ALI, 'اسوارة', 7, 'اسوارة فضة محفور عليها اسم علي وفيها قلب', 'verified', 'an Arabic name that is also a preposition'],
    [$Q_ALI, 'اسوارة', 7, 'اسوارة فضة محفور عليها اسم عمر وفيها قلب', 'incorrect', 'another Arabic name'],
    [$Q_MAY, 'Bracelet', 7, 'silver bracelet with the name May engraved, small heart', 'verified', 'a name that is also a month'],
    [$Q_MAY, 'Bracelet', 7, 'silver bracelet with the name Sara engraved, small heart', 'incorrect', 'another name for it'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('38.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 39. A denial is a denial however it is phrased — and "besides" is not one.
// ---------------------------------------------------------------------------
foreach ([
    [$Q_DMG, 'Black iPhone', 1, 'the screen is cracked and the back is scratched', 'verified', 'the damage, reworded'],
    [$Q_DMG, 'Black iPhone', 1, 'zero cracks on the screen, zero scratches on the back', 'incorrect', '"zero"'],
    [$Q_DMG, 'Black iPhone', 1, 'not a single crack on the screen and not a single scratch on the back', 'incorrect', '"not a single"'],
    [$Q_DMG, 'Black iPhone', 1, 'crack free screen, scratch free back', 'incorrect', '"crack free"'],
    [$Q_DMG, 'Black iPhone', 1, 'the screen has hardly any cracks and the back barely any scratches', 'incorrect', '"hardly any"'],
    [$Q_DMG, 'Black iPhone', 1, 'الشاشة ما هي مكسورة والظهر ما هو مخدوش', 'incorrect', '"ما هي"'],
    [$Q_DMG, 'Black iPhone', 1, 'مستحيل تكون الشاشة مكسورة او الظهر مخدوش', 'incorrect', '"مستحيل"'],
    [$Q_CAT13, 'Phone', 1, 'ايفون ١٣ ازرق كفر جلد بني وغير هيك عليه ستيكر قطة', 'verified', '"غير هيك" is "besides that"'],
    [$Q_CAT13, 'Phone', 1, 'ايفون ١٣ ازرق وغير الكفر الجلد البني في ستيكر قطة', 'verified', '"غير الكفر" is "besides the cover"'],
    [$Q_CAT13, 'Phone', 1, 'ايفون ١٣ ازرق كفر جلد بني وما في غير ستيكر قطة عليه', 'verified', '"ما في غير" is "nothing but"'],
    [$Q_CAT13, 'Phone', 1, 'ايفون ١٣ ازرق كفر جلد بني من غير ستيكر', 'incorrect', '"من غير" is "without"'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('39.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 40. Two values for one attribute are a guess, whatever stands between them.
// ---------------------------------------------------------------------------
foreach ([
    [$Q_X, 'Phone', 1, 'iphone 15 pro max red/blue', 'incorrect', 'two colours with a slash'],
    [$Q_X, 'Phone', 1, 'iphone 15 pro max red, maybe blue', 'incorrect', 'two colours with "maybe"'],
    [$Q_X, 'Phone', 1, 'ايفون 15 برو ماكس احمر يمكن ازرق', 'incorrect', 'two colours with "يمكن"'],
    [$Q_X, 'Phone', 1, 'iphone 15 pro max (red) (blue)', 'incorrect', 'two colours in brackets'],
    [$Q_X, 'Phone', 1, 'iPhone 15 256GB red Plus', 'incorrect', 'another variant, at the end'],
    [$Q_X, 'Phone', 1, 'iphone 15 pro or plus 256gb red', 'incorrect', 'two variants with "or"'],
    [$Q_WATCH, 'Watch', 7, 'black casio watch, brown/black strap, scratched glass', 'incorrect', 'two colours for one part'],
    [$Q_WATCH, 'Watch', 7, 'black casio watch, leather fabric strap, brown, scratched glass', 'incorrect', 'two materials for one part'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('40.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 41. A detail belongs to one thing. A colour, a maker, a motif, a size or a side is compared
//     with what the clue records for THAT thing; said of something the clue gives no value
//     for, it is one more detail and not a contradiction.
// ---------------------------------------------------------------------------
foreach ([
    [$Q_WATCH, 'Watch', 7, 'black casio, the strap is brown leather and the glass is scratched', 'verified', 'a part and its colour, reworded'],
    [$Q_WATCH, 'Watch', 7, 'casio watch, brown leather, and there is a scratch on the glass', 'verified', 'a colour said of no part fits the part recorded with it'],
    [$Q_WATCH, 'Watch', 7, 'casio watch, red leather, and there is a scratch on the glass', 'incorrect', 'a colour recorded nowhere'],
    [$Q_PACK, 'Bag', 4, 'black backpack with a torn strap and a nasa patch on the pocket, I left it on the left side of the room', 'verified', 'a side of the room is not a side of the bag'],
    [$Q_PACK, 'Bag', 4, 'black backpack with a torn strap and a nasa patch on the pocket, it was on the top shelf', 'verified', 'a shelf is not a part of the bag'],
    [$Q_PACK, 'Bag', 4, 'black backpack with a torn left strap and a nasa patch on the pocket', 'incorrect', 'the other strap'],
    [$Q_PACK, 'Bag', 4, 'black backpack, torn strap, nasa patch on the back pocket', 'incorrect', 'the other pocket'],
    ['brown leather Lacoste wallet with a photo inside and a torn pocket', 'Wallet', 7, 'brown leather lacoste wallet, it has my visa card and a photo inside, torn pocket', 'verified', 'a card brand inside a wallet of another brand'],
    ['brown leather Lacoste wallet with a photo inside and a torn pocket', 'Wallet', 7, 'brown leather gucci wallet with a photo inside and a torn pocket', 'incorrect', 'another maker for the wallet itself'],
    ['white Anker power bank with a cat sticker and a short orange cable', 'Power bank', 1, 'white anker power bank with a cat sticker, short orange cable, I use it for my samsung', 'verified', 'the phone it is used for'],
    ['white Anker charger with a blue tape on the cable and a bent plug', 'Charger', 1, 'my iphone charger, white anker with blue tape on the cable, bent plug', 'verified', 'the model a charger is for'],
    ['black samsung phone with a cracked screen and a blue case', 'Phone', 1, 'black samsung with a cracked screen and a blue case, zain sim inside', 'verified', 'the SIM card of another company'],
    ['black samsung phone with a cracked screen and a blue case', 'Phone', 1, 'black huawei with a cracked screen and a blue case', 'incorrect', 'another maker for the phone itself'],
    [$Q_WALL, 'iPhone', 1, 'the wallpaper is a grey cat photo, clear case, yellow smiley sticker', 'verified', 'two motifs, each where it belongs'],
    [$Q_WALL, 'iPhone', 1, 'wallpaper is a photo of a grey dog, clear case with a yellow smiley sticker', 'incorrect', 'another animal in the photo'],
    [$Q_WALL, 'iPhone', 1, 'wallpaper is a photo of a grey cat, clear case with a yellow heart sticker', 'incorrect', 'another motif on the sticker'],
    [$Q_HOOD, 'Hoodie', 6, 'grey hoodie M coffee stain', 'verified', 'the size as a bare letter'],
    [$Q_HOOD, 'Hoodie', 6, 'grey medium hoodie with a small coffee stain', 'verified', 'the size as a word'],
    [$Q_HOOD, 'Hoodie', 6, 'grey hoodie L coffee stain', 'incorrect', 'another size as a bare letter'],
    [$Q_HOOD, 'Hoodie', 6, 'grey large hoodie with a coffee stain', 'incorrect', 'another size as a word'],
    [$Q_HOOD, 'Hoodie', 6, 'grey hoodie S M L coffee stain', 'incorrect', 'a run of sizes'],
    [$Q_HOOD, 'Hoodie', 6, 'grey hoodie M/L coffee stain', 'incorrect', 'two sizes with a slash'],
    [$Q_HOOD, 'Hoodie', 6, 'grey hoodie size M or L with a coffee stain', 'incorrect', 'two sizes with "or"'],
    [$Q_DENIM, 'Jacket', 6, 'sky blue denim jacket, torn sleeve', 'verified', 'the same light shade in other words'],
    [$Q_DENIM, 'Jacket', 6, 'blue denim jacket with a torn sleeve', 'verified', 'the colour without its shade'],
    [$Q_DENIM, 'Jacket', 6, 'navy denim jacket with a torn sleeve', 'incorrect', 'a dark shade for a light one'],
    [$Q_PODS, 'Earbuds', 1, 'white airpods pro 2 in a green silicone case, only the right earbud is inside', 'verified', 'what is left, where the clue records what is gone'],
    [$Q_PODS, 'Earbuds', 1, 'white airpods pro 2 in a green silicone case, the right earbud is missing', 'incorrect', 'the other earbud gone'],
    ['حذاء اديداس أسود مقاس ٤٣ داخل كيس نايلون أزرق', 'Shoes', 6, 'black adidas shoes size 43 in a blue plastic bag', 'verified', 'a nylon bag is a plastic bag'],
    ['black leather wallet with a dolphin keychain and a photo inside', 'Wallet', 7, 'leather wallet with a silver dolphin keychain and a photo inside', 'verified', 'a colour for a part the clue gives none for'],
    ['black leather wallet with a dolphin keychain and a photo inside', 'Wallet', 7, 'brown leather wallet with a dolphin keychain and a photo inside', 'incorrect', 'another colour for the wallet itself'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('41.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 42. Enough evidence, and nothing dressed up as evidence: generic details alone, a guess list
//     (misspelled or not) and a pile of unrecorded extras are refused; an owner's typo, a
//     real word that only looks like a brand, and dialect endings are not held against them.
// ---------------------------------------------------------------------------
foreach ([
    ['white case with a small scratch on the lid', 'Earphones case', 1, 'white case, small scratch on the lid', 'verified', 'three generic details, all given'],
    ['white case with a small scratch on the lid', 'Earphones case', 1, 'white with a scratch', 'incorrect', 'two generic details out of three'],
    ['black folding', 'Umbrella', 8, 'black umbrella', 'incorrect', 'one light detail of a two-detail clue'],
    [$Q_S21, 'Phone', 1, 'black phone with a cracked screen, a case and a sticker', 'incorrect', 'only what any phone might have'],
    [$Q_KEYC, 'Keys', 3, 'blue leather keychain with a dolfin', 'verified', 'one misspelled word is a typo'],
    [$Q_KEYC, 'Keys', 3, 'blue keychain star heart flower cat dolphin bear', 'incorrect', 'a list of motifs'],
    [$Q_KEYC, 'Keys', 3, 'blue keychain starr heartt flowerr catt dolphinn bearr', 'incorrect', 'the same list misspelled'],
    [$Q_XIA, 'Phone', 1, 'red xiaomi, black case, cracked screen', 'verified', 'the maker and the colours'],
    [$Q_XIA, 'Phone', 1, 'bronze xiaomi, black case, cracked screen', 'incorrect', 'a colour the lexicon had to learn'],
    [$Q_XIA, 'Phone', 1, 'red motorola, black case, cracked screen', 'incorrect', 'a maker the lexicon had to learn'],
    ['black Sony headphones with a torn ear pad and a star sticker', 'Headphones', 1, 'black sony headphones, torn ear pad, star sticker, the audio cable is attached', 'verified', '"audio" is not a misspelled Audi'],
    ['red nintendo console with a cracked screen and a star sticker', 'Console', 1, 'red nintendo switch with a cracked screen and a star sticker', 'verified', '"switch" is not a misspelled Swatch'],
    ['black samsung phone with a cracked screen and a blue case with a cat sticker', 'Phone', 1, 'سامسونج اسود شاشتو مكسورة وكفرو ازرق عليه ستيكر قطة', 'verified', 'Levantine "his" endings'],
    ['black jacket with a torn sleeve and a red lining', 'Jacket', 6, 'جاكيت اسود كمو مشقوق وبطانتو حمرا', 'verified', '"كمو" is his sleeve, not a denial'],
    ['Black folding umbrella, the handle is wrapped in green tape', 'Umbrella', 8, 'شمسية سودا بتنطوي، والمسكة ملفوف عليها شريط لاصق أخضر', 'verified', 'how a mark is put on is not a detail'],
    [$Q_HOODY, 'Grey hoodie', 6, 'Nike hoodie M, bleach stain on left sleeve, S.H on label', 'verified', 'most of a long clue, initials included'],
    [$Q_HOODY, 'Grey hoodie', 6, 'Nike hoodie M, bleach stain on left sleeve, S.H on label, plus a broken zipper, my gym card, earphones, a pen, keys and a charger in the pocket, pen marks on the hood, a missing drawstring and a ketchup spot on the back',
        'incorrect', 'the same answer under a pile of unrecorded things'],
    // … while an owner who adds WHERE things are, or one more mark, is describing, not guessing
    ['black wallet with a cat sticker', 'Wallet', 7, 'black wallet, cat sticker on the front left corner, small scratch at the back', 'verified',
        'everything recorded, plus where it is and one more mark'],
    ['black wallet with a cat sticker', 'Wallet', 7, 'محفظة سودا عليها ستيكر قطة من قدام على الزاوية اليسار وفيها خدش صغير من ورا', 'verified',
        'the same, in Arabic'],
    [$Q_X, 'Phone', 1, 'red iphone 15 pro max, small scratch on the top left corner of the back, near the camera', 'verified',
        'most of the clue, plus a mark the finder did not record'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('42.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 43. A denial lands on the thing it denies and on nothing else. English puts that thing last
//     ("no deep scratches", "no phone case"); "I can't find my wallet" tells how it was lost;
//     «ماء» is water and not the particle «ما»; «ولا خدش» is "not a single scratch".
// ---------------------------------------------------------------------------
$Q_NOSCR = 'black iphone 13, no deep scratches, cat sticker on the back';
$Q_NOCASE = 'blue iphone 13, no phone case, cracked corner';
$Q_WALLET = 'red leather wallet with a dolphin sticker';
$Q_THERMOS = 'silver thermos with a star sticker and a dent';
$Q_NOSCR_AR = 'ايفون 13 اسود بدون خدوش وعليه ستيكر قطة';
$Q_WALAA = 'شنطة سودا مكتوب عليها اسم ولاء وعليها ملصق قطة';
foreach ([
    [$Q_NOSCR, 'Phone', 1, 'black iphone 13 with a cat sticker on the back and no scratches', 'verified', '"no deep scratches" records no scratches'],
    [$Q_NOSCR, 'Phone', 1, 'black iphone 13, cat sticker on the back, no visible scratches', 'verified', 'another word in front of the denied thing'],
    [$Q_NOSCR, 'Phone', 1, 'black iphone 13 with a cat sticker on the back, it has scratches', 'incorrect', 'scratches where none are recorded'],
    [$Q_NOCASE, 'Phone', 1, 'blue iphone 13 without a case, cracked corner', 'verified', '"no phone case" denies the case, not the phone'],
    [$Q_NOCASE, 'Phone', 1, 'blue iphone 13 in a case, cracked corner', 'incorrect', 'a case where none is recorded'],
    ['hp laptop with its charger and a cat sticker', 'Laptop', 1, 'hp laptop with a cat sticker, not the original charger', 'verified', '"not the original charger" still has a charger'],
    ['black bag with a red sticker and a torn strap', 'Bag', 4, 'black bag with a red sticker, no blue sticker, torn strap', 'verified', 'a denial narrowed by a colour leaves the sticker'],
    ['black bag with a red sticker and a torn strap', 'Bag', 4, 'black bag, torn strap, no sticker', 'incorrect', 'the sticker denied outright'],
    ['blue bottle with a dolphin sticker and a white cap', 'Bottle', 8, 'blue bottle with a dolphin sticker, without its cap', 'incorrect', '"without its cap" denies the cap'],
    ['red bag with a star patch', 'Bag', 4, 'no its red with a star patch', 'verified', '"no, its red" is another sentence'],
    [$Q_WALLET, 'Wallet', 7, "I can't find my red leather wallet with the dolphin sticker", 'verified', 'telling how it was lost denies nothing'],
    [$Q_WALLET, 'Wallet', 7, "I haven't seen my red leather wallet since monday, it has a dolphin sticker", 'verified', 'the same with "seen"'],
    [$Q_WALLET, 'Wallet', 7, "can't find the wallet, red leather with a dolphin sticker", 'verified', 'the listed item itself cannot be found'],
    ['red leather wallet with the name Omar written inside and a dolphin sticker', 'Wallet', 7, "red leather wallet, dolphin sticker, can't see my name on it", 'incorrect', 'a recorded name the answer cannot see'],
    ['black bag with a nike logo and a torn strap', 'Bag', 4, "black bag with a torn strap, can't see any logo", 'incorrect', 'a recorded logo the answer cannot see'],
    ['شنطة سودا عليها ملصق قطة وسحابها مكسور', 'شنطة', 4, 'مش لاقي شنطتي السودا اللي عليها ملصق قطة وسحابها مكسور', 'verified', 'the same story in Arabic'],
    [$Q_THERMOS, 'Thermos', 8, 'ترمس ماء عليه ملصق نجمة وفيه طعجة', 'verified', '"ماء" is water, not the particle'],
    [$Q_THERMOS, 'Thermos', 8, 'ترمس ما عليه ملصق وفيه طعجة', 'incorrect', 'the particle itself still denies'],
    ['ترمس ماء عليه ملصق نجمة', 'ترمس', 8, 'ترمس بدون ملصق نجمة', 'incorrect', 'a clue that mentions water records the sticker as there'],
    [$Q_NOSCR_AR, 'Phone', 1, 'ايفون 13 اسود ولا خدش وعليه ستيكر قطة', 'verified', '"ولا خدش" is not a single scratch'],
    [$Q_NOSCR_AR, 'Phone', 1, 'ايفون 13 اسود ما فيه ولا خدش وعليه ستيكر قطة', 'verified', 'the same after "ما فيه"'],
    ['ايفون 13 اسود مخدوش وعليه ستيكر قطة', 'Phone', 1, 'ايفون 13 اسود ولا خدش وعليه ستيكر قطة', 'incorrect', 'no scratch, where one is recorded'],
    ['ايفون 13 اسود وعليه ستيكر قطة', 'Phone', 1, 'ايفون 13 اسود ولا ازرق وعليه ستيكر قطة', 'incorrect', 'between two colours "ولا" is still "or"'],
    ['ايفون 13 اسود وعليه ستيكر قطة', 'Phone', 1, 'ايفون 13 ولا 14 اسود وعليه ستيكر قطة', 'incorrect', 'and between two generations'],
    [$Q_WALAA, 'شنطة', 4, 'شنطة سودا عليها ملصق قطة ومكتوب عليها اسم ولاء', 'verified', 'the name ولاء is a name, not "or"'],
    [$Q_WALAA, 'شنطة', 4, 'شنطة سودا عليها ملصق قطة ومكتوب عليها اسم سارة', 'incorrect', 'and another name is not it'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('43.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 44. An Arabic part that refers back ("سحابها", "بسحاب") carries its own colour; a number
//     written ON the item is exact, while a number to call describes nothing; a comma
//     between digits is a separator only where it can be one.
// ---------------------------------------------------------------------------
$Q_ZIP = 'black bag with a red zipper and a star sticker';
$Q_TEL = 'brown wallet, paper inside with 0791234567 written on it';
$Q_MAH = 'white anker power bank 20,000 mah with a cat sticker';
$Q_CARDNO = 'student card number 20217730 with a cracked corner';
$Q_OWNNO = 'black samsung phone, its number is 0791234567';
foreach ([
    [$Q_ZIP, 'Bag', 4, 'شنطة سحابها احمر وعليها ملصق نجمة', 'verified', 'the zipper is red, not the bag'],
    [$Q_ZIP, 'Bag', 4, 'شنطة بسحاب احمر وعليها ملصق نجمة', 'verified', 'the same with an attached "with"'],
    [$Q_ZIP, 'Bag', 4, 'شنطة سحابها ازرق وعليها ملصق نجمة', 'incorrect', 'another colour for the zipper'],
    [$Q_ZIP, 'Bag', 4, 'شنطة حمرا سحابها اسود وعليها ملصق نجمة', 'incorrect', 'the two colours the wrong way round'],
    ['blue bottle with a white lid and a dolphin sticker', 'Bottle', 8, 'مطرة غطاها ابيض وعليها ملصق دلفين', 'verified', 'the lid is white, not the bottle'],
    [$Q_TEL, 'Wallet', 7, 'brown wallet, paper inside with 0791234567 written on it', 'verified', 'a number written on the item'],
    [$Q_TEL, 'Wallet', 7, 'brown wallet with a paper, 079 123 4567', 'verified', 'the same number typed bare and in groups'],
    [$Q_TEL, 'Wallet', 7, 'brown wallet, paper inside with 0795555555 written on it', 'incorrect', 'another number'],
    [$Q_TEL, 'Wallet', 7, 'brown wallet with a paper inside', 'incorrect', 'the number left out'],
    ['brown leather wallet with a dolphin sticker', 'Wallet', 7, 'brown leather wallet with a dolphin sticker, call me on 0795555555', 'verified', 'a number to call describes nothing'],
    ['red iphone 15 256gb', 'Phone', 1, 'iphone 15,256gb,red', 'verified', 'commas without spaces are a list'],
    ['iphone 15,256gb,red', 'Phone', 1, 'red iphone 15 128gb', 'incorrect', 'and the capacity in that list is exact'],
    [$Q_MAH, 'Power bank', 1, 'white anker powerbank 20000mah cat sticker', 'verified', 'a thousands separator is not a list'],
    [$Q_MAH, 'Power bank', 1, 'white anker powerbank 10,000 mah cat sticker', 'incorrect', 'another capacity'],
    // "my number is …" is how to reach the claimant — unless the found item is a phone
    [$Q_CARDNO, 'Card', 2, 'student card 20217730, cracked corner, my phone number is 0795555555', 'verified', 'the card number, and a number to reach the claimant on'],
    [$Q_CARDNO, 'Card', 2, 'بطاقة جامعية رقمها 20217730 وزاويتها مكسورة ورقم تلفوني 0795555555', 'verified', 'the same in Arabic'],
    [$Q_CARDNO, 'Card', 2, 'student card, cracked corner, my phone number is 0795555555', 'incorrect', 'a telephone number is not the card number'],
    [$Q_OWNNO, 'Phone', 1, 'black samsung, my number is 0791234567', 'verified', 'for a found phone "my number" is the phone’s own'],
    [$Q_OWNNO, 'Phone', 1, 'black samsung, my number is 0795555555', 'incorrect', 'and another number is not it'],
    [$Q_TEL, 'Wallet', 7, 'brown wallet with a paper inside, my number is 0791234567', 'verified', 'the owner’s own number, written on the paper'],
    ['red leather wallet', 'Wallet', 7, 'red leather wallet, my number is 0795555555', 'verified', 'a contact number costs a short answer nothing'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('44.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 45. A typing slip is forgiven; a real word that only looks like the detail is not that
//     detail. One slip in an ordinary word, two only in a word of nine letters or more.
// ---------------------------------------------------------------------------
foreach ([
    ['black leather notebook', 'Notebook', 5, 'blak leather notebook', 'verified', 'a slip that is no word'],
    ['black leather notebook', 'Notebook', 5, 'blank leather notebook', 'incorrect', '"blank" is a word, not the colour black'],
    ['steel bottle with a green lid and a dent', 'Bottle', 8, 'stel bottle, gren lid, dent', 'verified', 'one slip in each of two words'],
    ['steel bottle with a green lid and a dent', 'Bottle', 8, 'steal bottle, greek lid, dent', 'incorrect', 'two real words that only look like the details'],
    ['keys with a motorcycle keyring', 'Keys', 3, 'keys with a motocycel keyring', 'verified', 'two slips in a ten-letter word'],
    ['keys with a dinosaur keyring', 'Keys', 3, 'keys with a dinosuar keyring', 'verified', 'two neighbouring letters swapped'],
    ['keys with a dinosaur keyring', 'Keys', 3, 'keys with a dinasuor keyring', 'incorrect', 'two slips in an eight-letter word'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('45.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 46. What stands on the listing weighs nothing, in whatever sense the listing uses the word:
//     "central" beside a Central Library, the "1" of Gate 1, "left" in "left in the changing
//     area" — and the same words misspelled. Such a clue is refused when it is recorded; had
//     it been recorded before that check existed, nobody could be verified against it, not
//     even with its own text. A letter that happens to stand on the listing is still exact.
// ---------------------------------------------------------------------------
$db = fresh_db();
$m = new MatchingService($db);
$Q_LIB = ['Found keychain', 'A keychain found on a desk in the Central Library.', 'Describe the colour, material and the charm.', 3, 1];
$Q_GATE = ['Found ID card', 'An ID card found near the entrance.', 'Whose name is on it?', 2, 15];
$Q_GYM = ['Found hoodie', 'A hoodie somebody left in the changing area.', 'What size is it?', 6, 2];
$Q_PBANK = ['Found power bank', 'A power bank found in the library.', 'What brand is it?', 1, 1];
$Q_DEC12 = ['Found phone', 'Found on 12 December near gate 2 at 3 pm.', null, 1, 2];
foreach ([
    [$Q_LIB, 'the keychain from central', false, 'a word of the location'],
    [$Q_LIB, 'cntral keychain', false, 'the same word misspelled'],
    [$Q_LIB, 'المفاتيح من المكتبة المركزية', false, 'the location in Arabic'],
    [$Q_GATE, 'id card found at gate no. 1', false, 'the number of the gate'],
    [$Q_GYM, 'left hoodie in the changing area', false, 'a verb of the description read as a side'],
    [$Q_PBANK, 'power bank from the library', false, 'the two halves of the item\'s own name'],
    [$Q_LIB, 'blue leather keychain with a dolphin', true, 'details the listing does not show'],
    [$Q_GATE, 'student id of Omar Haddad, cracked corner', true, 'a name and a mark'],
    [$Q_LIB, 'no charm', true, 'a thing the listing only asks about, recorded as absent'],
] as $i => [$L, $clue, $want, $label]) {
    T::eq('46.' . ($i + 1) . ' ' . $label . ' -> ' . ($want ? 'accepted' : 'refused as not private') . ': ' . $clue,
        $want, MatchingService::clueAddsPrivateDetail($clue, $m->listingText($L[0], $L[1], $L[2], $L[3], $L[4])));
}
foreach ([
    [$Q_LIB, 'the keychain from central', 'central', 'incorrect', 'one word copied from the listing'],
    [$Q_LIB, 'the keychain from central', 'the keychain from central', 'incorrect', 'the public-only clue typed back'],
    [$Q_GATE, 'id card found at gate no. 1', 'number 1', 'incorrect', 'the gate number'],
    [$Q_GYM, 'left hoodie in the changing area', 'left', 'incorrect', 'a word of the description'],
    [$Q_LIB, 'blue leather keychain with a dolphin', 'blue leather dolphin keychain', 'verified', 'real private details on the same listing'],
    [['Found ring', 'A ring found on a sink.', 'What is engraved inside?', 7, 12], 'silver ring with the letter N engraved inside',
        'silver ring, N engraved inside', 'verified', 'the engraved letter, found in Building N'],
    [['Found ring', 'A ring found on a sink.', 'What is engraved inside?', 7, 12], 'silver ring with the letter N engraved inside',
        'silver ring', 'incorrect', 'that letter left out'],
    [['Found ring', 'A ring found on a sink.', 'What is engraved inside?', 7, 12], 'silver ring with the letter N engraved inside',
        'silver ring with the letter M engraved inside', 'incorrect', 'another letter'],
    [['Found item', 'An item was handed in.', null, 8, 2], 'it is mine', 'it is mine', 'incorrect', 'a clue with nothing in it, typed back'],
    [['Found item', 'An item was handed in.', null, 8, 2], "it's", 'it s', 'incorrect', 'filler against filler'],
    // … but a number the clue ties to the item is not "on the listing" because the same
    // digits stand there as a date, a time or a gate
    [$Q_DEC12, 'iphone 12 pro blue', 'iphone 12 pro', 'verified', 'the generation, on a listing dated the 12th'],
    [$Q_DEC12, 'iphone 12 pro blue', 'iphone 13 pro', 'incorrect', 'and another generation is still another'],
    [$Q_DEC12, 'samsung s22 128gb with 2 stickers', 'samsung s22 with 2 stickers', 'verified', 'a count, on a listing found at gate 2'],
    [$Q_GATE, 'id card with 1 sticker and a torn corner', 'id card, 1 sticker, torn corner', 'verified', 'a count of one, on a listing at Gate 1'],
] as $i => [$L, $clue, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $L[0], $L[1], $L[2], $L[3], $L[4]);
    T::eq('46.' . ($i + 10) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}
foreach ([['iphone 12 pro blue', 6.0, 'generation and all'], ['found on 12 december', 0.0, 'the date itself']] as $i => [$clue, $want, $label]) {
    T::eq('46.' . ($i + 24) . ' private weight of “' . $clue . '” on that listing (' . $label . ')', $want,
        round(ClueMatcher::privateWeight($clue, $m->listingText($Q_DEC12[0], $Q_DEC12[1], (string)$Q_DEC12[2], $Q_DEC12[3], $Q_DEC12[4])), 2));
}

// ---------------------------------------------------------------------------
// 47. Words with two readings are read by what stands beside them: a month beside a day,
//     "بعد الظهر" as the afternoon, a laughing face as a smiley, "سحابه" after a bag as its
//     zipper — while the car maker, the cloud and the side of the item keep their meaning.
// ---------------------------------------------------------------------------
$Q_NISSAN = 'مفتاح سيارة نيسان مع ميدالية جلد سودا';
$Q_BUDS = 'white earphones with a cracked case and a star sticker';
foreach ([
    [BM_PHONE_CLUE, 'Phone', 1, 'red iphone 15 pro max, lost on 14 May', 'verified', 'a day beside "May" is a date'],
    [BM_PHONE_CLUE, 'Phone', 1, 'red iphone 15 pro max, lost it on 3 mar', 'verified', 'and beside "mar"'],
    [BM_PHONE_CLUE, 'Phone', 1, 'ايفون 15 برو ماكس احمر ضاع يوم ٥ نيسان', 'verified', '"٥ نيسان" is a date, not a Nissan'],
    [BM_PHONE_CLUE, 'Phone', 1, 'ايفون 15 برو ماكس احمر ضاع في رمضان يوم 12', 'verified', 'a day of Ramadan'],
    [BM_PHONE_CLUE, 'Phone', 1, 'ايفون 15 برو ماكس احمر ضاع قبل ساعتين', 'verified', 'two hours ago'],
    [$Q_NISSAN, 'مفاتيح', 3, 'مفتاح نيسان وميدالية جلد سودا', 'verified', 'the car maker is still the car maker'],
    [$Q_NISSAN, 'مفاتيح', 3, 'مفتاح تويوتا وميدالية جلد سودا', 'incorrect', 'and another maker is not it'],
    ['black iphone 13 with a cat sticker on the front and a cracked corner', 'Phone', 1, 'ايفون 13 اسود عليه ستيكر قطة من قدام وزاويته مكسورة، ضاع بعد الظهر', 'verified', '"بعد الظهر" is the afternoon, not the back'],
    ['black iphone 13 with a cat sticker on the front and a cracked corner', 'Phone', 1, 'ايفون 13 اسود عليه ستيكر قطة على الظهر وزاويته مكسورة', 'incorrect', 'the back, where the front is recorded'],
    ['black backpack with a smiley sticker on the back pocket and a torn strap', 'Backpack', 4, 'شنطة ظهر سودا عليها ملصق وجه ضاحك على الجيب الخلفي وحزامها مقطوع', 'verified', 'a laughing face is a smiley'],
    ['black bag with a broken zipper and a star sticker', 'Bag', 4, 'شنطة سودا سحابه مكسور وعليها ملصق نجمة', 'verified', '"سحابه" after a bag is its zipper'],
    ['blue keychain with a cloud charm', 'Keys', 3, 'ميدالية زرقا عليها سحابة', 'verified', 'and a cloud is still a cloud'],
    [$Q_BUDS, 'Earphones', 1, 'سماعات بيض كفرها مكسور وعليه ملصق نجمة', 'verified', 'a plural colour'],
    [$Q_BUDS, 'Earphones', 1, 'سماعات سود كفرها مكسور وعليه ملصق نجمة', 'incorrect', 'another plural colour'],
    ['black jacket with a broken zipper and a torn pocket', 'Jacket', 6, 'جاكيت اسود وسحابه مكسور وجيبته مشقوقة', 'verified', '"وسحابه" in the description of a jacket is its zipper'],
    ['grey hoodie with a red zipper and a star patch', 'Hoodie', 6, 'هودي رمادي سحابه احمر وعليه رقعة نجمة', 'verified', 'and it carries its own colour'],
    ['grey hoodie with a red zipper and a star patch', 'Hoodie', 6, 'هودي رمادي سحابه ازرق وعليه رقعة نجمة', 'incorrect', 'another colour for it'],
    ['black bag with a cloud sticker and a torn strap', 'Bag', 4, 'شنطة سودا عليها ملصق سحابة وحزامها مقطوع', 'verified', 'after a sticker the same word is a cloud'],
    ['black bag with a cloud sticker and a torn strap', 'Bag', 4, 'شنطة سودا عليها ملصق نجمة وحزامها مقطوع', 'incorrect', 'and another motif is not it'],
    ['green spiral notebook with a physics label', 'Notebook', 5, 'دفتر سلك اخضر عليه ملصق فيزياء', 'verified', '"دفتر سلك" is a spiral notebook, and a label is a «ملصق»'],
    ['دفتر سلك اخضر عليه ملصق فيزياء', 'دفتر', 5, 'green spiral notebook with a physics label', 'verified', 'the same, the other way round'],
    ['green spiral notebook with a physics label', 'Notebook', 5, 'دفتر سلك ازرق عليه ملصق فيزياء', 'incorrect', 'another colour'],
    ['white charger with a braided cable and a star sticker', 'Charger', 1, 'شاحن ابيض وسلك مجدول وعليه ملصق نجمة', 'verified', 'a cable is still a cable'],
    ['blue dog-eared notebook with a coffee stain', 'Notebook', 5, 'blue notebook, dog eared, coffee stain', 'verified', '"dog-eared" is wear, not a dog'],
    ['blue notebook with a dog sticker and a coffee stain', 'Notebook', 5, 'blue dog-eared notebook with a coffee stain', 'incorrect', 'and wear is not a dog sticker'],
    ['blue ring binder with a cat sticker', 'Folder', 5, 'ملف ازرق عليه ملصق قطة', 'verified', 'a ring binder is a folder, not a ring'],
    ['black bag, the zipper pull is missing', 'Bag', 4, 'my bag is lost, it is black', 'incorrect', '"my bag is lost" is the story, not a missing part'],
    ['black bag, the zipper pull is missing', 'Bag', 4, 'black bag and the zip tab is gone', 'verified', 'the missing part in other words'],
] as $i => [$clue, $title, $cat, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($clue, $title, $title, null, $cat);
    T::eq('47.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}

// ---------------------------------------------------------------------------
// 48. The two cases the comment on ClueMatcher::STRONG_EVIDENCE names. A long clue does not
//     ask for ever more: 8.5 of 17.5 with nothing wrong is enough; 7.5 of 15.5 is not.
// ---------------------------------------------------------------------------
$Q_MINI = ['iPhone', 'An iPhone found on a bench outside the lecture hall.', 'What is the wallpaper, and what does the case look like?', 1, 4,
           'iPhone 13 mini 128GB pink, purple silicone case, wallpaper is a photo of Petra, scratch on the back camera lens'];
$Q_PBK = ['Power bank', 'A power bank found plugged into a wall socket in the corridor.', 'What brand and capacity is it, and what is on the back?', 1, 5,
          'Anker power bank 20000mAh black, short orange cable attached, panda sticker on the back, one corner dented'];
foreach ([
    [$Q_MINI, 'I think it is my iphone 13 mini, pink with a purple case, the wallpaper is Petra', 'verified', 'strong, clean evidence from a long clue'],
    [$Q_PBK, 'Anker 20000mAh with a panda sticker', 'incorrect', 'just short of it'],
    [$Q_PBK, 'panda sticker on the back, orange cable, black Anker', 'verified', 'enough of the same clue by share'],
] as $i => [$L, $answer, $want, $label]) {
    [$db, $rid] = bm_listing($L[5], $L[0], $L[1], $L[2], $L[3], $L[4]);
    T::eq('48.' . ($i + 1) . ' ' . $label . ': ' . $answer, $want, bm_answer($db, $rid, 101, $answer)['result']);
}
foreach ([[$Q_MINI, 'I think it is my iphone 13 mini, pink with a purple case, the wallpaper is Petra', 17.5, 8.5],
          [$Q_PBK, 'Anker 20000mAh with a panda sticker', 15.5, 7.5]] as $i => [$L, $answer, $private, $confirmed]) {
    $r = ClueMatcher::evaluate($answer, $L[5], (new MatchingService(fresh_db()))->listingText($L[0], $L[1], $L[2], $L[3], $L[4]));
    T::eq('48.' . ($i + 4) . ' the weights the comment quotes: ' . $answer, [$private, $confirmed],
        [round((float)$r['private_weight'], 2), round((float)$r['matched_weight'], 2)]);
}

T::summary('blind-matching');
exit(T::$fail === 0 ? 0 : 1);
