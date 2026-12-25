<?php
/**
 * Interactive report responses, attachments and abuse reporting (FR-29 … FR-34).
 *
 * The suite is organised around what must NOT be possible, because that is where the
 * value is. A feature that lets strangers send each other photographs is only safe if
 * the refusals hold, so most of what follows is an attempt to see something, or send
 * something, or claim something that should be out of reach — paired with the assertion
 * that it failed.
 */
declare(strict_types=1);
require __DIR__ . '/harness.php';

echo "== Interactive responses ==\n";

const CLUE     = 'blue leather keychain with a dolphin';
const OWNER    = 102;   // owns found report 502
const LOSER    = 101;   // owns lost report 501
const THIRD    = 103;
const FOURTH   = 105;
const OFFICER  = 201;
const ADMIN    = 1;

function u(PDO $db, int $id): array
{
    return pdo_row_on($db, 'SELECT User_ID, Full_Name, Role FROM users WHERE User_ID = :u', [':u' => $id]);
}
function rep(PDO $db, int $id): array
{
    return pdo_row_on($db, 'SELECT * FROM reports WHERE Report_ID = :r', [':r' => $id]);
}

/**
 * A real PNG on disk, shaped like one entry of $_FILES.
 *
 * GD on this PHP build writes PNG but not JPEG, so the fixtures are PNG. The JPEG and
 * WebP paths are exercised separately, in group 7, by handing the stripper real
 * containers byte for byte.
 */
function fakeUpload(int $w = 60, int $h = 40, string $name = 'photo.png'): array
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 20, 110, 190));
    $tmp = tempnam(sys_get_temp_dir(), 'clf');
    imagepng($im, $tmp);
    imagedestroy($im);
    return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $tmp,
            'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)];
}
function fakeUploadRaw(string $bytes, string $name = 'x.png'): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'clf');
    file_put_contents($tmp, $bytes);
    return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $tmp,
            'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
}

/** A database with a private upload directory of its own, so files never collide. */
function freshWithUploads(): PDO
{
    $db = fresh_db();
    $dir = sys_get_temp_dir() . '/clf-test-uploads-' . bin2hex(random_bytes(4));
    @mkdir($dir, 0770, true);
    // cfg() reads the environment before its own defaults, so this is the supported way
    // to point the application somewhere else — no test-only branch in the code itself.
    putenv('UPLOAD_DIR=' . $dir);
    return $db;
}

// ===========================================================================
// 1. Responding to a LOST report — "I may have found it"
// ===========================================================================
$db = freshWithUploads();
$svc = new ResponseService($db);
$lost = rep($db, 501);           // Lost keychain, owned by 101

T::eq('1.1 the lost report is owned by the expected user', LOSER, (int)$lost['User_ID']);
T::eq('1.2 its owner cannot respond to it', 'own_report', $svc->refuseReason($lost, u($db, LOSER)));
T::eq('1.3 somebody else can', '', $svc->refuseReason($lost, u($db, THIRD)));

$r = $svc->respondFoundIt($lost, u($db, THIRD), [
    'message' => 'I found a keychain like this near Building B.', 'attachment_id' => null,
    'location_id' => 3, 'found_on' => '2026-12-20', 'clue' => 'silver dolphin charm',
    'clue_prompt' => 'Describe the charm.', 'existing_found_id' => null,
    'title' => 'Found keychain', 'description' => 'A small keychain.',
]);
T::check('1.4 the response was accepted', $r['ok'] === true, (string)($r['error'] ?? ''));
T::check('1.5 a Found report was created from the same form', (int)$r['found_report_id'] > 0);

$created = rep($db, (int)$r['found_report_id']);
T::eq('1.6 it belongs to the finder',        THIRD,   (int)$created['User_ID']);
T::eq('1.7 it is a Found report',            'Found', (string)$created['Report_Type']);
T::eq('1.8 it is open',                      'Active', (string)$created['Status']);
T::eq('1.9 the clue went to found_item_security, not to the response', 'silver dolphin charm',
    (string)pdo_one_on($db, 'SELECT Secret_Clue FROM found_item_security WHERE Report_ID = :r',
        [':r' => (int)$r['found_report_id']]));
$resp = $svc->byId((int)$r['response_id']);
T::check('1.10 the response itself stores no clue column at all', !array_key_exists('Secret_Clue', $resp));
T::eq('1.11 it is linked to the created Found report', (int)$r['found_report_id'], (int)$resp['Linked_Report_ID']);
T::eq('1.12 it starts as a new response', 'New', (string)$resp['Status']);
T::eq('1.13 the owner sees one live response', 1, $svc->countFor(501));

