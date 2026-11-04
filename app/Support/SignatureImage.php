<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Optimiza las imágenes que viajan dentro de las firmas de correo.
 *
 * Cada correo que se abre las descarga, así que lo que sobra se paga miles de
 * veces. Al subir:
 *
 *  - Se reducen a un lado máximo (2–3x de lo que se ve, para pantallas retina).
 *  - Se vuelven a comprimir aunque ya sean chicas, y se quitan los metadatos
 *    (EXIF, GPS de la cámara). Si el resultado pesa más, se queda el original.
 *  - Las fotos de celular se enderezan: sin el EXIF quedarían de lado.
 *  - WebP/BMP se pasan a JPG (o PNG si tienen transparencia): Outlook de
 *    escritorio no pinta WebP. Con `$keepFormat` nunca se cambia el formato,
 *    para las imágenes cuya URL ya va pegada en firmas (la extensión es parte
 *    de la URL).
 *  - Los GIF animados se dejan tal cual: GD solo conserva el primer cuadro.
 *
 * Igual que ProfilePhoto, cualquier falla guarda el original: una imagen
 * pesada es un problema menor; perder la subida, no.
 */
class SignatureImage
{
    /** Lados máximos en px según dónde se pinta la imagen. */
    public const PHOTO  = 300;   // foto del empleado: se ve a ~70–120 px
    public const LOGO   = 600;   // logo: ~150–200 px
    public const BANNER = 1200;  // banner: ~600 px
    public const MEDIA  = 960;   // biblioteca: íconos, líneas, QR (~480 px máx.)

    private const JPEG_QUALITY = 82;

    private const READERS = [
        IMAGETYPE_JPEG => 'imagecreatefromjpeg',
        IMAGETYPE_PNG  => 'imagecreatefrompng',
        IMAGETYPE_GIF  => 'imagecreatefromgif',
        IMAGETYPE_WEBP => 'imagecreatefromwebp',
        IMAGETYPE_BMP  => 'imagecreatefrombmp',
    ];

