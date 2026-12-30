<?php

use App\Models\EmailSignature;
use App\Models\SignatureAsset;
use App\Models\SignatureMedia;
use App\Support\SignatureImage;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('quotes:check-followup')->daily();
Schedule::command('quotes:expire')->daily();
Schedule::command('tickets:auto-close-in-review')->daily();
Schedule::command('tickets:auto-archive-completed')->daily();
Schedule::command('contracts:check-renewals')->dailyAt('08:00');
Schedule::command('recurring:open-cycles')->monthlyOn(1, '02:00');
Schedule::command('social:dispatch-scheduled')->everyFiveMinutes();
Schedule::command('social:fetch-insights')->everySixHours();
Schedule::command('social:fetch-account-stats')->dailyAt('03:00');
// Las URLs de foto de perfil de Meta caducan a las pocas horas: sin refrescarlas
// la interfaz acaba mostrando el avatar de respaldo en vez de la foto real.
Schedule::command('social:refresh-avatars')->dailyAt('03:30');

// FX: Banxico publica el tipo de cambio FIX hábil ~12:00 CDMX.
// Lo jalamos a las 13:30 (zona MX) para tener la tasa del día disponible
// y otra vez a las 07:00 del día siguiente como red de seguridad.
// Facturas recibidas del SAT: revisa cada hora las solicitudes pendientes y
// pide las de los últimos días para los emisores con descarga diaria.
Schedule::command('sat:sync-received')->hourly()->withoutOverlapping();

Schedule::command('fx:fetch')->dailyAt('13:30')->timezone('America/Mexico_City');
Schedule::command('fx:fetch')->dailyAt('07:00')->timezone('America/Mexico_City');

// Firmas de correo: el driver `file` no borra la caché vencida y la de firmas
// se renueva con cada cambio del admin. Lo vigente dura minutos, así que todo
// lo de más de un día en su carpeta es basura (a lo sumo, una consulta extra).
Artisan::command('signatures:prune-cache', function () {
    $store = config('cache.stores.' . config('signatures.cache_store'));

    if (($store['driver'] ?? null) !== 'file' || ! is_dir($store['path'])) {
        return $this->info('La caché de firmas no usa archivos; no hay nada que purgar.');
    }

    $limite = now()->subDay()->getTimestamp();
    $borrados = 0;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store['path'], FilesystemIterator::SKIP_DOTS)) as $archivo) {
        if ($archivo->isFile() && $archivo->getMTime() < $limite && @unlink($archivo->getPathname())) {
            $borrados++;
        }
    }

    $this->info("Archivos de caché de firmas borrados: {$borrados}");
})->purpose('Borra la caché vencida de las imágenes de firmas de correo');

Schedule::command('signatures:prune-cache')->dailyAt('04:00');

// Lo subido antes de que existiera SignatureImage se guardó tal cual. Las
// URLs ya pegadas no cambian: la biblioteca conserva ruta y formato, y logos,
// banners y fotos se sirven por token (su ruta interna puede cambiar).
Artisan::command('signatures:optimize-images {--dry-run : Solo muestra cuánto se ahorraría}', function () {
    $disk = Storage::disk('public');
    $dryRun = (bool) $this->option('dry-run');
    $antes = $despues = $optimizadas = 0;

    $optimizar = function (string $path, int $maxSide, bool $keepFormat) use ($disk, $dryRun, &$antes, &$despues, &$optimizadas): ?string {
        if (! $disk->exists($path)) {
            return null;
        }

        $original = $disk->size($path);

        if ($dryRun) {
            $result = SignatureImage::optimize($disk->path($path), $maxSide, $keepFormat);
            $nuevo = $result ? strlen($result[0]) : $original;
            $newPath = $result ? $path : null;
        } else {
            $newPath = SignatureImage::optimizeStored($path, $maxSide, $keepFormat);
            $nuevo = $newPath ? $disk->size($newPath) : $original;
        }

        $antes += $original;
        $despues += $nuevo;

        if ($newPath) {
            $optimizadas++;
            $this->line(sprintf('  %s: %d KB → %d KB', $path, $original / 1024, $nuevo / 1024));
        }

        return $newPath;
    };

    $this->info('Biblioteca de medios');
    foreach (SignatureMedia::all() as $media) {
        if ($optimizar($media->file_path, SignatureImage::MEDIA, true) && ! $dryRun) {
            $info = @getimagesize($disk->path($media->file_path));
            $media->update(['size' => $disk->size($media->file_path), 'width' => $info[0] ?? null, 'height' => $info[1] ?? null]);
        }
    }

    $this->info('Logos y banners');
    foreach (SignatureAsset::all() as $asset) {
        $maxSide = $asset->slot === 'banner' ? SignatureImage::BANNER : SignatureImage::LOGO;

        if (($newPath = $optimizar($asset->file_path, $maxSide, false)) && ! $dryRun) {
            $asset->update(['file_path' => $newPath, 'mime' => $disk->mimeType($newPath)]);
        }
    }

    $this->info('Fotos de empleados');
    foreach (EmailSignature::whereNotNull('photo_path')->get() as $signature) {
        if (($newPath = $optimizar($signature->photo_path, SignatureImage::PHOTO, false)) && ! $dryRun) {
            $signature->update(['photo_path' => $newPath]);
        }
    }

    $this->info(sprintf(
        '%s%d imágenes: %d KB → %d KB',
        $dryRun ? '[simulación] ' : '',
        $optimizadas,
        $antes / 1024,
        $despues / 1024
    ));
})->purpose('Optimiza las imágenes de firmas de correo ya subidas');