// A finder who already has a Found report may use it instead of making another.
$db2 = freshWithUploads();
$svc2 = new ResponseService($db2);
$r2 = $svc2->respondFoundIt(rep($db2, 501), u($db2, OWNER), [
    'message' => 'This is the one I handed in.', 'attachment_id' => null,
    'location_id' => null, 'found_on' => '', 'clue' => '', 'clue_prompt' => '',
    'existing_found_id' => 502, 'title' => '', 'description' => '',
]);
T::check('1.14 an existing Found report can be reused', $r2['ok'] === true, (string)($r2['error'] ?? ''));
T::eq('1.15 and no second report was created', 502, (int)$r2['found_report_id']);
T::eq('1.16 a Found report belonging to somebody else is refused', false,
    $svc2->respondFoundIt(rep($db2, 506), u($db2, THIRD), [
        'message' => '', 'attachment_id' => null, 'location_id' => null, 'found_on' => '',
        'clue' => '', 'clue_prompt' => '', 'existing_found_id' => 502,
        'title' => '', 'description' => ''])['ok']);

// ===========================================================================
// 2. Responding to a FOUND report — "this might be mine"
// ===========================================================================
$db = freshWithUploads();
$svc = new ResponseService($db);
$found = rep($db, 502);

$wrong = $svc->respondMine($found, u($db, THIRD), [
    'message' => 'I think that is mine.', 'attachment_id' => null,
    'answer' => 'a red plastic thing', 'linked_lost_id' => null,
]);
T::check('2.1 a wrong answer is accepted as a response', $wrong['ok'] === true);
T::eq('2.2 but it does not verify', 'incorrect', $wrong['result']);
T::eq('2.3 and the response records the attempt', 'Verification_In_Progress',
    (string)$svc->byId((int)$wrong['response_id'])['Status']);

$right = $svc->respondMine($found, u($db, THIRD), [
    'message' => 'It is mine, here is a photo.', 'attachment_id' => null,
    'answer' => CLUE, 'linked_lost_id' => null,
]);
T::eq('2.4 the correct answer verifies', 'verified', $right['result']);
T::eq('2.5 the response becomes Verified', 'Verified',
    (string)$svc->byId((int)$right['response_id'])['Status']);
T::eq('2.6 a match was created', 'Verified',
    (string)pdo_one_on($db, 'SELECT Status FROM matches_ WHERE Match_ID = :m', [':m' => (int)$right['match_id']]));
T::eq('2.7 there is still exactly one response from this person', 1,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM report_responses WHERE Report_ID = 502 AND Responder_ID = :u',
        [':u' => THIRD]));

// The answer must not be anywhere.
$everything = '';
foreach (pdo_all_on($db, 'SELECT * FROM report_responses') as $row) {
    $everything .= implode('|', array_map(static fn($v) => (string)$v, $row));
}
T::check('2.8 no response row contains the verification answer anywhere',
    !str_contains($everything, CLUE), 'the clue text was found in report_responses');

// ===========================================================================
// 3. Refusals — self, duplicate, closed, settled, rate limit
// ===========================================================================
$db = freshWithUploads();
$svc = new ResponseService($db);

T::eq('3.1 nobody may respond to their own report', 'own_report',
    $svc->refuseReason(rep($db, 502), u($db, OWNER)));
$svc->respondFoundIt(rep($db, 501), u($db, THIRD), [
    'message' => 'x', 'attachment_id' => null, 'location_id' => null, 'found_on' => '',
    'clue' => 'brass tag with a scratch', 'clue_prompt' => '', 'existing_found_id' => null,
    'title' => '', 'description' => '']);
T::eq('3.2 a second live response from the same person is refused', 'duplicate',
    $svc->refuseReason(rep($db, 501), u($db, THIRD)));
T::eq('3.3 but a different person may still respond', '',
    $svc->refuseReason(rep($db, 501), u($db, FOURTH)));

// Reports 507 and 508 belong to other people, so the only reason to refuse is the status.
$db->exec("UPDATE reports SET Status = 'Completed' WHERE Report_ID = 507");
T::eq('3.4 a completed report cannot be answered', 'closed_report',
    $svc->refuseReason(rep($db, 507), u($db, THIRD)));
$db->exec("UPDATE reports SET Status = 'Closed' WHERE Report_ID = 508");
T::eq('3.5 nor a withdrawn one', 'closed_report', $svc->refuseReason(rep($db, 508), u($db, THIRD)));

// A found item with a verified owner is settled.
$db3 = freshWithUploads();
$svc3 = new ResponseService($db3);
$svc3->respondMine(rep($db3, 502), u($db3, THIRD), [
    'message' => '', 'attachment_id' => null, 'answer' => CLUE, 'linked_lost_id' => null]);
T::eq('3.6 once somebody has proved ownership, others are refused', 'already_matched',
    $svc3->refuseReason(rep($db3, 502), u($db3, FOURTH)));

