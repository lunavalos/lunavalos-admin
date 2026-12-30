<?php

namespace App\Http\Controllers;

use App\Mail\BillingDocumentMail;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ClientPayment;
use App\Models\EmailDelivery;
use App\Models\Invoice;
use App\Models\PaymentComplement;
use App\Services\Facturama\FacturamaClient;
use App\Support\Billing\PaymentReceiptPdf;
use App\Support\Mail\SeparateMailer;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;

/**
 * Envía facturas, complementos de pago y recibos a varios correos a la vez:
 * los contactos que el cliente tiene guardados y los que se escriban en el
 * momento (y, si se pide, se guardan). Cada envío queda registrado.
 */
class BillingMailController extends Controller implements HasMiddleware
{
    public const MAX_RECIPIENTS = 15;

    public static function middleware(): array
    {
        return [
            new Middleware('can:Emitir Facturas', only: ['sendInvoice', 'sendComplement']),
            new Middleware('can:Registrar Pagos', only: ['sendReceipt']),
        ];
    }

    /**
     * Los correos de un cliente para escoger destinatarios: sus contactos, el
     * correo del cliente y los de sus razones sociales.
     *
     * @return array<int, array{email:string, name:?string, role:?string, billing_profile_id:?int, receives_invoices:bool, receives_receipts:bool, contact_id:?int}>
     */
    public static function addressBook(?Client $client): array
    {
        if (! $client) {
            return [];
        }
        $book = [];
        $add = function (array $entry) use (&$book) {
            $key = mb_strtolower(trim($entry['email']));
            if ($key !== '' && ! isset($book[$key])) {
                $book[$key] = $entry + ['email' => trim($entry['email'])];
            }
        };

        foreach ($client->contacts()->orderBy('id')->get() as $c) {
            $add(['email' => $c->email, 'name' => $c->name, 'role' => $c->role, 'billing_profile_id' => $c->billing_profile_id,
                'receives_invoices' => $c->receives_invoices, 'receives_receipts' => $c->receives_receipts, 'contact_id' => $c->id]);
        }
        if ($client->email) {
            $add(['email' => $client->email, 'name' => $client->contact_name, 'role' => 'Correo del cliente', 'billing_profile_id' => null,
                'receives_invoices' => true, 'receives_receipts' => true, 'contact_id' => null]);
        }
        foreach ($client->billingProfiles()->whereNotNull('email')->get() as $p) {
            $add(['email' => $p->email, 'name' => $p->name, 'role' => 'Correo de la razón social', 'billing_profile_id' => $p->id,
                'receives_invoices' => true, 'receives_receipts' => true, 'contact_id' => null]);
        }

        return array_values($book);
    }

    /** El historial de envíos de unos documentos, para mostrar junto a cada uno. */
    public static function deliveriesFor(string $type, iterable $ids): array
    {
        return EmailDelivery::where('document_type', $type)->whereIn('document_id', collect($ids)->all())
            ->with('user:id,name')->latest()->get()
            ->groupBy('document_id')
            ->map(fn ($rows) => $rows->map(fn ($d) => [
                'recipients' => $d->recipients, 'status' => $d->status, 'user' => $d->user?->name,
                'at' => $d->created_at->format('d/m/Y H:i'), 'error' => $d->error,
            ])->values())
            ->all();
    }

    public function sendInvoice(Request $request, Invoice $invoice, FacturamaClient $facturama)
    {
        if ($invoice->status !== 'issued') {
            return back()->withErrors(['send' => 'Solo se envían facturas vigentes.']);
        }
        $data = $this->validated($request);
        $files = $this->cfdiFiles($invoice->facturama_id, (bool) $invoice->fiscal_entity_id, $invoice->pdf_path, $invoice->xml_path,
            'Factura-' . trim(($invoice->series ?? '') . ($invoice->folio ?? $invoice->uuid)), $request->boolean('attach_xml', true), $facturama);

        return $this->deliver($request, $data, $invoice->client, 'invoice', $invoice->id, $files);
    }

    public function sendComplement(Request $request, PaymentComplement $complement, FacturamaClient $facturama)
    {
        if ($complement->status !== 'issued') {
            return back()->withErrors(['send' => 'Solo se envían complementos vigentes.']);
        }
        $data = $this->validated($request);
        $files = $this->cfdiFiles($complement->facturama_id, true, $complement->pdf_path, $complement->xml_path,
            'Complemento-' . $complement->series . $complement->folio, $request->boolean('attach_xml', true), $facturama);

        return $this->deliver($request, $data, $complement->invoice?->client, 'complement', $complement->id, $files);
    }

