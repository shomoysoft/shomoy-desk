<?php

namespace App\Support;

use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * Provides a small copy of the company logo for PDFs. DomPDF decodes images pixel by pixel,
 * so a full-size transparent PNG can take over 30 seconds or exhaust the memory limit.
 */
class PdfLogo
{
    /** The logo prints 54px high, so this is still sharp on paper. */
    private const MAX_HEIGHT = 240;

    private const MAX_WIDTH = 960;

    /** GD needs about 4 bytes per pixel, so 40 megapixels fits in the 256 MB memory limit. */
    private const MAX_SOURCE_PIXELS = 40_000_000;

    private const DISK = 'local';

    private const DIRECTORY = 'pdf-logos';

    /** Path of an image safe to embed, or the original when it is already small enough. */
    public static function for(string $path): ?string
    {
        $size = @getimagesize($path);

        if (! $size) {
            return $path;
        }

        [$width, $height] = $size;
        $scale = min(1, self::MAX_WIDTH / $width, self::MAX_HEIGHT / $height);

        if ($scale >= 1) {
            return $path;
        }

        $disk = Storage::disk(self::DISK);
        $cached = self::DIRECTORY.'/'.sha1($path.'|'.filemtime($path).'|'.filesize($path)).'.png';

        if (! $disk->exists($cached)) {
            $png = $width * $height <= self::MAX_SOURCE_PIXELS
                ? self::resize($path, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)))
                : null;

            if ($png === null) {
                // A document without a logo is better than one that cannot be generated.
                return null;
            }

            $disk->put($cached, $png);
        }

        return $disk->path($cached);
    }

    private static function resize(string $path, int $width, int $height): ?string
    {
        $source = @imagecreatefromstring((string) file_get_contents($path));

        if (! $source instanceof GdImage) {
            return null;
        }

        $target = imagecreatetruecolor($width, $height);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

        ob_start();
        imagepng($target);

        return ob_get_clean() ?: null;
    }
}
