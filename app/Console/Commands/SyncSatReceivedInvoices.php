<?php

namespace App\Console\Commands;

use App\Models\FiscalEntity;
use App\Models\SatDownloadRequest;
use App\Services\Sat\SatDownloader;
use Illuminate\Console\Command;

/**
 * Revisa las solicitudes pendientes al SAT (baja e importa las que ya
 * terminaron) y, para los emisores con descarga diaria activa, pide los
 * últimos días si hoy no se ha pedido.
 */
class SyncSatReceivedInvoices extends Command
{
    protected $signature = 'sat:sync-received';

    protected $description = 'Revisa las descargas pendientes del SAT y solicita las diarias de facturas recibidas';

    public function handle(SatDownloader $sat): int
    {
        foreach (SatDownloadRequest::where('status', 'pendiente')->whereNotNull('request_id')->get() as $request) {
            $r = $sat->check($request);
            $this->line("#{$r->id} {$r->status}: {$r->message}");
        }

        foreach (FiscalEntity::where('sat_auto_download', true)->where('is_active', true)->get() as $entity) {
            if (! $entity->has_fiel) {
                continue;
            }
            $recent = SatDownloadRequest::where('fiscal_entity_id', $entity->id)
                ->whereNull('user_id')
                ->where('created_at', '>=', now()->subHours(20))
                ->exists();
            if ($recent) {
                continue;
            }
            $r = $sat->request($entity, now()->subDays(SatDownloader::AUTO_DAYS)->startOfDay());
            $this->line("{$entity->name}: solicitud {$r->status} — {$r->message}");
        }

        return self::SUCCESS;
    }
}
