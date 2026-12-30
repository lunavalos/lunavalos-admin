<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Buscador global del sidebar.
 *
 * Cada sección aplica la MISMA regla de acceso que la pantalla a la que
 * enlaza (permiso Spatie o, para clientes, la regla de
 * TicketController::clientCanViewTicket). Si el usuario no puede abrir el
 * resultado, el resultado no sale: el buscador nunca es una vía para ver
 * títulos, folios o nombres que el rol no tiene permitidos.
 *
 * El modo "Ver como rol" sustituye los roles en memoria, así que aquí se
 * respeta sin código adicional.
 */
class GlobalSearchController extends Controller
{
    private const PER_TYPE = 5;

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $term = trim((string) ($data['q'] ?? ''));

        if (mb_strlen($term) < 2) {
            return response()->json(['results' => []]);
        }

        /** @var User $user */
        $user = $request->user();
        $like = '%' . addcslashes($term, '\\%_') . '%';
        $id = $this->numericId($term);

        $results = array_merge(
            $this->tickets($user, $like, $id),
            $this->invoices($user, $like),
            $this->quotes($user, $like, $id),
            $this->contracts($user, $like),
            $this->clients($user, $like),
        );

        return response()->json(['results' => $results]);
    }

    private function tickets(User $user, string $like, ?int $id): array
    {
        $query = Ticket::query()->with('client:id,business_name');

        if ($user->isClient()) {
            // Misma regla que TicketController::clientCanViewTicket().
            $clientId = $user->client?->id;
            $query->where(function (Builder $q) use ($user, $clientId) {
                $q->where('creator_id', $user->id);
                if ($clientId) {
                    $q->orWhere(fn (Builder $q2) => $q2
                        ->where('client_id', $clientId)
                        ->where(fn (Builder $q3) => $q3
                            ->where('visible_to_client', true)
                            ->orWhere('source_type', Ticket::SOURCE_RECURRING)));
                }
            });
        } elseif (! $user->isStaff() && ! $user->can('Ver Tickets')) {
            return [];
        }

        $query->where(function (Builder $q) use ($like, $id, $user) {
            $q->where('title', 'like', $like);
            if ($id) {
                $q->orWhere('id', $id);
            }
            // Un cliente solo tiene tickets de su propio negocio: buscar por
            // nombre de cliente no le aporta nada.
            if (! $user->isClient()) {
                $q->orWhereHas('client', fn (Builder $c) => $c->where('business_name', 'like', $like));
            }
        });

        return $query->latest()->limit(self::PER_TYPE)
            ->get(['id', 'title', 'status', 'client_id'])
            ->map(fn (Ticket $t) => [
                'type'     => 'ticket',
                'id'       => $t->id,
                'title'    => "#{$t->id} · {$t->title}",
                'subtitle' => collect([$t->client?->business_name, $t->status])->filter()->implode(' · '),
                'url'      => route('tickets.show', $t->id),
            ])->all();
    }

    private function invoices(User $user, string $like): array
    {
        if (! $user->can('Ver Facturas')) {
            return [];
        }

        return Invoice::query()
            ->with('client:id,business_name')
            ->where(fn (Builder $q) => $q
                ->where('uuid', 'like', $like)
                ->orWhere('folio', 'like', $like)
                ->orWhere('series', 'like', $like)
                ->orWhereHas('client', fn (Builder $c) => $c->where('business_name', 'like', $like)))
            ->orderByDesc('issued_at')
            ->limit(self::PER_TYPE)
            ->get(['id', 'client_id', 'series', 'folio', 'uuid', 'total', 'currency', 'status'])
            ->map(fn (Invoice $i) => [
                'type'     => 'invoice',
                'id'       => $i->id,
                'title'    => trim(($i->series ?? '') . ' ' . ($i->folio ?? '')) ?: ($i->uuid ?? "Factura {$i->id}"),
                'subtitle' => collect([
                    $i->client?->business_name,
                    $i->total !== null ? '$' . number_format((float) $i->total, 2) . ' ' . $i->currency : null,
                    $i->status,
                ])->filter()->implode(' · '),
                // No hay pantalla de detalle: se abre el listado filtrado.
                'url'      => route('invoices.index', ['q' => $i->uuid ?: $i->folio]),
            ])->all();
    }

    private function quotes(User $user, string $like, ?int $id): array
    {
        if (! $user->can('Ver Cotizaciones')) {
            return [];
        }

        return Quote::query()
            ->where(function (Builder $q) use ($like, $id) {
                $q->where('client_name', 'like', $like)
                  ->orWhere('contact_name', 'like', $like)
                  ->orWhere('email', 'like', $like);
                if ($id) {
                    $q->orWhere('id', $id);
                }
            })
            ->latest()
            ->limit(self::PER_TYPE)
            ->get(['id', 'client_name', 'contact_name', 'status'])
            ->map(fn (Quote $q) => [
                'type'     => 'quote',
                'id'       => $q->id,
                'title'    => "Cotización #{$q->id} · {$q->client_name}",
                'subtitle' => collect([$q->contact_name, $q->status])->filter()->implode(' · '),
                'url'      => route('quotes.manage', $q->id),
            ])->all();
    }

    private function contracts(User $user, string $like): array
    {
        if (! $user->can('Ver Contratos')) {
            return [];
        }

        return Contract::query()
            ->with('client:id,business_name')
            ->where(fn (Builder $q) => $q
                ->where('contract_number', 'like', $like)
                ->orWhere('legal_name', 'like', $like)
                ->orWhereHas('client', fn (Builder $c) => $c->where('business_name', 'like', $like)))
            ->latest()
            ->limit(self::PER_TYPE)
            ->get(['id', 'contract_number', 'client_id', 'legal_name', 'status'])
            ->map(fn (Contract $c) => [
                'type'     => 'contract',
                'id'       => $c->id,
                'title'    => $c->contract_number ?: "Contrato {$c->id}",
                'subtitle' => collect([$c->client?->business_name ?? $c->legal_name, $c->status])->filter()->implode(' · '),
                'url'      => route('contracts.admin.show', $c->id),
            ])->all();
    }

    private function clients(User $user, string $like): array
    {
        if (! $user->can('Ver Clientes')) {
            return [];
        }

        return Client::query()
            ->where(fn (Builder $q) => $q
                ->where('business_name', 'like', $like)
                ->orWhere('contact_name', 'like', $like)
                ->orWhere('email', 'like', $like))
            ->orderBy('business_name')
            ->limit(self::PER_TYPE)
            ->get(['id', 'business_name', 'contact_name', 'email'])
            ->map(fn (Client $c) => [
                'type'     => 'client',
                'id'       => $c->id,
                'title'    => $c->business_name,
                'subtitle' => collect([$c->contact_name, $c->email])->filter()->implode(' · '),
                'url'      => route('clients.show', $c->id),
            ])->all();
    }

    /** "123" o "#123" → 123, para buscar tickets/cotizaciones por número. */
    private function numericId(string $term): ?int
    {
        $digits = ltrim($term, '#');

        return ctype_digit($digits) && strlen($digits) <= 9 ? (int) $digits : null;
    }
}
