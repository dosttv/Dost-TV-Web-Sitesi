<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AnnouncementImageProcessor
{
    public const MAX_RAW_SIZE_BYTES = 25 * 1024 * 1024; // 25 MB
    public const MAX_PIXEL_DIMENSION = 12000;
    public const TARGET_MAX_DIMENSION = 2000;
    public const WEBP_QUALITY = 82;
    public const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * Resolves absolute local filesystem path for a given path or storage relative string.
     */
    public static function resolveAbsolutePath(string $input): string
    {
        if (file_exists($input)) {
            return $input;
        }

        $publicPath = Storage::disk('public')->path($input);
        if (str_starts_with($publicPath, DIRECTORY_SEPARATOR) && file_exists($publicPath)) {
            return $publicPath;
        }

        $localPath = Storage::disk('local')->path($input);
        if (str_starts_with($localPath, DIRECTORY_SEPARATOR) && file_exists($localPath)) {
            return $localPath;
        }

        $storagePath = storage_path('app/' . ltrim($input, '/'));
        if (file_exists($storagePath)) {
            return $storagePath;
        }

        throw new \InvalidArgumentException('Görsel dosyası okunamadı veya mevcut değil.');
    }

    /**
     * Resolves a readable local source file, downloading from remote object storage (e.g. S3/R2) if needed.
     *
     * @return array{path: string, isTemp: bool}
     */
    protected static function resolveLocalSource(string $input): array
    {
        try {
            return [
                'path' => self::resolveAbsolutePath($input),
                'isTemp' => false,
            ];
        } catch (\InvalidArgumentException $e) {
            // Fall through to check remote storage disks (such as S3/R2 in production)
        }

        foreach (['public', 'local'] as $diskName) {
            $disk = Storage::disk($diskName);
            if ($disk->exists($input)) {
                $contents = $disk->get($input);
                if ($contents !== null && $contents !== '') {
                    $ext = pathinfo($input, PATHINFO_EXTENSION);
                    $baseTemp = tempnam(sys_get_temp_dir(), 'ann_src_');
                    if ($baseTemp === false) {
                        throw new \RuntimeException('Geçici görsel dosyası oluşturulamadı.');
                    }

                    $tempPath = $ext ? ($baseTemp . '.' . $ext) : $baseTemp;
                    if ($tempPath !== $baseTemp) {
                        @unlink($baseTemp);
                    }

                    if (@file_put_contents($tempPath, $contents) === false) {
                        @unlink($tempPath);
                        throw new \RuntimeException('Geçici görsel dosyası yazılamadı.');
                    }

                    return [
                        'path' => $tempPath,
                        'isTemp' => true,
                    ];
                }
            }
        }

        throw new \InvalidArgumentException('Görsel dosyası okunamadı veya mevcut değil.');
    }

    /**
     * Process an uploaded announcement image:
     * - Validates MIME type and max pixel dimensions (<=12000px)
     * - Fixes EXIF orientation (JPEG)
     * - Scales long edge to max 2000px preserving aspect ratio (no upscaling)
     * - Preserves PNG alpha transparency
     * - Converts to WebP format at 82 quality
     * - Saves to storage/app/public/announcements/{ULID}.webp
     * - Returns relative path "announcements/{ULID}.webp"
     *
     * @param string $inputPath Path to image (relative storage path or absolute local path)
     * @return string Relative storage path (e.g. "announcements/01j123456789.webp")
     */
    public function process(string $inputPath): string
    {
        try {
            return $this->optimizeToWebp($inputPath);
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('AnnouncementImageProcessor WebP optimization failed, executing safe fallback: ' . $e->getMessage(), [
                'input' => $inputPath,
            ]);

            return $this->fallbackCopyOriginal($inputPath);
        }
    }

    protected function optimizeToWebp(string $inputPath): string
    {
        $source = self::resolveLocalSource($inputPath);
        $absolutePath = $source['path'];

        try {
            if (filesize($absolutePath) > self::MAX_RAW_SIZE_BYTES) {
                throw new \InvalidArgumentException('Görsel dosyası maksimum 25 MB yükleme limitini aşıyor.');
            }

            // 1. Validate real image MIME type & dimensions
            $imageInfo = @getimagesize($absolutePath);
            if (! $imageInfo || empty($imageInfo['mime'])) {
                throw new \InvalidArgumentException('Geçersiz görsel dosyası. Lütfen JPG, PNG veya WEBP dosyası yükleyin.');
            }

            $mime = strtolower($imageInfo['mime']);
            if (! in_array($mime, self::ALLOWED_MIMES, true)) {
                throw new \InvalidArgumentException('Geçersiz görsel dosyası. Lütfen JPG, PNG veya WEBP dosyası yükleyin.');
            }

            $origWidth = $imageInfo[0] ?? 0;
            $origHeight = $imageInfo[1] ?? 0;

            if ($origWidth <= 0 || $origHeight <= 0 || $origWidth > self::MAX_PIXEL_DIMENSION || $origHeight > self::MAX_PIXEL_DIMENSION) {
                throw new \InvalidArgumentException('Görsel piksel boyutları izin verilen maksimum 12000x12000 px sınırını aşıyor.');
            }

            // Large uploads need extra memory to decode and resample safely.
            @ini_set('memory_limit', '512M');

            // 2. Load GD Image Resource
            $srcImage = match ($mime) {
                'image/jpeg' => @imagecreatefromjpeg($absolutePath),
                'image/png' => @imagecreatefrompng($absolutePath),
                'image/webp' => @imagecreatefromwebp($absolutePath),
                default => null,
            };

            if (! $srcImage) {
                throw new \RuntimeException('Görsel okunamadı.');
            }

            // 3. Fix EXIF Orientation for JPEGs
            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                try {
                    $exif = @exif_read_data($absolutePath);
                    if (! empty($exif['Orientation'])) {
                        $rotated = match ((int) $exif['Orientation']) {
                            3 => imagerotate($srcImage, 180, 0),
                            6 => imagerotate($srcImage, -90, 0),
                            8 => imagerotate($srcImage, 90, 0),
                            default => null,
                        };
                        if ($rotated) {
                            imagedestroy($srcImage);
                            $srcImage = $rotated;
                            $origWidth = imagesx($srcImage);
                            $origHeight = imagesy($srcImage);
                        }
                    }
                } catch (\Throwable $e) {
                    // Ignore EXIF failures safely
                }
            }

            // 4. Calculate Target Dimensions (Preserve Aspect Ratio, Max 2000px, No Upscaling)
            $targetWidth = $origWidth;
            $targetHeight = $origHeight;

            $maxEdge = max($origWidth, $origHeight);
            if ($maxEdge > self::TARGET_MAX_DIMENSION) {
                $ratio = self::TARGET_MAX_DIMENSION / $maxEdge;
                $targetWidth = (int) max(1, round($origWidth * $ratio));
                $targetHeight = (int) max(1, round($origHeight * $ratio));
            }

            // 5. Create Target Truecolor Canvas & Preserve Alpha Channel
            $dstImage = imagecreatetruecolor($targetWidth, $targetHeight);
            if (! $dstImage) {
                imagedestroy($srcImage);
                throw new \RuntimeException('Tuval oluşturulamadı.');
            }

            imagealphablending($dstImage, false);
            imagesavealpha($dstImage, true);
            $transparentColor = imagecolorallocatealpha($dstImage, 0, 0, 0, 127);
            imagefilledrectangle($dstImage, 0, 0, $targetWidth, $targetHeight, $transparentColor);

            // 6. High Quality Resample
            imagecopyresampled(
                $dstImage,
                $srcImage,
                0, 0, 0, 0,
                $targetWidth,
                $targetHeight,
                $origWidth,
                $origHeight
            );

            // 7. Encode WebP in memory and store via active public disk (local or S3/R2)
            ob_start();
            $encoded = @imagewebp($dstImage, null, self::WEBP_QUALITY);
            $webpBinary = (string) ob_get_clean();

            // Free memory
            imagedestroy($srcImage);
            imagedestroy($dstImage);

            if (! $encoded || $webpBinary === '') {
                throw new \RuntimeException('WebP olarak kaydedilemedi.');
            }

            $ulid = strtolower((string) Str::ulid());
            $relativePath = "announcements/{$ulid}.webp";

            if (! Storage::disk('public')->put($relativePath, $webpBinary)) {
                throw new \RuntimeException('WebP olarak kaydedilemedi.');
            }

            return $relativePath;
        } finally {
            if ($source['isTemp'] && file_exists($absolutePath)) {
                @unlink($absolutePath);
            }
        }
    }

    protected function fallbackCopyOriginal(string $inputPath): string
    {
        $source = self::resolveLocalSource($inputPath);
        $absolutePath = $source['path'];

        try {
            $ext = pathinfo($inputPath, PATHINFO_EXTENSION) ?: pathinfo($absolutePath, PATHINFO_EXTENSION);
            if (empty($ext)) {
                $ext = 'jpg';
            }

            $ulid = strtolower((string) Str::ulid());
            $relativePath = "announcements/{$ulid}.{$ext}";

            $bytes = @file_get_contents($absolutePath);
            if ($bytes !== false && $bytes !== '' && Storage::disk('public')->put($relativePath, $bytes)) {
                return $relativePath;
            }

            throw new \RuntimeException('Görsel yüklenemedi. Lütfen sayfayı yenileyip JPG, PNG veya WEBP dosyasıyla tekrar deneyin.');
        } finally {
            if ($source['isTemp'] && file_exists($absolutePath)) {
                @unlink($absolutePath);
            }
        }
    }
}