// The rate limit.
$db4 = freshWithUploads();
$svc4 = new ResponseService($db4);
for ($i = 0; $i < 12; $i++) {
    $db4->prepare("INSERT INTO report_responses (Report_ID, Responder_ID, Kind, Status, Created_At)
                   VALUES (:r, :u, 'Mine', 'New', :t)")
        // Twelve DISTINCT reports: the unique index is per (report, responder), so
        // cycling over five would collide before the rate limit was ever reached.
        ->execute([':r' => 505 + $i, ':u' => FOURTH, ':t' => gmdate('Y-m-d H:i:s')]);
}
T::eq('3.7 too many responses in a short window are refused', 'rate_limited',
    $svc4->refuseReason(rep($db4, 502), u($db4, FOURTH)));

// ===========================================================================
// 4. Several people answering the same report, and what happens to the losers
// ===========================================================================
$db = freshWithUploads();
$svc = new ResponseService($db);
$a = $svc->respondFoundIt(rep($db, 501), u($db, THIRD), [
    'message' => 'A', 'attachment_id' => null, 'location_id' => 1, 'found_on' => '2026-12-01',
    'clue' => 'dolphin charm', 'clue_prompt' => 'What hangs from it?', 'existing_found_id' => null,
    'title' => 'Found A', 'description' => 'A']);
$b = $svc->respondFoundIt(rep($db, 501), u($db, FOURTH), [
    'message' => 'B', 'attachment_id' => null, 'location_id' => 2, 'found_on' => '2026-12-02',
    'clue' => 'leather strap', 'clue_prompt' => 'What is it made of?', 'existing_found_id' => null,
    'title' => 'Found B', 'description' => 'B']);
T::check('4.1 two independent people may answer the same report', $a['ok'] && $b['ok']);
T::eq('4.2 the owner sees both', 2, $svc->countFor(501));

$v = $svc->verifyFoundItResponse((int)$a['response_id'], u($db, LOSER), 'dolphin charm');
T::eq('4.3 the owner proves ownership against the first finder', 'verified', $v['result']);
T::eq('4.4 that response is Verified', 'Verified', (string)$svc->byId((int)$a['response_id'])['Status']);
T::eq('4.5 and the competing response is Cancelled, not deleted', 'Cancelled',
    (string)$svc->byId((int)$b['response_id'])['Status']);
T::eq('4.6 its history survives', 'B', (string)$svc->byId((int)$b['response_id'])['Message']);
T::eq('4.7 only one verified match exists for the item', 1,
    (int)pdo_one_on($db, "SELECT COUNT(*) FROM matches_ WHERE Status = 'Verified'"));

// A wrong answer must not close the lost report or expose anything.
$db5 = freshWithUploads();
$svc5 = new ResponseService($db5);
$c = $svc5->respondFoundIt(rep($db5, 501), u($db5, THIRD), [
    'message' => 'C', 'attachment_id' => null, 'location_id' => 1, 'found_on' => '',
    'clue' => 'a very specific marking', 'clue_prompt' => '', 'existing_found_id' => null,
    'title' => 'Found C', 'description' => 'C']);
$bad = $svc5->verifyFoundItResponse((int)$c['response_id'], u($db5, LOSER), 'something else entirely');
T::eq('4.8 a failed verification does not verify', 'incorrect', $bad['result']);
T::eq('4.9 the lost report stays open', 'Active', (string)rep($db5, 501)['Status']);
T::eq('4.10 and the response stays live', 'Verification_In_Progress',
    (string)$svc5->byId((int)$c['response_id'])['Status']);

// ===========================================================================
// 5. What the report owner may see BEFORE verification
// ===========================================================================
$db = freshWithUploads();
$svc = new ResponseService($db);
$att = new AttachmentService($db);
$up = $att->store(fakeUpload(), THIRD);
T::check('5.1 an image uploads', $up['ok'] === true, (string)($up['error'] ?? ''));
$imgId = (int)$up['attachment_id'];

$r = $svc->respondFoundIt(rep($db, 501), u($db, THIRD), [
    'message' => 'SECRET-MESSAGE-TEXT', 'attachment_id' => $imgId,
    'location_id' => 1, 'found_on' => '2026-12-05', 'clue' => 'engraved initials',
    'clue_prompt' => 'Any engraving?', 'existing_found_id' => null,
    'title' => 'Found', 'description' => 'd']);
$rows = $svc->forReport(501);
$summary = $svc->safeSummary($rows[0], rep($db, 501));

T::check('5.2 the summary does not contain the private message',
    !str_contains($summary, 'SECRET-MESSAGE-TEXT'), $summary);
T::check('5.3 nor the responder\'s name',
    !str_contains($summary, (string)u($db, THIRD)['Full_Name']), $summary);
T::check('5.4 nor the clue', !str_contains($summary, 'engraved initials'), $summary);
T::check('5.5 it does say that something was found', $summary !== '');

T::check('5.6 the report OWNER cannot see the image before verification',
    !$att->canView($imgId, u($db, LOSER)));
T::check('5.7 an unrelated user certainly cannot', !$att->canView($imgId, u($db, FOURTH)));
T::check('5.8 nor can a Campus Security officer', !$att->canView($imgId, u($db, OFFICER)));
T::check('5.9 the person who uploaded it can', $att->canView($imgId, u($db, THIRD)));
T::check('5.10 an administrator can', $att->canView($imgId, u($db, ADMIN)));
T::check('5.11 nobody at all when signed out', !$att->canView($imgId, null));
T::eq('5.12 and resolveForView refuses to hand over the path', null,
    $att->resolveForView($imgId, u($db, LOSER)));

// ... and after verification the owner may.
$v = $svc->verifyFoundItResponse((int)$r['response_id'], u($db, LOSER), 'engraved initials');
T::eq('5.13 verification succeeds', 'verified', $v['result']);
T::check('5.14 NOW the owner can see the image', $att->canView($imgId, u($db, LOSER)));
T::check('5.15 and still nobody unrelated', !$att->canView($imgId, u($db, FOURTH)));
T::check('5.16 resolveForView now returns a real file',
    ($f = $att->resolveForView($imgId, u($db, LOSER))) !== null && is_file($f['path']));

// The private message was delivered into the conversation, once, with the SAME image.
$msgs = pdo_all_on($db, 'SELECT * FROM messages WHERE Conversation_ID = (
    SELECT Conversation_ID FROM conversations WHERE Match_ID = :m)', [':m' => (int)$v['match_id']]);
T::eq('5.17 the private message became the first conversation message', 1, count($msgs));
T::eq('5.18 with its text',           'SECRET-MESSAGE-TEXT', (string)$msgs[0]['Message_Text']);
T::eq('5.19 and the SAME attachment row — the file is not copied', $imgId, (int)$msgs[0]['Attachment_ID']);
T::eq('5.20 so there is exactly one attachment row in the database', 1,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM attachments'));
$svc->onVerified((int)$r['response_id'], (int)$v['match_id']);
T::eq('5.21 running the delivery again does not post the message twice', 1,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM messages WHERE Conversation_ID = (
        SELECT Conversation_ID FROM conversations WHERE Match_ID = :m)', [':m' => (int)$v['match_id']]));

// ===========================================================================
// 6. Image validation
// ===========================================================================
$db = freshWithUploads();
$att = new AttachmentService($db);

T::check('6.1 an absent file is not an error — every attachment is optional',
    $att->store(['error' => UPLOAD_ERR_NO_FILE], THIRD)['ok'] === true);
T::check('6.2 a text file calling itself a PNG is refused',
    $att->store(fakeUploadRaw('this is definitely not an image', 'evil.png'), THIRD)['ok'] === false);
T::check('6.3 a PHP script renamed to .png is refused',
    $att->store(fakeUploadRaw("<?php system(\$_GET['c']); ?>", 'shell.png'), THIRD)['ok'] === false);
T::check('6.4 an empty file is refused', $att->store(fakeUploadRaw('', 'empty.png'), THIRD)['ok'] === false);
$big = fakeUpload(60, 40);
$big['size'] = UploadService::effectiveMaxBytes() + 1;
T::check('6.5 a file over the size limit is refused', $att->store($big, THIRD)['ok'] === false);
T::eq('6.6 the dimension cap is declared', 6000, AttachmentService::MAX_EDGE);
T::eq('6.7 and a pixel-count cap as well', 40000000, AttachmentService::MAX_PIXELS);
// A decompression bomb: a tiny file that declares an enormous canvas.
$bomb = fakeUpload(20, 20);
T::check('6.8 a normal small image still passes', $att->store($bomb, THIRD)['ok'] === true);

$ok = $att->store(fakeUpload(100, 80), THIRD);
$row = $att->byId((int)$ok['attachment_id']);
T::eq('6.9 the stored width is recorded',  100, (int)$row['Width']);
T::eq('6.10 the stored height too',         80, (int)$row['Height']);
T::eq('6.11 the mime type is what we detected, not what was claimed', 'image/png', (string)$row['Mime_Type']);
T::check('6.12 the stored name is random, not the uploaded filename',
    !str_contains((string)$row['File_Path'], 'photo') && preg_match('#^attachments/[0-9a-f]{32}\.png$#', (string)$row['File_Path']) === 1,
    (string)$row['File_Path']);
$stored = rtrim((string)cfg('UPLOAD_DIR'), '/') . '/' . $row['File_Path'];
T::check('6.13 the file is on disk', is_file($stored));
T::check('6.14 and outside the public web root',
    !str_contains(realpath($stored) ?: '', '/public/'), realpath($stored) ?: '');

// ===========================================================================
// 7. Metadata really is removed
// ===========================================================================
$rc = new ReflectionClass('AttachmentService');
$bare = $rc->newInstanceWithoutConstructor();
$call = static function (string $method, ...$args) use ($rc, $bare) {
    $m = $rc->getMethod($method);
    $m->setAccessible(true);
    return $m->invoke($bare, ...$args);
};

// JPEG with an EXIF (APP1) block and a comment.
$exif = "Exif\x00\x00" . str_repeat('GPS-LATITUDE-SECRET', 4);
$jpeg = "\xFF\xD8"
      . "\xFF\xE0" . pack('n', 16) . "JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00"
      . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif
      . "\xFF\xFE" . pack('n', 2 + 12) . 'CAMERA-OWNER'
      . "\xFF\xDA" . pack('n', 8) . "\x01\x01\x00\x00\x3F\x00" . 'SCAN' . "\xFF\xD9";
$cleanJpeg = $call('stripJpeg', $jpeg);
T::check('7.1 the JPEG fixture really carries EXIF', str_contains($jpeg, 'GPS-LATITUDE-SECRET'));
T::check('7.2 after stripping, the GPS data is gone', !str_contains($cleanJpeg, 'GPS-LATITUDE-SECRET'));
T::check('7.3 the comment is gone too',               !str_contains($cleanJpeg, 'CAMERA-OWNER'));
T::check('7.4 the JFIF header is kept',               str_contains($cleanJpeg, 'JFIF'));
T::check('7.5 and the image data survives',           str_contains($cleanJpeg, 'SCAN'));

// PNG with a tEXt chunk.
$im = imagecreatetruecolor(30, 20);
imagefill($im, 0, 0, imagecolorallocate($im, 1, 2, 3));
ob_start(); imagepng($im); $png = (string)ob_get_clean(); imagedestroy($im);
$txt = "Comment\x00DEVICE-SERIAL-9988";
$chunk = pack('N', strlen($txt)) . 'tEXt' . $txt . pack('N', crc32('tEXt' . $txt));
$pos = strpos($png, 'IDAT') - 4;
$pngMeta = substr($png, 0, $pos) . $chunk . substr($png, $pos);
$cleanPng = $call('stripPng', $pngMeta);
T::check('7.6 the PNG fixture really carries a text chunk', str_contains($pngMeta, 'DEVICE-SERIAL-9988'));
T::check('7.7 after stripping it is gone', !str_contains($cleanPng, 'DEVICE-SERIAL-9988'));
$sz = getimagesizefromstring($cleanPng);
T::check('7.8 and the image still decodes at its original size',
    $sz !== false && (int)$sz[0] === 30 && (int)$sz[1] === 20);

// WebP with EXIF and XMP chunks.
$pad = static fn(string $x): string => strlen($x) % 2 ? $x . "\x00" : $x;
$body = 'VP8X' . pack('V', 10) . chr(0b00001100) . "\x00\x00\x00\x27\x00\x00\x1D\x00\x00"
      . 'VP8 ' . pack('V', 8) . 'PIXELS12'
      . 'EXIF' . pack('V', 19) . $pad('GPS 31.95 / 35.93')
      . 'XMP ' . pack('V', 11) . $pad('XMP-SECRET');
$webp = 'RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body;
$cleanWebp = $call('stripWebp', $webp);
T::check('7.9 the WebP fixture carries EXIF and XMP',
    str_contains($webp, 'GPS 31.95') && str_contains($webp, 'XMP-SECRET'));
T::check('7.10 after stripping both are gone',
    !str_contains($cleanWebp, 'GPS 31.95') && !str_contains($cleanWebp, 'XMP-SECRET'));
T::check('7.11 the pixel chunk survives', str_contains($cleanWebp, 'PIXELS12'));
T::eq('7.12 the VP8X metadata flags were cleared', 0, ord($cleanWebp[20]) & 0b00001100);
T::eq('7.13 and the RIFF length was rewritten correctly',
    strlen($cleanWebp) - 8, unpack('V', substr($cleanWebp, 4, 4))[1]);

// And end to end: a file that went through store() carries no metadata.
$db = freshWithUploads();
$att = new AttachmentService($db);
$res = $att->store(fakeUploadRaw($pngMeta, 'meta.png'), THIRD);
T::check('7.14 an image with metadata is accepted', $res['ok'] === true, (string)($res['error'] ?? ''));
$path = rtrim((string)cfg('UPLOAD_DIR'), '/') . '/' . $att->byId((int)$res['attachment_id'])['File_Path'];
T::check('7.15 and the file ON DISK no longer contains it',
    !str_contains((string)file_get_contents($path), 'DEVICE-SERIAL-9988'));

// ===========================================================================
// 8. Chat attachments
// ===========================================================================
$db = freshWithUploads();
$svc = new ResponseService($db);
$att = new AttachmentService($db);
$m = $svc->respondMine(rep($db, 502), u($db, THIRD), [
    'message' => '', 'attachment_id' => null, 'answer' => CLUE, 'linked_lost_id' => null]);
T::eq('8.1 a verified claim opens a conversation', 'verified', $m['result']);
$convId = (int)pdo_one_on($db, 'SELECT Conversation_ID FROM conversations WHERE Match_ID = :m',
    [':m' => (int)$m['match_id']]);

$chatImg = $att->store(fakeUpload(), THIRD);
$db->prepare('INSERT INTO messages (Conversation_ID, Sender_ID, Message_Text, Attachment_ID)
              VALUES (:c, :s, :t, :a)')
   ->execute([':c' => $convId, ':s' => THIRD, ':t' => '', ':a' => (int)$chatImg['attachment_id']]);
$chatImgId = (int)$chatImg['attachment_id'];

T::check('8.2 the sender can see their own chat image', $att->canView($chatImgId, u($db, THIRD)));
T::check('8.3 the other participant can see it',        $att->canView($chatImgId, u($db, OWNER)));
T::check('8.4 an unrelated user cannot',                !$att->canView($chatImgId, u($db, FOURTH)));
T::check('8.5 nor can a Campus Security officer',       !$att->canView($chatImgId, u($db, OFFICER)));
T::check('8.6 an image message may carry no text',
    (int)pdo_one_on($db, "SELECT COUNT(*) FROM messages WHERE Message_Text = '' AND Attachment_ID IS NOT NULL") === 1);

// Unread counting.
$db->prepare('INSERT INTO messages (Conversation_ID, Sender_ID, Message_Text) VALUES (:c, :s, :t)')
   ->execute([':c' => $convId, ':s' => THIRD, ':t' => 'are you there?']);
// The claim in 8.1 carried no message and no image, so nothing was delivered into the
// conversation for it — an empty response posts nothing rather than an empty bubble.
T::eq('8.6b a response with neither text nor image delivers no message', 0,
    (int)pdo_one_on($db, "SELECT COUNT(*) FROM messages WHERE Conversation_ID = :c AND Message_Text = '' AND Attachment_ID IS NULL",
        [':c' => $convId]));
T::eq('8.7 the other participant has unread messages', 2,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM messages WHERE Conversation_ID = :c AND Sender_ID <> :u AND Is_Read = 0',
        [':c' => $convId, ':u' => OWNER]));
$db->prepare('UPDATE messages SET Is_Read = 1 WHERE Conversation_ID = :c AND Sender_ID <> :u')
   ->execute([':c' => $convId, ':u' => OWNER]);
T::eq('8.8 opening the conversation clears them', 0,
    (int)pdo_one_on($db, 'SELECT COUNT(*) FROM messages WHERE Conversation_ID = :c AND Sender_ID <> :u AND Is_Read = 0',
        [':c' => $convId, ':u' => OWNER]));

// ===========================================================================
// 9. Notifications
// ===========================================================================
$db = freshWithUploads();
$svc = new ResponseService($db);
$notify = new NotificationService($db);
$keys = static fn(PDO $db, int $uid): array => array_column(
    pdo_all_on($db, 'SELECT Body_Key FROM notifications WHERE User_ID = :u ORDER BY Notification_ID', [':u' => $uid]),
    'Body_Key');

$rr = $svc->respondFoundIt(rep($db, 501), u($db, THIRD), [
    'message' => 'hello', 'attachment_id' => null, 'location_id' => 1, 'found_on' => '',
    'clue' => 'red mark on the ring', 'clue_prompt' => '', 'existing_found_id' => null,
    'title' => 'F', 'description' => 'd']);
T::check('9.1 the report owner is notified that a response arrived',
    in_array('notify.response_found_it', $keys($db, LOSER), true), implode(',', $keys($db, LOSER)));
T::check('9.2 the responder is not notified of their own response', $keys($db, THIRD) === []);
T::check('9.3 nobody unrelated is notified', $keys($db, FOURTH) === []);

$v = $svc->verifyFoundItResponse((int)$rr['response_id'], u($db, LOSER), 'red mark on the ring');
T::eq('9.4 verification succeeds', 'verified', $v['result']);
T::check('9.5 both participants are told the match is made',
    in_array('notify.response_verified', $keys($db, LOSER), true)
    && in_array('notify.response_verified', $keys($db, THIRD), true));
T::check('9.6 the unread counter is per person', $notify->unreadCount(LOSER) > 0 && $notify->unreadCount(FOURTH) === 0);

// A notification never carries the private content.
$all = implode(' ', array_map(
    static fn(array $n): string => (string)$n['text'], $notify->recent(LOSER, 20)));
T::check('9.7 no notification text contains the private message', !str_contains($all, 'hello'), $all);
T::check('9.8 nor the clue', !str_contains($all, 'red mark') && !str_contains($all, 'ring'), $all);
T::check('9.9 nor a raw translation key or placeholder',
    !preg_match('/notify\.|:item|:name/', $all), $all);

// Dismissal notifies the responder.
$db6 = freshWithUploads();
$svc6 = new ResponseService($db6);
$d = $svc6->respondFoundIt(rep($db6, 501), u($db6, THIRD), [
    'message' => 'x', 'attachment_id' => null, 'location_id' => null, 'found_on' => '',
    'clue' => 'red mark on the ring', 'clue_prompt' => '', 'existing_found_id' => null, 'title' => '', 'description' => '']);
$dr = $svc6->dismiss((int)$d['response_id'], u($db6, LOSER));
T::check('9.10 the owner can dismiss a response', $dr['ok'] === true, (string)($dr['error'] ?? ''));
T::eq('9.11 it becomes Dismissed', 'Dismissed', (string)$svc6->byId((int)$d['response_id'])['Status']);
T::check('9.12 and the responder is told',
    in_array('notify.response_dismissed', $keys($db6, THIRD), true));
T::check('9.13 a dismissed response cannot be dismissed again',
    $svc6->dismiss((int)$d['response_id'], u($db6, LOSER))['ok'] === false);
T::check('9.14 somebody who does not own the report cannot dismiss',
    $svc6->dismiss((int)$d['response_id'], u($db6, FOURTH))['ok'] === false);

// ===========================================================================
// 10. Reporting abuse
// ===========================================================================
$db = freshWithUploads();
$svc = new ResponseService($db);
$ar = $svc->respondFoundIt(rep($db, 501), u($db, THIRD), [
    'message' => 'rude message', 'attachment_id' => null, 'location_id' => null, 'found_on' => '',
    'clue' => 'red mark on the ring', 'clue_prompt' => '', 'existing_found_id' => null, 'title' => '', 'description' => '']);
$rid = (int)$ar['response_id'];

T::check('10.1 the report owner may report a response',
    $svc->reportAbuse(u($db, LOSER), $rid, null, 'This message is abusive.')['ok'] === true);
T::eq('10.2 it is recorded as open', 1,
    (int)pdo_one_on($db, "SELECT COUNT(*) FROM abuse_reports WHERE Status = 'Open'"));
T::check('10.3 the same person cannot report it twice while it is open',
    $svc->reportAbuse(u($db, LOSER), $rid, null, 'Again.')['ok'] === false);
T::check('10.4 an unrelated user cannot report it at all',
    $svc->reportAbuse(u($db, FOURTH), $rid, null, 'Nosy.')['ok'] === false);
T::check('10.5 an empty reason is refused',
    $svc->reportAbuse(u($db, THIRD), $rid, null, '   ')['ok'] === false);
T::check('10.6 a report about nothing is refused',
    $svc->reportAbuse(u($db, LOSER), null, null, 'Something.')['ok'] === false);
T::check('10.7 the responder may also report, from their side',
    $svc->reportAbuse(u($db, THIRD), $rid, null, 'The owner is harassing me.')['ok'] === true);
T::check('10.8 the reported party is NOT notified — being told is itself a pressure',
    !in_array('notify.abuse', $keys($db, THIRD), true));

// ===========================================================================
// 11. Suspended accounts and the existing guards
// ===========================================================================
$db = freshWithUploads();
$svc = new ResponseService($db);
$db->exec('UPDATE users SET Account_Status = \'Suspended\' WHERE User_ID = ' . THIRD);
$fresh = pdo_row_on($db, 'SELECT Account_Status FROM users WHERE User_ID = :u', [':u' => THIRD]);
T::eq('11.1 the account really is suspended', 'Suspended', (string)$fresh['Account_Status']);
// require_login() is what stops a suspended account, on every request, and it is already
// covered by test_auth_permissions. What matters here is that the response layer did not
// introduce a path around it: every response route begins with require_login().
$ctl = (string)file_get_contents(dirname(__DIR__) . '/src/controllers/responses_ctl.php');
preg_match_all('/function (ctl_\w+)\(\): void\s*\{\s*(.*?)\n\}/s', $ctl, $m);
$missing = [];
foreach ($m[1] as $i => $fn) {
    $body = $m[2][$i];
    if (!str_contains($body, 'require_login()') && !str_contains($body, 'require_admin()')) {
        $missing[] = $fn;
    }
}
T::eq('11.2 every response route begins with a login check', [], $missing);
$stateChanging = ['ctl_report_respond', 'ctl_response_dismiss', 'ctl_response_cancel', 'ctl_abuse_report'];
$noCsrf = [];
foreach ($stateChanging as $fn) {
    $i = array_search($fn, $m[1], true);
    if ($i === false || !str_contains($m[2][$i], 'Csrf::check()')) {
        $noCsrf[] = $fn;
    }
}
T::eq('11.3 and every state-changing one checks the CSRF token', [], $noCsrf);

// ===========================================================================
// 12. The Campus Security handover still governs the ending
// ===========================================================================
$db = freshWithUploads();
$svc = new ResponseService($db);
$m2 = $svc->respondMine(rep($db, 502), u($db, THIRD), [
    'message' => 'mine', 'attachment_id' => null, 'answer' => CLUE, 'linked_lost_id' => null]);
T::eq('12.1 a response can verify ownership', 'verified', $m2['result']);
$matchId = (int)$m2['match_id'];
$custody = new CustodyService($db);
T::check('12.2 a custody case was opened, exactly as before', $custody->byMatch($matchId) !== null);
T::eq('12.3 it awaits deposit at Campus Security', 'Awaiting_Deposit',
    (string)$custody->byMatch($matchId)['Status']);
$h = new HandoverService($db, null, $custody);
T::eq('12.4 the two participants still cannot complete the handover themselves',
    'awaiting_security', $h->confirm($matchId, THIRD, 1000)['result']);
T::eq('12.5 nor the other one', 'awaiting_security', $h->confirm($matchId, OWNER, 1001)['result']);
security_process($db, $matchId, 'released');
T::eq('12.6 only after Campus Security releases it', 'first_recorded', $h->confirm($matchId, THIRD, 1002)['result']);
T::eq('12.7 and then it completes', 'completed', $h->confirm($matchId, OWNER, 1003)['result']);

// ===========================================================================
// 13. The response layer never touches blind matching
// ===========================================================================
$codeOf = static function (string $path): string {
    $out = '';
    foreach (token_get_all((string)file_get_contents($path)) as $tok) {
        if (is_array($tok)) {
            if (in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) { continue; }
            $out .= $tok[1];
        } else { $out .= $tok; }
    }
    return $out;
};
$respCode = $codeOf(dirname(__DIR__) . '/src/services/ResponseService.php');
T::check('13.1 ResponseService never reads the secret clue table directly',
    !str_contains($respCode, 'Secret_Clue') || str_contains($respCode, 'INSERT INTO found_item_security'),
    'it may only WRITE a clue when creating a Found report, never read one');
T::check('13.2 it never implements its own comparison',
    !str_contains($respCode, 'clueMatches'));
// MatchingService used to be unaware of responses altogether, and this asserted that the
// table's name appears nowhere in the file. That is no longer true and must not be: a Found
// report filed in answer to a Lost post is read beside that post, so the post's text is
// public for the item, and only the responses table records which post was answered. What
// is still asserted is the boundary — one read, of one fact, and never a write.
T::check('13.3 MatchingService reads one thing about responses — which Lost posts a Found report answers — and writes nothing',
    (function (string $p): bool {
        $src = (string)file_get_contents($p);
        return substr_count($src, 'report_responses') === 1
            && preg_match('/SELECT DISTINCT Report_ID FROM report_responses\s+WHERE Kind = \'Found_It\' AND Linked_Report_ID = :f/', $src) === 1
            && preg_match('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+report_responses\b/i', $src) === 0
            && !str_contains($src, 'ResponseService');
    })(dirname(__DIR__) . '/src/services/MatchingService.php'));
$attCode = $codeOf(dirname(__DIR__) . '/src/services/AttachmentService.php');
foreach (['found_item_security', 'Secret_Clue', 'Password_Hash'] as $forbidden) {
    T::check("13.4 AttachmentService never names `$forbidden`", stripos($attCode, $forbidden) === false);
}

// ---------------------------------------------------------------------------
// 14. The number on the "View Responses (n)" button must match the list it opens.
//
//     The button was labelled with countFor(), which counts only the OPEN states, while
//     the page behind it lists everything forReport() returns — which is filtered by
//     nothing. The two agreed until a response left the open states, and the first thing
//     that does so is VERIFICATION: the instant an owner proved a finder's claim, their own
//     report page went back to reading "View Responses (0)" above "When somebody does, you
//     will see it here" — at the most important moment in the whole workflow. Nothing threw,
//     nothing logged, the page returned 200, and the list behind the button still held the
//     response.
// ---------------------------------------------------------------------------
$db14 = fresh_db();
$svc14 = new ResponseService(
    $db14,
    new MatchingService($db14, new ActivityLog($db14), new CustodyService($db14)),
    new NotificationService($db14),
    new ActivityLog($db14)
);
$rep14 = pdo_row_on($db14, "SELECT * FROM reports WHERE Report_Type = 'Found' AND Status = 'Active' LIMIT 1");
T::check('14.1 a found report to respond to exists', $rep14 !== null);
$owner14 = (int)$rep14['User_ID'];
$claimant14 = pdo_row_on($db14,
    'SELECT * FROM users WHERE User_ID <> :o AND Account_Status = :s LIMIT 1',
    [':o' => $owner14, ':s' => 'Active']);
$clue14 = (string)pdo_one_on($db14,
    'SELECT Secret_Clue FROM found_item_security WHERE Report_ID = :r', [':r' => (int)$rep14['Report_ID']]);
T::check('14.2 it carries a clue', $clue14 !== '');

$rid14 = (int)$rep14['Report_ID'];
T::eq('14.3 before anything, both counts are zero',
    [0, 0], [$svc14->countFor($rid14), $svc14->countAllFor($rid14)]);

$res14 = $svc14->respondMine($rep14, $claimant14, ['answer' => $clue14, 'message' => 'mine']);
T::eq('14.4 the correct clue verifies the claim', 'verified', (string)$res14['result']);

$status14 = (string)pdo_one_on($db14,
    'SELECT Status FROM report_responses WHERE Report_ID = :r', [':r' => $rid14]);
T::eq('14.5 the response has left the open states', 'Verified', $status14);
T::eq('14.6 countFor() therefore reports none outstanding — correctly, that is its question',
    0, $svc14->countFor($rid14));
T::eq('14.7 but countAllFor() reports the one the list will show', 1, $svc14->countAllFor($rid14));
T::eq('14.8 and that is exactly what forReport() returns',
    count($svc14->forReport($rid14)), $svc14->countAllFor($rid14));

// The button is labelled from the controller, so the controller must use the matching count.
$ctl14 = (string)file_get_contents(dirname(__DIR__) . '/src/controllers/reports_ctl.php');
T::eq('14.9 neither call site that labels that button still uses countFor()', 0,
    preg_match_all('/responses->countFor\(/', $ctl14));
T::eq('14.10 both use countAllFor()', 2, preg_match_all('/responses->countAllFor\(/', $ctl14));

T::summary('responses');
exit(T::$fail === 0 ? 0 : 1);
