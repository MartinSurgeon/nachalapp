<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores member photos on the private disk as resized JPEGs.
 * Re-encoding also strips metadata such as GPS location from phone photos.
 */
class MemberPhoto
{
    public const DISK = 'local';

    /** @return array{path: string, version: string} */
    public static function store(UploadedFile $file, string $memberId): array
    {
        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

        if ($source === false) {
            throw ValidationException::withMessages([
                'photo' => 'That photo could not be read. Choose a JPEG or PNG image.',
            ]);
        }

        $source = self::applyExifOrientation($source, $file);

        $width = imagesx($source);
        $height = imagesy($source);
        $max = (int) config('nachal.photo_max_size', 800);
        $scale = min(1, $max / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, 82);
        $bytes = (string) ob_get_clean();

        imagedestroy($source);
        imagedestroy($canvas);

        $version = Str::lower(Str::random(10));
        $path = "members/{$memberId}-{$version}.jpg";
        Storage::disk(self::DISK)->put($path, $bytes);

        return ['path' => $path, 'version' => $version];
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    private static function applyExifOrientation(\GdImage $image, UploadedFile $file): \GdImage
    {
        if (! function_exists('exif_read_data') || ! in_array($file->getMimeType(), ['image/jpeg', 'image/jpg'], true)) {
            return $image;
        }

        $exif = @exif_read_data($file->getRealPath());
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        return $rotated === false ? $image : $rotated;
    }
}
