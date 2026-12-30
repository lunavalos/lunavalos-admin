<?php

namespace App\Http\Controllers;

use App\Models\BankMovement;
use App\Models\FiscalEntity;
use App\Models\ReceivedInvoice;
use App\Models\SatDownloadRequest;
use App\Services\Sat\ExpenseMatcher;
use App\Services\Sat\InvalidCfdi;
use App\Services\Sat\ReceivedInvoiceImporter;
use App\Services\Sat\SatDownloader;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Facturas de proveedores de cada emisor: del SAT (descarga masiva con la
 * e.firma) o subidas en XML/ZIP, y su liga con el retiro del banco que las
 * pagó. Solo administradores.
 */
class ReceivedInvoiceController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:manage-banking')];
    }

    public function index(Request $request)
    {
        $filters = $request->only(['fiscal_entity_id', 'month', 'status', 'q']);
        $status = in_array($filters['status'] ?? null, ['pendiente', 'ligada', 'sin_pago', 'todas'], true) ? $filters['status'] : 'pendiente';
        $month = preg_match('/^\d{4}-\d{2}$/', $filters['month'] ?? '') ? $filters['month'] : null;

        $base = ReceivedInvoice::query()
            ->when($filters['fiscal_entity_id'] ?? null, fn ($q, $v) => $q->where('fiscal_entity_id', $v))
            ->when($month, fn ($q) => $q->whereBetween('issued_at', [Carbon::parse("{$month}-01")->startOfMonth(), Carbon::parse("{$month}-01")->endOfMonth()]))
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->where('issuer_name', 'like', "%{$v}%")->orWhere('issuer_rfc', 'like', "%{$v}%")
                ->orWhere('uuid', 'like', "%{$v}%")->orWhere('concept', 'like', "%{$v}%")));

        $invoices = (clone $base)
            ->when($status !== 'todas', fn ($q) => $q->where('match_status', $status))
            ->with(['fiscalEntity:id,name', 'bankMovements:id,date,amount,description,bank_account_id'])
            ->orderByDesc('issued_at')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (ReceivedInvoice $i) => [
                'id'             => $i->id,
                'uuid'           => $i->uuid,
                'entity'         => $i->fiscalEntity?->name,
                'cfdi_type'      => $i->cfdi_type,
                'folio'          => trim(($i->series ?? '') . ($i->folio ?? '')),
                'issued_at'      => $i->issued_at->toDateString(),
                'issuer_rfc'     => $i->issuer_rfc,
                'issuer_name'    => $i->issuer_name,
                'concept'        => $i->concept,
                'payment_method' => $i->payment_method,
                'subtotal'       => (float) $i->subtotal,
                'taxes'          => (float) $i->taxes,
                'retentions'     => (float) $i->retentions,
                'total'          => (float) $i->total,
                'currency'       => $i->currency,
                'source'         => $i->source,
                'status'         => $i->match_status,
                'movements'      => $i->bankMovements->map->only(['id', 'date', 'amount', 'description'])->values(),
                'candidates'     => $i->match_status === 'pendiente'
                    ? ExpenseMatcher::candidates($i)->map(fn ($c) => [
                        'id'      => $c['movement']->id,
                        'date'    => $c['movement']->date->toDateString(),
                        'amount'  => (float) $c['movement']->amount,
                        'account' => $c['movement']->bankAccount?->alias,
                        'description' => mb_substr($c['movement']->description, 0, 120),
                        'why'     => $c['why'],
                    ])->values()
                    : [],
            ]);

        // Solo ingresos y egresos: un complemento de pago no es gasto.
        $expenses = (clone $base)->whereIn('cfdi_type', ['I', 'E']);
        $sign = "CASE WHEN cfdi_type = 'E' THEN -1 ELSE 1 END";

        return Inertia::render('Banking/ReceivedInvoices', [
            'invoices' => $invoices,
            'filters'  => array_merge($filters, ['status' => $status, 'month' => $month]),
            'entities' => FiscalEntity::orderBy('name')->get(['id', 'name', 'rfc', 'fiel_valid_until', 'sat_auto_download', 'fiel_private_key']),
            'requests' => SatDownloadRequest::with('fiscalEntity:id,name')->latest()->limit(10)->get()->map(fn ($r) => [
                'id' => $r->id, 'entity' => $r->fiscalEntity?->name, 'status' => $r->status, 'message' => $r->message,
                'period_start' => $r->period_start->toDateString(), 'period_end' => $r->period_end->toDateString(),
                'created_at' => $r->created_at->toDateTimeString(), 'imported' => $r->imported,
            ]),
            'kpis' => [
                'count'           => (clone $expenses)->count(),
                'total'           => round((float) (clone $expenses)->selectRaw("SUM(total * {$sign}) as s")->value('s'), 2),
                'iva'             => round((float) (clone $expenses)->selectRaw("SUM(taxes * {$sign}) as s")->value('s'), 2),
                'pending_count'   => (clone $expenses)->where('match_status', 'pendiente')->count(),
                'pending_total'   => round((float) (clone $expenses)->where('match_status', 'pendiente')->sum('total'), 2),
            ],
            'upload_summary' => session('upload_summary'),
        ]);
    }

    public function upload(Request $request, ReceivedInvoiceImporter $importer)
    {
        $data = $request->validate([
            'fiscal_entity_id' => ['required', 'exists:fiscal_entities,id'],
            'files'            => ['required', 'array', 'max:50'],
            'files.*'          => ['file', 'max:51200'],
        ]);
        $entity = FiscalEntity::findOrFail($data['fiscal_entity_id']);

        $total = ['created' => 0, 'repeated' => 0, 'skipped' => 0, 'reasons' => []];
        foreach ($request->file('files') as $file) {
            $name = $file->getClientOriginalName();
            if (! preg_match('/\.(xml|zip)$/i', $name)) {
                $total['skipped']++;
                $total['reasons'][] = "{$name}: solo se leen .xml o .zip.";
                continue;
            }
            try {
                $r = $importer->importFile($entity, $file->getRealPath(), $name);
            } catch (InvalidCfdi $e) {
                $total['skipped']++;
                $total['reasons'][] = "{$name}: {$e->getMessage()}";
                continue;
            }
            foreach (['created', 'repeated', 'skipped'] as $k) {
                $total[$k] += $r[$k];
            }
            $total['reasons'] = array_slice([...$total['reasons'], ...$r['reasons']], 0, 30);
        }

        return back()->with('upload_summary', $total)
            ->with('success', "Facturas: {$total['created']} nuevas, {$total['repeated']} ya estaban, {$total['skipped']} omitidas.");
    }

    public function requestSat(Request $request, SatDownloader $sat)
    {
        $data = $request->validate([
            'fiscal_entity_id' => ['required', 'exists:fiscal_entities,id'],
            'from'             => ['required', 'date_format:Y-m-d'],
            'to'               => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = Carbon::parse($data['from'], SatDownloader::TIMEZONE)->startOfDay();
        $to = Carbon::parse($data['to'], SatDownloader::TIMEZONE)->endOfDay();
        if ($to->isFuture()) {
            $to = now()->subMinute();
        }
        if ($from->diffInDays($to) > 366) {
            return back()->withErrors(['sat' => 'Pide como máximo un año por solicitud.']);
        }

        $r = $sat->request(FiscalEntity::findOrFail($data['fiscal_entity_id']), $from, $to, $request->user());

        return $r->status === 'fallida'
            ? back()->withErrors(['sat' => $r->message])
            : back()->with('success', 'Solicitud enviada al SAT. Suele tardar de minutos a unas horas; el sistema la revisa solo cada hora, o dale «Revisar ahora».');
    }

    public function checkSat(SatDownloadRequest $satRequest, SatDownloader $sat)
    {
        $r = $sat->check($satRequest);

        return back()->with($r->status === 'fallida' ? 'warning' : 'success', $r->message);
    }

    public function link(Request $request, ReceivedInvoice $invoice)
    {
        $data = $request->validate(['bank_movement_id' => ['required', 'exists:bank_movements,id']]);
        $movement = BankMovement::with('bankAccount')->findOrFail($data['bank_movement_id']);

        if ($movement->flow !== 'egreso' || $movement->bankAccount?->fiscal_entity_id !== $invoice->fiscal_entity_id) {
            return back()->withErrors(['link' => 'Ese movimiento no es un retiro de una cuenta de este emisor.']);
        }

        $invoice->bankMovements()->syncWithoutDetaching([$movement->id => ['user_id' => $request->user()->id]]);
        $invoice->update(['match_status' => 'ligada']);

        return back()->with('success', 'Factura ligada a su pago en el banco.');
    }

    public function unlink(ReceivedInvoice $invoice, BankMovement $movement)
    {
        $invoice->bankMovements()->detach($movement->id);
        if (! $invoice->bankMovements()->exists()) {
            $invoice->update(['match_status' => 'pendiente']);
        }

        return back()->with('success', 'Liga deshecha.');
    }

    /** Pagada fuera de las cuentas importadas (tarjeta, efectivo) o no se pagará. */
    public function setStatus(Request $request, ReceivedInvoice $invoice)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['pendiente', 'sin_pago'])]]);
        if ($invoice->bankMovements()->exists()) {
            return back()->withErrors(['link' => 'Primero deshaz la liga con el banco.']);
        }
        $invoice->update(['match_status' => $data['status']]);

        return back();
    }

    public function xml(ReceivedInvoice $invoice)
    {
        abort_unless(Storage::disk('local')->exists($invoice->xml_path), 404);

        return Storage::disk('local')->download($invoice->xml_path, "{$invoice->uuid}.xml");
    }
}
