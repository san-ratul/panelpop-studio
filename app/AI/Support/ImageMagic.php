<?php

namespace App\AI\Support;

/**
 * Byte-level image container sniffing (mirrors AudioMagic): provider
 * artifacts and generated images are sanity-checked before they are
 * persisted or shown — never trusting a client filename or declared MIME.
 */
final class ImageMagic
{
    public static function isImage(string $bytes): bool
    {
        return self::isPng($bytes) || self::isJpeg($bytes) || self::isWebp($bytes) || self::isGif($bytes);
    }

    public static function isPng(string $bytes): bool
    {
        return strlen($bytes) >= 8 && substr($bytes, 0, 8) === "\x89PNG\r\n\x1A\n";
    }

    public static function isJpeg(string $bytes): bool
    {
        return strlen($bytes) >= 3 && substr($bytes, 0, 3) === "\xFF\xD8\xFF";
    }

    public static function isWebp(string $bytes): bool
    {
        return strlen($bytes) >= 12
            && substr($bytes, 0, 4) === 'RIFF'
            && substr($bytes, 8, 4) === 'WEBP';
    }

    public static function isGif(string $bytes): bool
    {
        return strlen($bytes) >= 6
            && (substr($bytes, 0, 6) === 'GIF87a' || substr($bytes, 0, 6) === 'GIF89a');
    }

    public static function mime(string $bytes): ?string
    {
        if (self::isPng($bytes)) {
            return 'image/png';
        }

        if (self::isJpeg($bytes)) {
            return 'image/jpeg';
        }

        if (self::isWebp($bytes)) {
            return 'image/webp';
        }

        if (self::isGif($bytes)) {
            return 'image/gif';
        }

        return null;
    }
}
