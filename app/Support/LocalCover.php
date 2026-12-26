<?php
declare(strict_types=1);

namespace App\Support;

final class LocalCover
{
    /** A remote URL is not a local backup. Never fetch it while listing problems. */
    public static function available(string $url, bool $checkImage = false): bool
    {
        if (trim($url) === '' || str_contains($url, "\0") || str_contains($url, 'placeholder.jpg')
            || preg_match('#^(?:https?:)?//#i', $url)) {
            return false;
        }
        $dir = realpath(dirname(__DIR__, 2) . '/public/uploads/copertine');
        if ($dir === false) {
            return false;
        }
        $path = realpath($dir . DIRECTORY_SEPARATOR . basename($url));
        return $path !== false && str_starts_with($path, $dir . DIRECTORY_SEPARATOR)
            && is_file($path) && is_readable($path) && filesize($path) > 0
            && (!$checkImage || @getimagesize($path) !== false);
    }
}
