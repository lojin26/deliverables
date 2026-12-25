<?php
/**
 * Uploaded images for responses and chat messages (FR-32, NFR-04, NFR-18).
 *
 * Separate from UploadService, which handles the photograph attached to a REPORT and has
 * its own lifecycle and its own authorisation rule. What is shared is the hard part —
 * validation, metadata removal, where the bytes live — and that lives in one place here
 * so a second copy cannot drift from the first.
 *
 * THE FIVE THINGS THIS FILE IS RESPONSIBLE FOR
 *
 *  1. **Believing the file, not the filename.** The claimed type is ignored entirely.
 *     The content is sniffed, then decoded; a file that does not decode as a raster image
 *     is refused whatever it is called.
 *  2. **Removing metadata.** A phone photograph carries GPS coordinates, a device serial
 *     and a timestamp. Someone posting "I found your wallet" should not be handing over
 *     their home address with it. Every accepted image has its metadata stripped before
 *     it is stored — see stripMetadata().
 *  3. **Bounding what a single upload can cost.** Bytes, pixel dimensions and total pixel
 *     count are all capped. The pixel-count cap is the one that matters: a 100 × 100 file
 *     of a few kilobytes can declare 30000 × 30000 and exhaust memory on decode.
 *  4. **Storing outside the web root under a random name.** The original filename is
 *     attacker-controlled and often personal; it is never used.
 *  5. **Authorising every single read.** There is no URL that serves an image without
 *     passing canView() first, and canView() asks the database who is allowed, every
 *     time. See the rule in that method.
 */
declare(strict_types=1);

final class AttachmentService
{
    /** The only three formats accepted, and the extension each is stored with. */
    private const ALLOWED = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Widest or tallest a stored image may be. Generous: a phone photo is ~4000 px. */
    public const MAX_EDGE = 6000;

    /** Total pixels. 40 MP passes any real camera and stops a decompression bomb. */
    public const MAX_PIXELS = 40000000;

    public function __construct(private PDO $db) {}

    // =====================================================================
    //  Storing
    // =====================================================================

    private function dir(): string
    {
        $d = rtrim((string)cfg('UPLOAD_DIR'), '/') . '/attachments';
        if (!is_dir($d)) {
            @mkdir($d, 0770, true);
        }
        return $d;
    }

