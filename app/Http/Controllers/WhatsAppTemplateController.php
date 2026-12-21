<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppTemplateService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Inertia\Inertia;
use RuntimeException;

/**
 * Plantillas de mensaje por WABA.
 *
 * Existen por dos razones que apuntan al mismo sitio: fuera de la ventana de
 * 24 h son la única forma de escribirle a un contacto, y Meta exige un video
 * creando una para aprobar whatsapp_business_management.
 */
class WhatsAppTemplateController extends Controller implements HasMiddleware
{
    /**
     * Una plantilla se crea en la WABA del cliente y queda a nombre suyo ante
     * Meta, así que el módulo va cerrado por permiso además del scoping: un
     * usuario interno tiene `client_id` null y el scoping no lo detiene.
     */
    public static function middleware(): array
    {
        return [new Middleware('can:Gestionar Plantillas WhatsApp')];
    }

    /**
     * Las cuentas que este usuario puede operar.
     *
     * Un usuario amarrado a un cliente (`users.client_id`) solo alcanza las
     * WABAs que tienen algún número suyo. Mismo criterio que
     * ConversationController y WhatsAppConnectController.
     */
    private function cuentasVisibles(Request $request)
    {
        $propio = $request->user()?->client_id;

        return WhatsAppAccount::query()
            ->when($propio, fn ($q) => $q->whereHas(
                'numbers',
                fn ($n) => $n->where('client_id', $propio)
            ))
            ->orderBy('name');
    }

    private function autorizar(Request $request, WhatsAppAccount $cuenta): void
    {
        $propio = $request->user()?->client_id;

        abort_if(
            $propio !== null && !$cuenta->numbers()->where('client_id', $propio)->exists(),
            403,
            'Esa cuenta de WhatsApp no pertenece a este cliente.'
        );
    }

    public function index(Request $request)
    {
        $cuentas = $this->cuentasVisibles($request)->with('numbers:id,whatsapp_account_id,client_id,display_phone_number', 'numbers.client:id,business_name')->get();

        $seleccionada = $request->integer('cuenta')
            ? $cuentas->firstWhere('id', $request->integer('cuenta'))
            : $cuentas->first();

        return Inertia::render('WhatsApp/Templates', [
            'cuentas' => $cuentas->map(fn (WhatsAppAccount $c) => [
                'id'      => $c->id,
                'name'    => $c->name,
                'waba_id' => $c->waba_id,
                'status'  => $c->status,
                'numeros' => $c->numbers->pluck('display_phone_number'),
                // El nombre de la WABA lo pone Meta, y una creada dentro de
                // nuestro portfolio nace como "LunAvalos Manager" aunque sea de
                // un cliente. Sin el cliente al lado no se sabe cuál es cuál.
                'clientes' => $c->numbers->pluck('client.business_name')->filter()->unique()->values(),
            ]),
            'cuentaId'   => $seleccionada?->id,
            'plantillas' => $seleccionada
                ? $this->plantillasDe($seleccionada)
                : [],
            'categorias' => WhatsAppTemplate::CATEGORIAS,
        ]);
    }

    /**
     * Vuelve a leer las plantillas desde Meta. Una plantilla puede crearse o
     * deshabilitarse desde el Business Manager del cliente sin pasar por aquí.
     */
    public function sync(Request $request, WhatsAppAccount $account, WhatsAppTemplateService $servicio)
    {
        $this->autorizar($request, $account);

        try {
            $cuantas = $servicio->sincronizar($account);
        } catch (RuntimeException $e) {
            return back()->withErrors(['sync' => $e->getMessage()]);
        }

        return back()->with('success', "Se sincronizaron {$cuantas} plantillas.");
    }

    public function store(Request $request, WhatsAppAccount $account, WhatsAppTemplateService $servicio)
    {
        $this->autorizar($request, $account);

        $datos = $request->validate([
            // Meta solo acepta minúsculas, dígitos y guiones bajos.
            'name'     => ['required', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'language' => 'required|string|max:20',
            'category' => 'required|in:' . implode(',', WhatsAppTemplate::CATEGORIAS),
            'header'   => 'nullable|string|max:60',
            'body'     => 'required|string|max:1024',
            'footer'   => 'nullable|string|max:60',
            'ejemplos'   => 'array',
            'ejemplos.*' => 'required|string|max:200',
        ], [
            'name.regex' => 'El nombre solo admite minúsculas, números y guiones bajos.',
        ]);

        // Meta exige un ejemplo por cada {{n}} del cuerpo. Sin ellos crea la
        // plantilla igual y la rechaza horas después, en revisión: se valida
        // aquí para que el fallo llegue de inmediato y no parezca que funcionó.
        $variables = WhatsAppTemplate::contarVariables($datos['body']);
        $ejemplos  = array_values($datos['ejemplos'] ?? []);

        if (count($ejemplos) !== $variables) {
            return back()->withErrors([
                'body' => "El cuerpo tiene {$variables} variable(s) y hace falta un ejemplo para cada una.",
            ]);
        }

        $datos['ejemplos'] = $ejemplos;

        // El encabezado admite variables en la API de Meta, pero con su propio
        // bloque de ejemplos. Se deja fuera a propósito para no multiplicar los
        // modos de fallo por un caso que no necesitamos.
        if (WhatsAppTemplate::contarVariables($datos['header'] ?? '') > 0) {
            return back()->withErrors([
                'header' => 'El encabezado no admite variables. Ponlas solo en el cuerpo.',
            ]);
        }

        try {
            $servicio->crear($account, $datos);
        } catch (RuntimeException $e) {
            return back()->withErrors(['body' => $e->getMessage()]);
        }

        return back()->with('success', 'Plantilla enviada a revisión de Meta.');
    }

    public function destroy(Request $request, WhatsAppTemplate $template, WhatsAppTemplateService $servicio)
    {
        $this->autorizar($request, $template->account);

        try {
            $servicio->eliminar($template);
        } catch (RuntimeException $e) {
            return back()->withErrors(['delete' => $e->getMessage()]);
        }

        return back()->with('success', 'Plantilla eliminada.');
    }

    private function plantillasDe(WhatsAppAccount $cuenta): array
    {
        return $cuenta->templates()
            ->orderBy('name')
            ->get()
            ->map(fn (WhatsAppTemplate $p) => [
                'id'              => $p->id,
                'name'            => $p->name,
                'language'        => $p->language,
                'category'        => $p->category,
                'status'          => $p->status,
                'rejected_reason' => $p->rejected_reason,
                'body'            => $p->cuerpo(),
                'body_variables'  => $p->body_variables,
            ])
            ->all();
    }
}
