<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy;

use JsonException;
use RuntimeException;

class Utils
{
    public const SUPPORTED_IMAGE_MIME_TYPES = [
        'image/bmp',
        'image/x-bmp',
        'image/gif',
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /**
     * @throws JsonException
     */
    public static function parseJsoncString(string $str): array
    {
        // support jsonc; remove comments
        // https://www.php.net/manual/en/function.json-decode.php#112735
        $json = preg_replace(
            '#(/\*([^*]|[\r\n]|(\*+([^*/]|[\r\n])))*\*+/)|([\s\t]//.*)|(^//.*)#',
            '',
            $str
        );

        if (!is_string($json)) {
            throw new RuntimeException('Could not strip JSONC comments');
        }

        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Configuration JSON must be an object');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $cfg
     */
    public static function mapAssetBasePath(array $cfg): string
    {
        return rtrim((string)($cfg['mapAssetBasePath'] ?? $cfg['publicBasePath'] ?? ''), '/');
    }

    public static function assertImageMimeType(string $mimeType): void
    {
        $found = in_array(
            $mimeType,
            Utils::SUPPORTED_IMAGE_MIME_TYPES,
            true
        );

        if (!$found) {
            throw new RuntimeException('Unsupported image mime type: "' . $mimeType . '"');
        }
    }

    public static function isImageMimeType(?string $mimeType): bool
    {
        return $mimeType !== null && in_array($mimeType, self::SUPPORTED_IMAGE_MIME_TYPES, true);
    }

    /**
     * True if the bytes are an image that can be cached: the header must be a known image
     * format, and formats this GD build can read must also decode. Formats GD cannot read
     * (for example WebP without GD WebP support) are accepted on their header alone.
     */
    public static function isDecodableImage(string $data): bool
    {
        if ($data === '') {
            return false;
        }
        $info = @getimagesizefromstring($data);
        if ($info === false) {
            return false;
        }
        $gdType = match ($info[2]) {
            IMAGETYPE_PNG => IMG_PNG,
            IMAGETYPE_JPEG => IMG_JPG,
            IMAGETYPE_GIF => IMG_GIF,
            IMAGETYPE_WEBP => IMG_WEBP,
            IMAGETYPE_BMP => IMG_BMP,
            default => 0,
        };
        if ($gdType === 0 || (imagetypes() & $gdType) === 0) {
            return true;
        }

        return @imagecreatefromstring($data) !== false;
    }

    public static function bytesToImage(string $data)
    {
        $img = $data === '' ? false : @imageCreateFromString($data);
        if ($img === false) {
            throw new RuntimeException('Image data could not be decoded');
        }
        imagePaletteToTrueColor($img);
        imageSaveAlpha($img, true);
        imageAlphaBlending($img, true);
        return $img;
    }

    public static function imageToBytes(string $mimeType, $img, ?int $quality = null): string
    {
        ob_start();
        try {
            switch ($mimeType) {
                case 'image/bmp':
                case 'image/x-bmp':
                    imageBmp($img);
                    break;

                case 'image/gif':
                    imageGif($img);
                    break;

                case 'image/jpeg':
                    if ($quality === null) {
                        imageJpeg($img);
                    } else {
                        imageJpeg($img, null, $quality);
                    }
                    break;

                case 'image/png':
                    imagePng($img);
                    break;

                case 'image/webp':
                    if ($quality === null) {
                        imageWebP($img);
                    } else {
                        imageWebP($img, null, $quality);
                    }
                    break;

                default:
                    throw new RuntimeException('Unsupported image mime type: "' . $mimeType . '"');
            }
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Replace a file atomically, so concurrent readers see either its complete previous or its
     * complete new content, never a truncated or partially written file.
     */
    public static function writeToFile(string $path, string $data): void
    {
        $dir = dirname($path);
        self::mkdirp($dir);

        // rename() is only atomic within one file system, so write next to the target. The dot prefix
        // keeps the temporary file out of CachePruner's tile and metadata patterns.
        $tmpPath = $dir . '/.' . basename($path) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($tmpPath, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Could not write to file "' . $path . '"');
        }

        $written = fwrite($handle, $data) === strlen($data);
        if (!fclose($handle) || !$written || !@rename($tmpPath, $path)) {
            @unlink($tmpPath);
            throw new RuntimeException('Could not write to file "' . $path . '"');
        }
    }

    public static function mkdirp($pathDir): void
    {
        if (!@mkdir($pathDir, 0777, true) && !is_dir($pathDir)) {
            throw new RuntimeException('Directory "' . $pathDir . '" was not created');
        }
    }
}