    /**
     * Validate, clean and store one uploaded image.
     *
     * @param array $file one entry of $_FILES; an absent file is not an error, because
     *                    every attachment in this application is optional
     * @return array{ok:bool, error:?string, attachment_id:?int}
     */
    public function store(array $file, int $uploaderId): array
    {
        $none = ['ok' => true, 'error' => null, 'attachment_id' => null];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return $none;
        }
        $fail = static fn(string $msg): array => ['ok' => false, 'error' => $msg, 'attachment_id' => null];

        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            // Say which limit was hit. "Upload failed" sends a student to re-take a photo
            // that was never the problem.
            $max = UploadService::humanBytes(UploadService::effectiveMaxBytes());
            return $fail(match ((int)$file['error']) {
                UPLOAD_ERR_INI_SIZE   => t('upload.too_large_server', ['max' => $max]),
                UPLOAD_ERR_FORM_SIZE  => t('upload.too_large', ['max' => $max]),
                UPLOAD_ERR_PARTIAL    => t('upload.partial'),
                UPLOAD_ERR_NO_TMP_DIR => t('upload.no_tmp_dir'),
                UPLOAD_ERR_CANT_WRITE => t('upload.cant_write'),
                UPLOAD_ERR_EXTENSION  => t('upload.extension'),
                default               => t('upload.failed'),
            });
        }

        $max = UploadService::effectiveMaxBytes();
        if ((int)($file['size'] ?? 0) > $max) {
            return $fail(t('upload.too_large', ['max' => UploadService::humanBytes($max)]));
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || (!is_uploaded_file($tmp) && !is_file($tmp))) {
            return $fail(t('upload.invalid'));
        }

        // --- what is it really? ------------------------------------------------
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        if (!isset(self::ALLOWED[$mime])) {
            return $fail(t('upload.wrong_type'));
        }
        $size = @getimagesize($tmp);
        if ($size === false) {
            return $fail(t('upload.not_an_image'));
        }
        [$w, $h] = [(int)$size[0], (int)$size[1]];
        if ($w < 1 || $h < 1) {
            return $fail(t('upload.not_an_image'));
        }
        if ($w > self::MAX_EDGE || $h > self::MAX_EDGE) {
            return $fail(t('upload.too_big_dimensions', ['max' => self::MAX_EDGE]));
        }
        if ($w * $h > self::MAX_PIXELS) {
            // Checked separately from the edge limit: a long thin image can be inside
            // both edge limits and still be enormous.
            return $fail(t('upload.too_many_pixels'));
        }
        // getimagesize() reports the type from the content as well; if it disagrees with
        // finfo the file is lying to one of them, which is reason enough to refuse it.
        $byContent = match ((int)($size[2] ?? 0)) {
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_PNG  => 'image/png',
            IMAGETYPE_WEBP => 'image/webp',
            default        => '',
        };
        if ($byContent !== $mime) {
            return $fail(t('upload.wrong_type'));
        }

        $raw = @file_get_contents($tmp);
        if ($raw === false || $raw === '') {
            return $fail(t('upload.invalid'));
        }

        // --- clean it ----------------------------------------------------------
        $clean = $this->sanitise($raw, $mime);
        if ($clean === null) {
            return $fail(t('upload.not_an_image'));
        }
        // Whatever we are about to store must still be the image we validated.
        $check = @getimagesizefromstring($clean);
        if ($check === false || (int)$check[0] !== $w || (int)$check[1] !== $h) {
            return $fail(t('upload.not_an_image'));
        }

        // --- store it ----------------------------------------------------------
        $name = bin2hex(random_bytes(16)) . '.' . self::ALLOWED[$mime];
        $dest = $this->dir() . '/' . $name;
        if (@file_put_contents($dest, $clean) === false) {
            return $fail(t('upload.save_failed'));
        }
        @chmod($dest, 0640);

        $this->db->prepare(
            'INSERT INTO attachments (Uploader_ID, File_Path, Mime_Type, Byte_Size, Width, Height)
             VALUES (:u, :p, :m, :b, :w, :h)'
        )->execute([
            ':u' => $uploaderId, ':p' => 'attachments/' . $name, ':m' => $mime,
            ':b' => strlen($clean), ':w' => $w, ':h' => $h,
        ]);
        return ['ok' => true, 'error' => null, 'attachment_id' => (int)$this->db->lastInsertId()];
    }

    /**
     * Remove an upload that nothing ended up using: its row and its file.
     *
     * An image is stored before the response it belongs to is accepted, so that a bad
     * image stops the whole submission. When the response is then refused — a blank answer,
     * a clue that only repeats the listing — the photograph used to stay behind for good,
     * still retrievable by its uploader and by an administrator, attached to nothing.
     *
     * Deliberately narrow: only the uploader's own image, and only while no response and no
     * message points at it. Anything in use is left exactly as it is.
     *
     * @return bool true when the upload was removed
     */
    public function discardUnused(?int $attachmentId, int $uploaderId): bool
    {
        if ($attachmentId === null) {
            return false;
        }
        $att = $this->byId($attachmentId);
        if ($att === null || (int)$att['Uploader_ID'] !== $uploaderId) {
            return false;
        }
        if ($this->inUse($attachmentId)) {
            return false;
        }
        $this->db->prepare('DELETE FROM attachments WHERE Attachment_ID = :a')->execute([':a' => $attachmentId]);
        // The stored path is built by store() from random bytes; it is still checked to be
        // inside the upload directory before anything is removed.
        $base = realpath(rtrim((string)cfg('UPLOAD_DIR'), '/'));
        $path = realpath(rtrim((string)cfg('UPLOAD_DIR'), '/') . '/' . $att['File_Path']);
        if ($base !== false && $path !== false && str_starts_with($path, $base . '/') && is_file($path)) {
            @unlink($path);
        }
        return true;
    }

    /** Is the image the photograph of a response or of a chat message? */
    private function inUse(int $attachmentId): bool
    {
        $s = $this->db->prepare(
            'SELECT (SELECT COUNT(*) FROM report_responses WHERE Attachment_ID = :a1)
                  + (SELECT COUNT(*) FROM messages WHERE Attachment_ID = :a2)'
        );
        $s->execute([':a1' => $attachmentId, ':a2' => $attachmentId]);
        return (int)$s->fetchColumn() > 0;
    }

    // =====================================================================
    //  Cleaning
    // =====================================================================

    /**
     * Return the bytes to store: re-encoded where this PHP build can, metadata-stripped
     * in every case.
     *
     * WHY BOTH, AND WHY THE FALLBACK IS NOT A SHORTCUT.
     *
     * Re-encoding is the stronger of the two: it rebuilds the file from decoded pixels,
     * so anything that was not pixels — metadata, trailing data, a second file glued on
     * the end — simply does not survive. It needs GD compiled with support for the
     * format, and **the PHP binary shipped in this project's tools/ directory has GD
     * with PNG only**: `gd_info()` reports JPEG Support = false and WebP Support = false.
     * A normal distribution PHP has all three, and this method uses re-encoding the
     * moment the functions are there, with no configuration.
     *
     * So for JPEG and WebP on this build the fallback runs instead: the container is
     * rewritten with the metadata segments removed. That is a real removal — the bytes
     * are gone from the stored file, which tests/test_responses.php asserts by reading
     * the stored file back and looking for the EXIF marker — but it leaves the pixel
     * data untouched rather than rebuilding it.
     */
    private function sanitise(string $raw, string $mime): ?string
    {
        $reencoded = $this->reencode($raw, $mime);
        if ($reencoded !== null) {
            return $reencoded;
        }
        return $this->stripMetadata($raw, $mime);
    }

    /** Rebuild the file from decoded pixels, when this build can. Null when it cannot. */
    private function reencode(string $raw, string $mime): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $encoder = match ($mime) {
            'image/jpeg' => 'imagejpeg',
            'image/png'  => 'imagepng',
            'image/webp' => 'imagewebp',
            default      => '',
        };
        if ($encoder === '' || !function_exists($encoder)) {
            return null;                       // this build cannot write that format
        }
        $im = @imagecreatefromstring($raw);
        if ($im === false) {
            return null;
        }
        // Keep transparency for the formats that have it; a wallet photographed against
        // a transparent background is not a real case, but a screenshot is.
        if ($mime !== 'image/jpeg') {
            @imagealphablending($im, false);
            @imagesavealpha($im, true);
        }
        ob_start();
        $ok = match ($mime) {
            'image/jpeg' => @imagejpeg($im, null, 90),
            'image/png'  => @imagepng($im, null, 6),
            'image/webp' => @imagewebp($im, null, 90),
            default      => false,
        };
        $out = (string)ob_get_clean();
        @imagedestroy($im);
        return ($ok && $out !== '') ? $out : null;
    }

    /** Rewrite the container without its metadata. */
    private function stripMetadata(string $raw, string $mime): ?string
    {
        return match ($mime) {
            'image/jpeg' => $this->stripJpeg($raw),
            'image/png'  => $this->stripPng($raw),
            'image/webp' => $this->stripWebp($raw),
            default      => null,
        };
    }

    /**
     * JPEG: copy every segment except APP1…APP15 and COM.
     *
     * APP1 is where EXIF lives (GPS, camera serial, the time the shutter fired) and where
     * XMP lives. APP0 is kept: it is the JFIF header, carries no personal data, and some
     * decoders expect it. Once SOS is reached the rest is entropy-coded scan data and is
     * copied verbatim to the end.
     */
    private function stripJpeg(string $raw): ?string
    {
        $len = strlen($raw);
        if ($len < 4 || substr($raw, 0, 2) !== "\xFF\xD8") {
            return null;
        }
        $out = "\xFF\xD8";
        $i = 2;
        while ($i + 3 < $len) {
            if ($raw[$i] !== "\xFF") {
                return null;                    // not where a marker should be
            }
            $marker = ord($raw[$i + 1]);
            if ($marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                $out .= substr($raw, $i, 2);    // standalone marker, no length
                $i += 2;
                continue;
            }
            if ($marker === 0xDA) {             // start of scan: the rest is image data
                $out .= substr($raw, $i);
                return $out;
            }
            $segLen = (ord($raw[$i + 2]) << 8) | ord($raw[$i + 3]);
            if ($segLen < 2 || $i + 2 + $segLen > $len) {
                return null;                    // malformed
            }
            $drop = ($marker >= 0xE1 && $marker <= 0xEF) || $marker === 0xFE;
            if (!$drop) {
                $out .= substr($raw, $i, 2 + $segLen);
            }
            $i += 2 + $segLen;
        }
        return $out;
    }

    /**
     * PNG: copy every chunk except the ones that carry text or metadata.
     *
     * Each chunk is length(4) · type(4) · data · CRC(4), so dropping one needs no
     * recomputation of anything: the remaining chunks keep their own CRCs.
     */
    private function stripPng(string $raw): ?string
    {
        $sig = "\x89PNG\r\n\x1a\n";
        if (!str_starts_with($raw, $sig)) {
            return null;
        }
        $drop = ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME', 'iCCP', 'dSIG'];
        $out = $sig;
        $i = 8;
        $len = strlen($raw);
        while ($i + 8 <= $len) {
            $chunkLen = unpack('N', substr($raw, $i, 4))[1];
            $type = substr($raw, $i + 4, 4);
            $total = 12 + $chunkLen;            // length + type + data + CRC
            if ($chunkLen < 0 || $i + $total > $len) {
                return null;
            }
            if (!in_array($type, $drop, true)) {
                $out .= substr($raw, $i, $total);
            }
            $i += $total;
            if ($type === 'IEND') {
                break;
            }
        }
        return $out;
    }

    /**
     * WebP: drop the EXIF and XMP chunks from the RIFF container, clear the flags in
     * VP8X that say they are present, and rewrite the RIFF length.
     */
    private function stripWebp(string $raw): ?string
    {
        if (strlen($raw) < 12 || substr($raw, 0, 4) !== 'RIFF' || substr($raw, 8, 4) !== 'WEBP') {
            return null;
        }
        $body = '';
        $i = 12;
        $len = strlen($raw);
        while ($i + 8 <= $len) {
            $fourcc = substr($raw, $i, 4);
            $size = unpack('V', substr($raw, $i + 4, 4))[1];
            $padded = $size + ($size % 2);      // chunks are padded to an even length
            if ($i + 8 + $padded > $len) {
                break;
            }
            $chunk = substr($raw, $i, 8 + $padded);
            if ($fourcc === 'VP8X' && $size >= 4) {
                // Byte 0 of VP8X is the flag byte: bit 3 = EXIF, bit 2 = XMP. Clearing
                // them keeps the container honest once the chunks are gone.
                $flags = ord($chunk[8]);
                $chunk[8] = chr($flags & ~0b00001100);
            }
            if ($fourcc !== 'EXIF' && $fourcc !== 'XMP ') {
                $body .= $chunk;
            }
            $i += 8 + $padded;
        }
        return 'RIFF' . pack('V', 4 + strlen($body)) . 'WEBP' . $body;
    }

    // =====================================================================
    //  Reading — authorisation
    // =====================================================================

    public function byId(int $attachmentId): ?array
    {
        $s = $this->db->prepare('SELECT * FROM attachments WHERE Attachment_ID = :a');
        $s->execute([':a' => $attachmentId]);
        return $s->fetch() ?: null;
    }

    /**
     * May this user see this image?
     *
     * The rule, in the order it is checked:
     *
     *  - Nobody who is not signed in. There is no public image anywhere in this feature.
     *  - The person who uploaded it. It is theirs.
     *  - An administrator, who already reviews disputes and abuse reports.
     *  - **A participant of a verified conversation**, if the image is a chat message in
     *    that conversation. Both sides have already proved who they are.
     *  - **The owner of the report a response is attached to — but only once that
     *    response is Verified.** This is the rule the whole privacy design turns on. A
     *    finder's photograph is evidence they hold the item; showing it to the person
     *    claiming to have lost it BEFORE they have proved ownership would hand them the
     *    answer to the very question they are about to be asked. Until verification the
     *    owner gets a written summary and nothing else.
     *  - Nobody else, including anyone who simply knows the id.
     */
    public function canView(int $attachmentId, ?array $viewer): bool
    {
        if ($viewer === null) {
            return false;
        }
        $att = $this->byId($attachmentId);
        if ($att === null) {
            return false;
        }
        $uid = (int)$viewer['User_ID'];
        if ((int)$att['Uploader_ID'] === $uid) {
            return true;
        }
        if (($viewer['Role'] ?? '') === 'Admin') {
            return true;
        }

        // Attached to a message in a conversation this person is part of?
        $s = $this->db->prepare(
            "SELECT 1
               FROM messages m
               JOIN conversations c ON c.Conversation_ID = m.Conversation_ID
               JOIN matches_ mt     ON mt.Match_ID = c.Match_ID
               JOIN reports r       ON r.Report_ID = mt.Found_Report_ID
              WHERE m.Attachment_ID = :a
                AND mt.Status = 'Verified'
                AND (mt.Claimant_ID = :u1 OR r.User_ID = :u2)
              LIMIT 1"
        );
        $s->execute([':a' => $attachmentId, ':u1' => $uid, ':u2' => $uid]);
        if ($s->fetchColumn()) {
            return true;
        }

        // Attached to a response, and the viewer owns the report it answers — allowed
        // only after that response has been verified.
        $s = $this->db->prepare(
            "SELECT 1
               FROM report_responses rr
               JOIN reports r ON r.Report_ID = rr.Report_ID
              WHERE rr.Attachment_ID = :a
                AND rr.Status = 'Verified'
                AND r.User_ID = :u
              LIMIT 1"
        );
        $s->execute([':a' => $attachmentId, ':u' => $uid]);
        return (bool)$s->fetchColumn();
    }

    /**
     * The file to stream, or null when this user may not have it.
     *
     * @return array{path:string, mime:string, bytes:int}|null
     */
    public function resolveForView(int $attachmentId, ?array $viewer): ?array
    {
        if (!$this->canView($attachmentId, $viewer)) {
            return null;
        }
        $att = $this->byId($attachmentId);
        if ($att === null) {
            return null;
        }
        $path = rtrim((string)cfg('UPLOAD_DIR'), '/') . '/' . $att['File_Path'];
        // The stored path is built by this class from random bytes, never from user
        // input, but it is still checked to be inside the upload directory before any
        // file is opened: a path that escapes it is a bug worth failing loudly on.
        $realBase = realpath(rtrim((string)cfg('UPLOAD_DIR'), '/'));
        $realPath = realpath($path);
        if ($realBase === false || $realPath === false || !str_starts_with($realPath, $realBase)) {
            return null;
        }
        if (!is_file($realPath)) {
            return null;
        }
        return [
            'path'  => $realPath,
            'mime'  => (string)$att['Mime_Type'],
            'bytes' => (int)$att['Byte_Size'],
        ];
    }
}
