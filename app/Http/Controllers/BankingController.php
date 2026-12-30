<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\BankStatementImport;
use App\Models\FiscalEntity;
use App\Services\Banking\ReaderRegistry;
use App\Services\Banking\StatementImporter;
use App\Services\Banking\StatementRejected;
use App\Services\Banking\UnsupportedFormat;
use App\Services\Facturama\FacturamaClient;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Emisores (multiemisor), sus cuentas bancarias y la importación de estados
 * de cuenta. Solo administradores.
 */
class BankingController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:manage-banking')];
    }

    public function index()
    {
        $entities = FiscalEntity::query()
            ->with(['bankAccounts' => fn ($q) => $q->withCount('movements')->orderBy('alias')])
            ->withCount('clients')
            ->orderBy('name')
            ->get();

        $imports = BankStatementImport::query()
            ->with(['bankAccount:id,alias,bank', 'user:id,name'])
            ->latest()
            ->limit(30)
            ->get()
            ->map(fn (BankStatementImport $i) => [
                'id'              => $i->id,
                'file_name'       => $i->file_name,
                'account'         => $i->bankAccount?->alias,
                'period_start'    => $i->period_start?->toDateString(),
                'period_end'      => $i->period_end?->toDateString(),
                'rows_imported'   => $i->rows_imported,
                'rows_duplicated' => $i->rows_duplicated,
                'user'            => $i->user?->name,
                'created_at'      => $i->created_at?->toDateTimeString(),
                'undone_at'       => $i->undone_at?->toDateTimeString(),
                'reconciled'      => $i->movements()->where('reconciliation_status', 'conciliado')->count(),
            ]);

        return Inertia::render('Banking/Index', [
            'entities'    => $entities,
            'imports'     => $imports,
            'taxRegimes'  => FiscalEntity::TAX_REGIMES,
            'banks'       => ReaderRegistry::banks(),
            'csvColumns'  => \App\Services\Banking\Readers\CsvTemplateReader::COLUMNS,
            'summary'     => session('import_summary'),
            'facturama'   => [
                'configured' => app(FacturamaClient::class)->isConfigured(),
                'mode'       => config('facturama.mode'),
            ],
        ]);
    }

    // --- Emisores --------------------------------------------------------

    public function storeEntity(Request $request)
    {
        FiscalEntity::create($this->validateEntity($request));

        return back()->with('success', 'Emisor dado de alta.');
    }

    public function updateEntity(Request $request, FiscalEntity $entity)
    {
        $entity->update($this->validateEntity($request, $entity));

        return back()->with('success', 'Emisor actualizado.');
    }

    private function validateEntity(Request $request, ?FiscalEntity $entity = null): array
    {
        $request->merge(['rfc' => strtoupper(trim((string) $request->input('rfc')))]);

        return $request->validate([
            'name'           => ['required', 'string', 'max:120'],
            'legal_name'     => ['required', 'string', 'max:255'],
            'rfc'            => ['required', 'regex:/^[A-ZÑ&]{3,4}\d{6}[A-Z\d]{3}$/u', Rule::unique('fiscal_entities', 'rfc')->ignore($entity?->id)],
            'person_type'    => ['required', Rule::in(FiscalEntity::PERSON_TYPES)],
            'tax_regime'     => ['required', Rule::in(array_keys(FiscalEntity::TAX_REGIMES))],
            'tax_zip_code'   => ['nullable', 'digits:5'],
            'invoice_series' => ['nullable', 'string', 'max:10'],
            'is_active'      => ['boolean'],
        ], [
            'rfc.regex' => 'El RFC no tiene la forma correcta (12 caracteres persona moral, 13 persona física).',
        ]);
    }

    // --- CSD (Facturama Multiemisor) -------------------------------------

    /**
     * Sube el CSD del emisor a Facturama. El .cer, el .key y la contraseña van
     * directo a Facturama, que es quien sella: aquí no se guarda nada de eso,
     * solo cuándo se subió.
     */
    public function uploadCsd(Request $request, FiscalEntity $entity, FacturamaClient $facturama)
    {
        $data = $request->validate([
            'certificate' => ['required', 'file', 'max:64'],
            'private_key' => ['required', 'file', 'max:64'],
            'password'    => ['required', 'string', 'max:255'],
        ]);

        $cer = $request->file('certificate');
        $key = $request->file('private_key');
        if (strtolower($cer->getClientOriginalExtension()) !== 'cer' || strtolower($key->getClientOriginalExtension()) !== 'key') {
            return back()->withErrors(['csd' => 'Sube el certificado (.cer) y la llave privada (.key) del CSD, no los de la e.firma (FIEL).']);
        }

        try {
            $facturama->uploadCsd($entity->rfc, $cer->get(), $key->get(), $data['password']);
        } catch (\Throwable $e) {
            return back()->withErrors(['csd' => $e->getMessage()]);
        }

        $entity->update(['csd_uploaded_at' => now()]);

        return back()->with('success', "CSD de {$entity->rfc} cargado en Facturama.");
    }

    /** Pregunta a Facturama qué RFC tienen CSD y lo apunta en cada emisor. */
    public function syncCsds(FacturamaClient $facturama)
    {
        try {
            $rfcs = $facturama->csdRfcs();
        } catch (\Throwable $e) {
            return back()->withErrors(['csd' => $e->getMessage()]);
        }

        foreach (FiscalEntity::all() as $entity) {
            $has = in_array(strtoupper($entity->rfc), $rfcs, true);
            if ($has && ! $entity->csd_uploaded_at) {
                $entity->update(['csd_uploaded_at' => now()]);
            } elseif (! $has && $entity->csd_uploaded_at) {
                $entity->update(['csd_uploaded_at' => null]);
            }
        }

        return back()->with('success', 'Conexión con Facturama correcta. RFCs con CSD: ' . (implode(', ', $rfcs) ?: 'ninguno') . '.');
    }

    // --- e.firma (FIEL) para descargar del SAT ---------------------------

    /**
     * Guarda la e.firma del emisor para pedir al SAT sus facturas recibidas.
     * La llave y su contraseña van cifradas con APP_KEY (cast `encrypted`) y
     * nunca salen del servidor ($hidden en FiscalEntity).
     */
    public function uploadFiel(Request $request, FiscalEntity $entity)
    {
        $data = $request->validate([
            'certificate' => ['required', 'file', 'max:64'],
            'private_key' => ['required', 'file', 'max:64'],
            'password'    => ['required', 'string', 'max:255'],
        ]);
        $cer = $request->file('certificate');
        $key = $request->file('private_key');
        if (strtolower($cer->getClientOriginalExtension()) !== 'cer' || strtolower($key->getClientOriginalExtension()) !== 'key') {
            return back()->withErrors(['fiel' => 'Sube el certificado (.cer) y la llave privada (.key) de la e.firma.']);
        }

        try {
            $fiel = \App\Services\Sat\SatDownloader::validateFiel($entity, $cer->get(), $key->get(), $data['password']);
        } catch (\DomainException $e) {
            return back()->withErrors(['fiel' => $e->getMessage()]);
        }

        $entity->update([
            'fiel_certificate' => $fiel['certificate'],
            'fiel_private_key' => $fiel['private_key'],
            'fiel_password'    => $data['password'],
            'fiel_valid_until' => $fiel['valid_until'],
        ]);

        return back()->with('success', "e.firma de {$entity->rfc} guardada (vigente hasta " . $fiel['valid_until']->format('d/m/Y') . ').');
    }

    public function removeFiel(FiscalEntity $entity)
    {
        $entity->update(['fiel_certificate' => null, 'fiel_private_key' => null, 'fiel_password' => null, 'fiel_valid_until' => null, 'sat_auto_download' => false]);

        return back()->with('success', "Se borró la e.firma de {$entity->rfc}.");
    }

    public function toggleSatAuto(Request $request, FiscalEntity $entity)
    {
        if (! $entity->has_fiel) {
            return back()->withErrors(['fiel' => 'Primero sube la e.firma.']);
        }
        $entity->update(['sat_auto_download' => $request->boolean('enabled')]);

        return back()->with('success', $entity->sat_auto_download
            ? "Descarga diaria del SAT activada para {$entity->name}."
            : "Descarga diaria del SAT desactivada para {$entity->name}.");
    }

    // --- Cuentas bancarias ----------------------------------------------

    public function storeAccount(Request $request)
    {
        BankAccount::create($this->validateAccount($request));

        return back()->with('success', 'Cuenta bancaria dada de alta.');
    }

    public function updateAccount(Request $request, BankAccount $account)
    {
        $account->update($this->validateAccount($request));

        return back()->with('success', 'Cuenta bancaria actualizada.');
    }

    private function validateAccount(Request $request): array
    {
        return $request->validate([
            'fiscal_entity_id' => ['required', 'exists:fiscal_entities,id'],
            'bank'             => ['required', 'string', 'max:60'],
            'alias'            => ['required', 'string', 'max:120'],
            'account_number'   => ['nullable', 'regex:/^\d{4,30}$/'],
            'clabe'            => ['nullable', 'digits:18'],
            'currency'         => ['required', Rule::in(['MXN', 'USD'])],
            'is_active'        => ['boolean'],
        ]);
    }

    // --- Importación ------------------------------------------------------

    public function import(Request $request, StatementImporter $importer)
    {
        $data = $request->validate([
            'bank_account_id' => ['required', 'exists:bank_accounts,id'],
            'file'            => ['required', 'file', 'max:25600', 'mimes:pdf,csv,txt'],
            'step'            => ['required', Rule::in(['preview', 'import'])],
        ]);

        $account = BankAccount::findOrFail($data['bank_account_id']);
        $file = $request->file('file');

        try {
            $summary = $importer->import(
                $account,
                $file->getRealPath(),
                $file->getClientOriginalName(),
                $request->user(),
                dryRun: $data['step'] === 'preview',
            );
        } catch (UnsupportedFormat|StatementRejected $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['file' => 'No se pudo leer el archivo: ' . $e->getMessage()]);
        }

        if ($data['step'] === 'preview') {
            return back()->with('import_summary', $summary + ['bank_account_id' => $account->id]);
        }

        return redirect()
            ->route('banking.reconcile', ['import' => $summary['import_id']])
            ->with('success', "Se importaron {$summary['imported']} movimientos ({$summary['duplicated']} ya estaban). Revisa los depósitos propuestos.");
    }

    /**
     * Deshace una importación: borra sus movimientos. Se niega si alguno ya
     * concilió un pago: primero hay que deshacer esa conciliación.
     */
    public function undoImport(BankStatementImport $import)
    {
        if ($import->undone_at) {
            return back();
        }
        if ($import->movements()->where('reconciliation_status', 'conciliado')->exists()) {
            return back()->withErrors(['import' => 'Hay depósitos de este archivo ya conciliados con la cobranza. Deshaz primero esas conciliaciones.']);
        }

        DB::transaction(function () use ($import) {
            $import->movements()->delete();
            $import->update(['undone_at' => now()]);
        });

        return back()->with('success', "Se deshizo la importación de «{$import->file_name}».");
    }

    public function template()
    {
        $columns = \App\Services\Banking\Readers\CsvTemplateReader::COLUMNS;
        $example = ['15/11/2026', 'PAGO RECIBIDO POR ORDEN DE CLIENTE EJEMPLO', '', '5800.00', '25800.00', 'REF123'];

        return response()->streamDownload(function () use ($columns, $example) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $columns);
            fputcsv($out, $example);
            fclose($out);
        }, 'plantilla-estado-de-cuenta.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
