<?php
/**
 * Image upload + protected serving (FR-06, 4.5.6, NFR-04).
 * Files live OUTSIDE the web root; protected found-item images are streamed only
 * to a verified claimant (or the owner / an admin), never by direct URL.
 */
declare(strict_types=1);

final class UploadService
{
    private const ALLOWED = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private PDO $db) {}

    /**
     * The upload size the server can actually accept: the smaller of this application's
     * MAX_UPLOAD_BYTES and PHP's own upload_max_filesize / post_max_size. Advertising
     * 5 MB while php.ini caps uploads at 2 MB produced a misleading rejection for a
     * perfectly valid photo, so the interface quotes this value instead.
     */
    public static function effectiveMaxBytes(): int
    {
        $limits = [cfg_int('MAX_UPLOAD_BYTES', 5242880)];
        foreach (['upload_max_filesize', 'post_max_size'] as $k) {
            $v = self::iniBytes((string)ini_get($k));
            if ($v > 0) {
                $limits[] = $v;
            }
        }
        return max(1, min($limits));
    }

    /** Parse a php.ini shorthand size ("2M", "8M", "1G", "0" = unlimited) into bytes. */
    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '0' || $value === '-1') {
            return 0; // unlimited / unset
        }
        $unit = strtolower(substr($value, -1));
        $n = (int)$value;
        return match ($unit) {
            'g' => $n * 1024 * 1024 * 1024,
            'm' => $n * 1024 * 1024,
            'k' => $n * 1024,
            default => $n,
        };
    }

    /** A size for people, e.g. 2 MB. */
    public static function humanBytes(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return rtrim(rtrim(number_format($bytes / (1024 * 1024), 1, '.', ''), '0'), '.') . ' MB';
        }
        return max(1, (int)round($bytes / 1024)) . ' KB';
    }

    private function dir(): string
    {
        $d = (string)cfg('UPLOAD_DIR');
        if (!is_dir($d)) {
            @mkdir($d, 0770, true);
        }
        return $d;
    }

    /**
     * Validate and store an uploaded image for a report.
     * @param array $file a single entry of $_FILES
     * @return array{ok:bool, error:?string, image_id:?int}
     */
    public function store(array $file, int $reportId, bool $isProtected): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['ok' => true, 'error' => null, 'image_id' => null]; // image optional
        }
        // Report the real reason instead of a generic "Upload failed." — the usual cause is
        // PHP's own upload_max_filesize, which is 2 MB by default and therefore lower than
        // this application's MAX_UPLOAD_BYTES. See effectiveMaxBytes() and the README.
        if (($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            $reasons = [
                UPLOAD_ERR_INI_SIZE   => t('upload.too_large_server', ['max' => self::humanBytes(self::effectiveMaxBytes())]),
                UPLOAD_ERR_FORM_SIZE  => t('upload.too_large', ['max' => self::humanBytes(self::effectiveMaxBytes())]),
                UPLOAD_ERR_PARTIAL    => t('upload.partial'),
                UPLOAD_ERR_NO_TMP_DIR => t('upload.no_tmp_dir'),
                UPLOAD_ERR_CANT_WRITE => t('upload.cant_write'),
                UPLOAD_ERR_EXTENSION  => t('upload.extension'),
            ];
            return ['ok' => false, 'error' => $reasons[(int)$file['error']] ?? t('upload.failed'), 'image_id' => null];
        }
        $max = self::effectiveMaxBytes();
        if (($file['size'] ?? 0) > $max) {
            return ['ok' => false, 'error' => t('upload.too_large', ['max' => self::humanBytes($max)]), 'image_id' => null];
        }
        $tmp = $file['tmp_name'] ?? '';
        if (!is_uploaded_file($tmp) && !is_file($tmp)) {
            return ['ok' => false, 'error' => t('upload.invalid'), 'image_id' => null];
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp) ?: '';
        if (!isset(self::ALLOWED[$mime])) {
            return ['ok' => false, 'error' => t('upload.wrong_type'), 'image_id' => null];
        }
        // re-encode-safe check: must be a real raster image
        if (@getimagesize($tmp) === false) {
            return ['ok' => false, 'error' => t('upload.not_an_image'), 'image_id' => null];
        }

        $sub = $this->dir() . '/' . $reportId;
        if (!is_dir($sub)) {
            @mkdir($sub, 0770, true);
        }
        $name = bin2hex(random_bytes(16)) . '.' . self::ALLOWED[$mime];
        $dest = $sub . '/' . $name;
        $rel = $reportId . '/' . $name;
        if (!@move_uploaded_file($tmp, $dest) && !@rename($tmp, $dest)) {
            return ['ok' => false, 'error' => t('upload.save_failed'), 'image_id' => null];
        }

        $stmt = $this->db->prepare(
            'INSERT INTO report_images (Report_ID, File_Path, Is_Protected) VALUES (:r, :p, :x)'
        );
        $stmt->execute([':r' => $reportId, ':p' => $rel, ':x' => $isProtected ? 1 : 0]);
        return ['ok' => true, 'error' => null, 'image_id' => (int)$this->db->lastInsertId()];
    }

    /** Can $viewerId view image row $img? Protected images need owner/admin/verified-claimant. */
    public function canView(array $img, ?array $viewer): bool
    {
        if (!(int)$img['Is_Protected']) {
            return $viewer !== null; // public images: any authenticated user
        }
        if ($viewer === null) {
            return false;
        }
        if (($viewer['Role'] ?? '') === 'Admin') {
            return true;
        }
        $reportId = (int)$img['Report_ID'];
        $viewerId = (int)$viewer['User_ID'];
        // owner of the report
        $own = $this->db->prepare('SELECT 1 FROM reports WHERE Report_ID = :r AND User_ID = :u');
        $own->execute([':r' => $reportId, ':u' => $viewerId]);
        if ($own->fetchColumn()) {
            return true;
        }
        // a verified claimant of this found report
        $cl = $this->db->prepare(
            'SELECT 1 FROM matches_ WHERE Found_Report_ID = :r AND Claimant_ID = :u AND Status = \'Verified\''
        );
        $cl->execute([':r' => $reportId, ':u' => $viewerId]);
        return (bool)$cl->fetchColumn();
    }

    /** @return array{path:string, mime:string}|null */
    public function resolveForView(int $imageId, ?array $viewer): ?array
    {
        $s = $this->db->prepare('SELECT * FROM report_images WHERE Image_ID = :id');
        $s->execute([':id' => $imageId]);
        $img = $s->fetch();
        if (!$img || !$this->canView($img, $viewer)) {
            return null;
        }
        $path = rtrim((string)cfg('UPLOAD_DIR'), '/') . '/' . $img['File_Path'];
        if (!is_file($path)) {
            return null;
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
        return ['path' => $path, 'mime' => $mime];
    }
}
