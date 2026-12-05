<?php

namespace App\Services;

use App\Models\InspectionAttempt;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * One preprocessing step shared by every Roboflow call: EXIF rotation, long side at most 1280 px, JPEG quality 90.
 * The exact bytes that were sent are kept per attempt so a result can be reproduced in Roboflow Test.
 */
class PhotoPreprocessor
{
    public const MAX_SIDE = 1280;

    public const QUALITY = 90;

    /** The preprocessed JPEG of an attempt; created and stored on first use, reused on retries. */
    public function forAttempt(InspectionAttempt $attempt): string
    {
        $disk = Storage::disk('inspection-photos');
        if ($attempt->sent_path && $disk->exists($attempt->sent_path)) {
            $stored = $disk->get($attempt->sent_path);
            if (is_string($stored) && $stored !== '') {
                return $stored;
            }
        }
        $original = $disk->get($attempt->photo->path);
        if (! is_string($original) || $original === '') {
            throw new RuntimeException('photo_empty');
        }
        $jpeg = $this->process($original);
        $path = 'sent/'.$attempt->id.'.jpg';
        $disk->put($path, $jpeg);
        $attempt->forceFill(['sent_path' => $path])->save();

        return $jpeg;
    }

    public function process(string $bytes): string
    {
        $bytes = $this->convertHeic($bytes);
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new RuntimeException('photo_undecodable');
        }
        $orientation = $this->orientation($bytes);
        $image = match ($orientation) {
            3 => imagerotate($image, 180, 0) ?: $image,
            6 => imagerotate($image, -90, 0) ?: $image,
            8 => imagerotate($image, 90, 0) ?: $image,
            default => $image,
        };
        $width = imagesx($image);
        $height = imagesy($image);
        $longSide = max($width, $height);
        if ($longSide > self::MAX_SIDE) {
            $scaled = imagescale($image, (int) max(1, round($width * self::MAX_SIDE / $longSide)), (int) max(1, round($height * self::MAX_SIDE / $longSide)));
            if ($scaled === false) {
                throw new RuntimeException('photo_undecodable');
            }
            $image = $scaled;
        }
        // Flatten transparency onto white so PNG and WebP with alpha become a normal JPEG.
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        ob_start();
        imagejpeg($flat, null, self::QUALITY);
        $jpeg = (string) ob_get_clean();
        if ($jpeg === '') {
            throw new RuntimeException('photo_undecodable');
        }

        return $jpeg;
    }

    private function orientation(string $bytes): int
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($bytes, "\xFF\xD8")) {
            return 1;
        }
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $bytes);
        rewind($stream);
        $exif = @exif_read_data($stream, 'IFD0');
        fclose($stream);

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    /** HEIC/HEIF needs Imagick with libheif; without it the photo is reported as undecodable. */
    private function convertHeic(string $bytes): string
    {
        if (! preg_match('/\A.{4}ftyp(heic|heix|hevc|mif1|msf1)/s', substr($bytes, 0, 12))) {
            return $bytes;
        }
        if (! extension_loaded('imagick') || ! in_array('HEIC', \Imagick::queryFormats(), true)) {
            throw new RuntimeException('photo_undecodable');
        }
        $imagick = new \Imagick;
        $imagick->readImageBlob($bytes);
        $imagick->setImageFormat('jpeg');

        return $imagick->getImageBlob();
    }
}