    public function sendReceipt(Request $request, ClientPayment $payment)
    {
        $data = $this->validated($request, [
            'title'       => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);
        $pdf = PaymentReceiptPdf::render($payment, $data['title'] ?? null, $data['description'] ?? '')->output();

        return $this->deliver($request, $data, $payment->client, 'receipt', $payment->id, [
            ['name' => PaymentReceiptPdf::filename($payment), 'data' => $pdf, 'mime' => 'application/pdf'],
        ]);
    }

    // --- Comunes -----------------------------------------------------------

    private function validated(Request $request, array $extra = []): array
    {
        // Los correos se normalizan antes de validar: sin espacios y sin repetidos.
        $request->merge(['recipients' => array_values(array_unique(array_filter(array_map(
            fn ($e) => mb_strtolower(trim((string) $e)), (array) $request->input('recipients', []),
        ))))]);

        return $request->validate([
            'recipients'   => ['required', 'array', 'min:1', 'max:' . self::MAX_RECIPIENTS],
            'recipients.*' => ['email:rfc', 'max:255'],
            'subject'      => ['required', 'string', 'max:200'],
            'message'      => ['required', 'string', 'max:5000'],
            'copy_me'      => ['boolean'],
            'save_new'     => ['boolean'],
            'attach_xml'   => ['boolean'],
        ] + $extra, [
            'recipients.required' => 'Escoge al menos un destinatario.',
            'recipients.*.email'  => 'El correo «:input» no es válido.',
        ]);
    }

    /** @return array<int, array{name:string, data:string, mime:string}> */
    private function cfdiFiles(?string $facturamaId, bool $lite, ?string $pdfPath, ?string $xmlPath, string $base, bool $withXml, FacturamaClient $facturama): array
    {
        $read = function (?string $path, string $format) use ($facturamaId, $lite, $facturama) {
            if ($path && Storage::disk('public')->exists($path)) {
                return Storage::disk('public')->get($path);
            }
            if (! $facturamaId) {
                return null;
            }
            // Si no se guardó al timbrar, se pide a Facturama.
            try {
                return $lite ? $facturama->downloadLite($facturamaId, $format)
                    : ($format === 'pdf' ? $facturama->downloadPdf($facturamaId) : $facturama->downloadXml($facturamaId));
            } catch (\Throwable $e) {
                report($e);

                return null;
            }
        };

        $files = [];
        if ($pdf = $read($pdfPath, 'pdf')) {
            $files[] = ['name' => "{$base}.pdf", 'data' => $pdf, 'mime' => 'application/pdf'];
        }
        if ($withXml && ($xml = $read($xmlPath, 'xml'))) {
            $files[] = ['name' => "{$base}.xml", 'data' => $xml, 'mime' => 'application/xml'];
        }
        return $files;
    }

    private function deliver(Request $request, array $data, ?Client $client, string $type, int $id, array $files)
    {
        if (! $files) {
            return back()->withErrors(['send' => 'No se encontraron el PDF ni el XML de este CFDI.']);
        }
        $user = $request->user();
        $copies = array_filter([config('mail.billing_copy'), ! empty($data['copy_me']) ? $user?->email : null]);

        // Cada destinatario recibe su propio correo; facturación, una copia.
        $result = SeparateMailer::send(
            $data['recipients'],
            fn () => new BillingDocumentMail($data['subject'], $data['message'], $files, $user?->email),
            $copies,
        );
        // Si solo falló la copia interna, para el cliente el envío salió bien.
        $failedRecipients = array_intersect_key($result['failed'], array_flip($data['recipients']));
        $errors = collect($result['failed'])->map(fn ($msg, $email) => "{$email}: {$msg}")->implode(' | ');

        if (! $result['sent']) {
            EmailDelivery::create(['client_id' => $client?->id, 'document_type' => $type, 'document_id' => $id,
                'recipients' => $data['recipients'], 'subject' => $data['subject'], 'user_id' => $user?->id,
                'status' => 'failed', 'error' => mb_substr($errors, 0, 1000)]);

            return back()->withErrors(['send' => 'No se pudo enviar el correo: ' . $errors]);
        }

        EmailDelivery::create(['client_id' => $client?->id, 'document_type' => $type, 'document_id' => $id,
            'recipients' => $result['sent'], 'subject' => $data['subject'], 'user_id' => $user?->id,
            'status' => $failedRecipients ? 'partial' : 'sent', 'error' => $errors !== '' ? mb_substr($errors, 0, 1000) : null]);

        // Los correos escritos a mano se guardan como contactos del cliente.
        $saved = 0;
        if (! empty($data['save_new']) && $client) {
            $known = array_map(fn ($e) => mb_strtolower($e['email']), self::addressBook($client));
            foreach (array_diff($data['recipients'], $known) as $email) {
                $contact = ClientContact::firstOrCreate(['client_id' => $client->id, 'email' => $email]);
                $saved += (int) $contact->wasRecentlyCreated;
            }
        }

        $message = 'Enviado por separado a ' . implode(', ', $result['sent']) . '.'
            . ($saved ? " Se guardaron {$saved} correos nuevos en sus contactos." : '');
        if ($result['failed']) {
            return back()->with('success', $message)->withErrors(['send' => 'No se pudo enviar a: ' . $errors]);
        }

        return back()->with('success', $message);
    }
}
