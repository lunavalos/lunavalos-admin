<?php

namespace App\Http\Controllers;

use App\Actions\Invoices\IssueInvoiceForPayment;
use App\Models\ClientPayment;
use App\Models\Invoice;
use App\Services\Facturama\FacturamaClient;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class InvoiceController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:Ver Facturas',    only: ['index', 'download', 'downloadComplement']),
            new Middleware('can:Emitir Facturas', only: ['issueForPayment', 'cancel', 'issueComplement', 'cancelComplement']),
        ];
    }

    public function index(Request $request)
    {
        $invoices = Invoice::query()
            ->with(['client:id,business_name', 'payment:id,concept', 'fiscalEntity:id,name,rfc'])
            ->when($request->status, fn ($q, $v) => $q->where('status', $v))
            ->when($request->q,      fn ($q, $v) => $q->where(fn ($w) => $w->where('uuid', 'like', "%{$v}%")->orWhere('folio', 'like', "%{$v}%")))
            ->orderByDesc('issued_at')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('Invoices/Index', [
            'invoices' => $invoices,
            'filters'  => $request->only(['status', 'q']),
            'configured' => app(FacturamaClient::class)->isConfigured(),
        ]);
    }

    public function issueForPayment(Request $request, ClientPayment $payment, IssueInvoiceForPayment $action)
    {
        $data = $request->validate([
            'fiscal_entity_id' => ['nullable', 'integer', 'exists:fiscal_entities,id'],
            'payment_method'   => ['nullable', 'in:PUE,PPD'],
        ]);
        $issuer = ! empty($data['fiscal_entity_id']) ? \App\Models\FiscalEntity::find($data['fiscal_entity_id']) : null;

        try {
            $invoice = $action($payment, $request->user(), $issuer, $data['payment_method'] ?? 'PUE');
        } catch (\Throwable $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('success', "CFDI emitido: UUID {$invoice->uuid}");
    }

    public function cancel(Request $request, Invoice $invoice, FacturamaClient $facturama)
    {
        if ($invoice->status !== 'issued' || ! $invoice->facturama_id) {
            return back()->withErrors(['invoice' => 'No se puede cancelar esta factura.']);
        }

        $motive = in_array($request->input('motive'), ['02', '03', '04'], true) ? $request->input('motive') : '02';

        try {
            // Las timbradas con multiemisor se cancelan por api-lite; las de
            // antes (sin emisor), por el API de emisor único.
            $result = $invoice->fiscal_entity_id
                ? $facturama->cancelCfdiLite($invoice->facturama_id, $motive)
                : $facturama->cancelCfdi($invoice->facturama_id, $motive);
        } catch (\Throwable $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        $invoice->update([
            'status'              => 'canceled',
            'cancellation_status' => $result['Status'] ?? 'requested',
            'canceled_at'         => now(),
            'response_snapshot'   => array_merge($invoice->response_snapshot ?? [], ['cancellation' => $result]),
        ]);

        return back()->with('success', 'Solicitud de cancelación enviada al SAT.');
    }

    public function download(Invoice $invoice, string $type)
    {
        $path = $type === 'pdf' ? $invoice->pdf_path : $invoice->xml_path;
        abort_unless($path && Storage::disk('public')->exists($path), 404);

        return Storage::disk('public')->download(
            $path,
            "CFDI-{$invoice->uuid}.{$type}"
        );
    }

    // --- Complementos de pago (REP) -------------------------------------

    public function issueComplement(Request $request, Invoice $invoice, \App\Actions\Invoices\IssuePaymentComplement $action)
    {
        $data = $request->validate([
            'amount'       => ['required', 'numeric', 'min:0.01'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'payment_form' => ['required', 'in:01,02,03,04,05,06,28,29'],
        ]);

        try {
            $complement = $action($invoice, (float) $data['amount'], $data['payment_date'], $data['payment_form'], $request->user());
        } catch (\DomainException $e) {
            return back()->withErrors(['complement' => $e->getMessage()]);
        }

        return back()->with('success', "Complemento de pago emitido: UUID {$complement->uuid}. Saldo de la factura: $" . number_format((float) $complement->remaining_balance, 2));
    }

    public function cancelComplement(Request $request, \App\Models\PaymentComplement $complement, FacturamaClient $facturama)
    {
        if ($complement->status !== 'issued' || ! $complement->facturama_id) {
            return back()->withErrors(['complement' => 'No se puede cancelar este complemento.']);
        }
        try {
            $result = $facturama->cancelCfdiLite($complement->facturama_id, '02');
        } catch (\Throwable $e) {
            return back()->withErrors(['complement' => $e->getMessage()]);
        }
        $complement->update([
            'status'            => 'canceled',
            'canceled_at'       => now(),
            'response_snapshot' => array_merge($complement->response_snapshot ?? [], ['cancellation' => $result]),
        ]);

        return back()->with('success', 'Complemento cancelado; la factura vuelve a tener ese saldo pendiente.');
    }

    public function downloadComplement(\App\Models\PaymentComplement $complement, string $type)
    {
        $path = $type === 'pdf' ? $complement->pdf_path : $complement->xml_path;
        abort_unless($path && Storage::disk('public')->exists($path), 404);

        return Storage::disk('public')->download($path, "REP-{$complement->uuid}.{$type}");
    }
}
