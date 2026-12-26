<?php
declare(strict_types=1);

namespace App\Support;

use mysqli;
use Psr\Http\Message\UploadedFileInterface;

/** Public information only. Store a bounded thumbnail with the profile so a
 * rollback or a backup never separates the logo from its publisher. */
final class PublisherProfile
{
    public static function read(mysqli $db, int $id): array
    {
        if (!SchemaInfo::hasTable($db, 'publisher_profiles')) {
            return [];
        }
        $stmt = $db->prepare('SELECT public_description, logo_png FROM publisher_profiles WHERE editore_id = ?');
        $stmt->execute([$id]);
        return $stmt->get_result()->fetch_assoc() ?? [];
    }

    /** null keeps the logo. An empty string explicitly removes it. */
    public static function thumbnail(?UploadedFileInterface $file, bool $remove): ?string
    {
        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return $remove ? '' : null;
        }
        if ($file->getError() !== UPLOAD_ERR_OK || !$file->getSize() || $file->getSize() > 5242880
            || !function_exists('imagecreatefromstring')) {
            throw new \InvalidArgumentException('logo');
        }
        $bytes = (string) $file->getStream();
        $info = @getimagesizefromstring($bytes);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || min($info[0], $info[1]) < 1 || $info[0] * $info[1] > 8000000) {
            throw new \InvalidArgumentException('logo');
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source) {
            throw new \InvalidArgumentException('logo');
        }
        $factor = min(1, 360 / $info[0], 200 / $info[1]);
        $w = max(1, (int) round($info[0] * $factor));
        $h = max(1, (int) round($info[1] * $factor));
        $thumb = imagecreatetruecolor($w, $h);
        imagealphablending($thumb, false);
        imagesavealpha($thumb, true);
        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        ob_start();
        try {
            if (!imagepng($thumb) || !ob_get_length()) {
                throw new \RuntimeException('logo');
            }
            return base64_encode((string) ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public static function save(mysqli $db, int $id, string $description, ?string $logo): void
    {
        if ($description === '' && $logo === null && self::read($db, $id) === []) {
            return;
        }
        $stmt = $db->prepare('INSERT INTO publisher_profiles (editore_id, public_description, logo_png)
            VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE public_description = VALUES(public_description),
            logo_png = COALESCE(VALUES(logo_png), logo_png)');
        $stmt->execute([$id, $description, $logo]);
    }
}