    private const EXTENSIONS = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_BMP  => 'bmp',
    ];

    /** Guarda la imagen optimizada en el disco `public` y devuelve su ruta. */
    public static function store(UploadedFile $file, string $directory, int $maxSide, bool $keepFormat = false): string
    {
        $name = $directory . '/' . Str::uuid();
        $result = self::safely(fn () => self::optimize($file->getRealPath(), $maxSide, $keepFormat));

        if ($result) {
            [$binary, $extension] = $result;
            Storage::disk('public')->put($path = $name . '.' . $extension, $binary);

            return $path;
        }

        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());

        return $file->storeAs(dirname($name), basename($name) . '.' . $extension, 'public');
    }

    /** Reemplaza el archivo en `$path` conservando la ruta (y el formato). */
    public static function replace(UploadedFile $file, string $path, int $maxSide): void
    {
        $result = self::safely(fn () => self::optimize($file->getRealPath(), $maxSide, true));

        $result
            ? Storage::disk('public')->put($path, $result[0])
            : Storage::disk('public')->putFileAs(dirname($path), $file, basename($path));
    }

    /**
     * Optimiza un archivo ya guardado en el disco `public`. Devuelve la ruta
     * nueva (cambia si cambió el formato) o null si no había nada que ganar.
     */
    public static function optimizeStored(string $path, int $maxSide, bool $keepFormat = false): ?string
    {
        $disk = Storage::disk('public');

        if (! $disk->exists($path)) {
            return null;
        }

        $result = self::safely(fn () => self::optimize($disk->path($path), $maxSide, $keepFormat));

        if (! $result) {
            return null;
        }

        [$binary, $extension] = $result;
        $newPath = $keepFormat ? $path : preg_replace('/\.[^.\/]+$/', '', $path) . '.' . $extension;

        $disk->put($newPath, $binary);

        if ($newPath !== $path) {
            $disk->delete($path);
        }

        return $newPath;
    }

    /**
     * `[binario, extensión]`, o null si conviene quedarse con el original
     * (formato desconocido, GIF animado, GD ausente o el resultado no pesa
     * menos).
     */
    public static function optimize(string $path, int $maxSide, bool $keepFormat = false): ?array
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $info = @getimagesize($path);

        if ($info === false || ! isset(self::READERS[$info[2]]) || ! function_exists(self::READERS[$info[2]])) {
            return null;
        }

        [$width, $height, $type] = $info;

        if ($type === IMAGETYPE_GIF && self::isAnimatedGif($path)) {
            return null;
        }

        $source = @(self::READERS[$type])($path);

        if (! $source) {
            return null;
        }

        $image = null;

        try {
            $source = self::applyExifOrientation($source, $path, $type);
            $width = imagesx($source);
            $height = imagesy($source);

            $scale = min(1, $maxSide / max($width, $height));
            $newWidth = max(1, (int) round($width * $scale));
            $newHeight = max(1, (int) round($height * $scale));

            $image = imagecreatetruecolor($newWidth, $newHeight);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefilledrectangle($image, 0, 0, $newWidth, $newHeight, imagecolorallocatealpha($image, 0, 0, 0, 127));
            imagecopyresampled($image, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

            $transparent = self::hasTransparency($image);

            $outType = $keepFormat ? $type : match ($type) {
                IMAGETYPE_WEBP, IMAGETYPE_BMP => $transparent ? IMAGETYPE_PNG : IMAGETYPE_JPEG,
                default => $type,
            };

            if ($outType === IMAGETYPE_JPEG) {
                $image = self::flattenOnWhite($image);
            } elseif (! $transparent) {
                imagesavealpha($image, false); // sin canal alfa el PNG pesa ~25% menos
            }

            $binary = self::encode($image, $outType);

            if ($binary === null) {
                return null;
            }

            // Mismo formato y no pesa menos (pasa con PNG muy detallados al
            // reducirlos): lo que importa en un correo son los bytes.
            if ($outType === $type && strlen($binary) >= filesize($path)) {
                return null;
            }

            return [$binary, self::EXTENSIONS[$outType]];
        } finally {
            imagedestroy($source);

            if ($image) {
                imagedestroy($image);
            }
        }
    }

    private static function encode(\GdImage $image, int $type): ?string
    {
        if ($type === IMAGETYPE_JPEG) {
            imageinterlace($image, true); // progresivo: se ve mientras carga
        }

        ob_start();

        $ok = match ($type) {
            IMAGETYPE_JPEG => imagejpeg($image, null, self::JPEG_QUALITY),
            IMAGETYPE_PNG  => imagepng($image, null, 9),
            IMAGETYPE_GIF  => imagegif($image),
            IMAGETYPE_WEBP => imagewebp($image, null, self::JPEG_QUALITY),
            IMAGETYPE_BMP  => imagebmp($image),
        };

        $binary = ob_get_clean();

        return $ok && $binary ? $binary : null;
    }

    /** JPEG no tiene transparencia: sin fondo blanco, lo transparente sale negro. */
    private static function flattenOnWhite(\GdImage $image): \GdImage
    {
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefilledrectangle($flat, 0, 0, imagesx($image), imagesy($image), imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        imagedestroy($image);

        return $flat;
    }

    /** Muestreo (no todos los píxeles): basta para saber si hay transparencia. */
    private static function hasTransparency(\GdImage $image): bool
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $step = max(1, (int) floor(min($width, $height) / 64));

        for ($y = 0; $y < $height; $y += $step) {
            for ($x = 0; $x < $width; $x += $step) {
                if (((imagecolorat($image, $x, $y) >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function applyExifOrientation(\GdImage $image, string $path, int $type): \GdImage
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return $image;
        }

        $angle = match ((int) (@exif_read_data($path)['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        if (! $rotated) {
            return $image;
        }

        imagedestroy($image);

        return $rotated;
    }

    /** Más de un bloque de control gráfico = más de un cuadro. */
    public static function isAnimatedGif(string $path): bool
    {
        $content = @file_get_contents($path);

        return $content !== false
            && preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $content) > 1;
    }

    private static function safely(callable $fn): ?array
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            Log::warning('No se pudo optimizar la imagen de firma; se guarda el original.', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
