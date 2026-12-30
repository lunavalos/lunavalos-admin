<?php

namespace App\Services\Banking;

use App\Models\BankAccount;
use App\Models\BankMovement;
use App\Models\Client;
use App\Models\ClientBankIdentifier;
use App\Models\ClientBillingProfile;
use App\Models\ClientPayment;
use App\Services\Facturama\CfdiTaxes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Propone, para cada depósito, de qué cliente es y qué pago de cobranza
 * liquida. **Solo propone**: nada cambia en la cobranza hasta que un
 * administrador confirma (ver Reconciler).
 *
 * A quién se le reconoce, de la llave más segura a la menos:
 *   1. RFC que trae el banco, contra el del cliente o uno aprendido.
 *   2. CLABE del ordenante, aprendida al confirmar antes.
 *   3. Nombre del ordenante, aprendido al confirmar antes.
 *   4. Nombre del ordenante contra la razón social, el nombre comercial o el
 *      contacto del cliente (todas sus palabras importantes presentes).
 *
 * Qué pago: los abiertos del cliente (programado o facturado por adelantado y
 * sin depósito ligado); primero el de monto exacto con vencimiento más viejo.
 * Si no se reconoce al cliente, solo se propone algo cuando un único pago
 * abierto cercano en fechas tiene exactamente ese monto.
 */
class PaymentMatcher
{
    /** Palabras que no distinguen a nadie: sufijos societarios y artículos. */
    private const STOPWORDS = ['SA', 'DE', 'CV', 'C', 'V', 'S', 'RL', 'SC', 'SAPI', 'SAS', 'SAB', 'Y', 'LA', 'EL', 'LOS', 'LAS', 'DEL', 'A', 'B', 'E', 'MI', 'AC'];

    /** Palabras de giro que no distinguen a un cliente de otro. */
    private const GENERIC = [
        'GRUPO', 'SERVICIOS', 'SERVICIO', 'COMERCIAL', 'COMERCIALIZADORA', 'INDUSTRIAL', 'INDUSTRIALES', 'CORPORATIVO',
        'CONSULTORES', 'CONSULTORIA', 'MEXICO', 'MEXICANA', 'INTERNACIONAL', 'SOLUCIONES', 'DISTRIBUIDORA', 'LOGISTICA',
        'LOGISTICS', 'TRANSPORTES', 'CONSTRUCTORA', 'CONSTRUCCIONES', 'INMOBILIARIA', 'DESARROLLOS', 'EMPRESA', 'COMPANIA',
        'CLIENTE', 'ASOCIADOS', 'NACIONAL', 'CENTRO', 'MARKETING', 'DIGITAL', 'STUDIO', 'ESTUDIO', 'PROCESOS', 'SISTEMAS',
        'ENGINEERING', 'INGENIERIA', 'TECNOLOGIA', 'PRODUCTOS', 'ALIMENTOS', 'PASTELERIA', 'RESTAURANTE', 'CLINICA',
    ];

    private array $identifiers = [];
    /** Régimen del emisor dueño de cada cuenta bancaria, para saber qué retenciones esperar. */
    private array $regimes = [];
    /** @var array<int, array{tokens: string[], key: string}[]> */
    private array $clientNames = [];
    private Collection $openPayments;
    /** Pagos ya propuestos en esta corrida, para no proponer el mismo a dos depósitos. */
    private array $used = [];
    /** La razón social reconocida en el último `identify()`, si fue una. */
    private ?int $profile = null;
    /** Por cliente, la razón social del nombre que mejor empató en `bestClients()`. */
    private array $bestProfile = [];

    public function __construct()
    {
        foreach (ClientBankIdentifier::all(['client_id', 'billing_profile_id', 'kind', 'value']) as $id) {
            $this->identifiers["{$id->kind}:{$id->value}"] = [$id->client_id, $id->billing_profile_id];
        }

        foreach (Client::query()->get(['id', 'business_name', 'legal_name', 'contact_name', 'rfc']) as $client) {
            if ($client->rfc) {
                $this->identifiers['rfc:' . strtoupper(trim($client->rfc))] ??= [$client->id, null];
            }
            foreach ([$client->legal_name, $client->business_name, $client->contact_name] as $name) {
                $tokens = self::tokens($name);
                if ($tokens) {
                    $this->clientNames[$client->id][] = ['tokens' => $tokens, 'key' => implode(' ', $tokens), 'profile' => null];
                }
            }
        }

        // Las razones sociales con que factura y paga un cliente: su RFC y su
        // nombre llevan al cliente y, además, a cuál de sus empresas pagó.
        foreach (ClientBillingProfile::where('is_active', true)->get(['id', 'client_id', 'rfc', 'legal_name', 'name']) as $profile) {
            $this->identifiers['rfc:' . strtoupper(trim($profile->rfc))] = [$profile->client_id, $profile->id];
            foreach ([$profile->legal_name, $profile->name] as $name) {
                $tokens = self::tokens($name);
                if ($tokens) {
                    $this->clientNames[$profile->client_id][] = ['tokens' => $tokens, 'key' => implode(' ', $tokens), 'profile' => $profile->id];
                }
            }
        }

        $this->regimes = BankAccount::with('fiscalEntity:id,tax_regime')->get(['id', 'fiscal_entity_id'])
            ->mapWithKeys(fn (BankAccount $a) => [$a->id => $a->fiscalEntity?->tax_regime])
            ->all();

        $this->openPayments = self::openPaymentsQuery()
            ->get(['id', 'client_id', 'billing_profile_id', 'contract_id', 'concept', 'amount', 'currency', 'exchange_rate', 'due_date', 'status']);

        // Lo que ya está propuesto a otro depósito pendiente no se vuelve a proponer.
        $this->used = BankMovement::query()
            ->where('reconciliation_status', 'pendiente')
            ->whereNotNull('suggested_client_payment_id')
            ->pluck('suggested_client_payment_id', 'id')
            ->mapWithKeys(fn ($paymentId, $movementId) => ["m{$movementId}" => $paymentId])
            ->all();
    }

    /** Pagos que todavía esperan su cobro y no están ligados a ningún depósito. */
    public static function openPaymentsQuery()
    {
        return ClientPayment::query()
            ->whereIn('status', ['programado', 'facturado'])
            ->whereDoesntHave('bankMovements');
    }

    /**
     * Llena `client_id`, `suggested_client_payment_id` y `suggestion_reason`
     * de cada depósito. No guarda: sirve igual para la vista previa.
     *
     * @param  iterable<BankMovement>  $movements
     */
    public function suggest(iterable $movements): void
    {
        foreach ($movements as $movement) {
            if ($movement->flow !== 'ingreso' || $movement->reconciliation_status !== 'pendiente') {
                continue;
            }
            $slot = $movement->id ? "m{$movement->id}" : 'o' . spl_object_id($movement);
            unset($this->used[$slot]);

            [$clientId, $why, $candidates] = $this->identify($movement);

            if ($clientId !== null) {
                [$payment, $amountWhy] = $this->pickPayment($movement, [$clientId], $this->profile);
                $why .= ' · ' . ($amountWhy ?? 'sin pago abierto con ese monto');
            } elseif ($candidates) {
                // El nombre se parece a varios: el monto decide, si decide.
                [$payment, $amountWhy] = $this->pickPayment($movement, $candidates);
                $clientId = $payment?->client_id;
                $why = $payment ? "Nombre parecido a varios clientes; el monto decide ({$amountWhy}) — verifica" : $why;
            } else {
                [$payment, $amountWhy] = $this->pickPayment($movement, null);
                if ($payment) {
                    $clientId = $payment->client_id;
                    $why = "Solo coincide el monto ({$amountWhy}) — verifica que sea de este cliente";
                }
            }

            $movement->client_id = $clientId;
            $movement->suggested_client_payment_id = $payment?->id;
            $movement->suggestion_reason = $why;

            if ($payment) {
                $this->used[$slot] = $payment->id;
            }
        }
    }

    /** @return array{0:?int,1:?string,2:int[]} cliente, por qué y, si no hay uno claro, candidatos. */
    private function identify(BankMovement $movement): array
    {
        $this->profile = null;
        $known = function (?array $hit, string $why) {
            if (! $hit) {
                return null;
            }
            $this->profile = $hit[1];

            return [$hit[0], $why . ($hit[1] ? ' (' . $this->profileName($hit[1]) . ')' : ''), []];
        };

        if ($movement->counterparty_rfc && ($r = $known($this->identifiers['rfc:' . $movement->counterparty_rfc] ?? null, 'Cliente reconocido por RFC'))) {
            return $r;
        }
        if ($movement->counterparty_account && ($r = $known($this->identifiers['account:' . $movement->counterparty_account] ?? null, 'Cliente reconocido por su cuenta'))) {
            return $r;
        }

        $tokens = self::tokens($movement->counterparty_name);
        if (! $tokens) {
            return [null, null, []];
        }
        $key = implode(' ', $tokens);
        if ($r = $known($this->identifiers['name:' . $key] ?? null, 'Cliente reconocido por nombre (ya confirmado antes)')) {
            return $r;
        }

        // 1) Nombre completo: iguales, o todas las palabras del cliente presentes.
        $full = $this->bestClients(function (array $name) use ($tokens, $key) {
            if ($name['key'] === $key) {
                return 100;
            }
            return count($name['tokens']) >= 2 && ! array_diff($name['tokens'], $tokens) ? count($name['tokens']) : 0;
        });
        if (count($full) === 1) {
            return $known([$full[0], $this->bestProfile[$full[0]] ?? null], 'Cliente reconocido por nombre');
        }
        if (count($full) > 1) {
            return [null, 'El nombre coincide con varios clientes', $full];
        }

        // 2) Nombre parecido: comparten alguna palabra distintiva. El banco
        //    trunca ("…SA DE C") y la gente da de alta el nombre comercial
        //    ("querendona" vs "PROCESOS LA QUERENDONA SA DE CV").
        $distinctive = self::distinctive($tokens);
        $partial = $distinctive ? $this->bestClients(
            fn (array $name) => count(array_intersect(self::distinctive($name['tokens']), $distinctive)),
        ) : [];
        if (count($partial) === 1) {
            return $known([$partial[0], $this->bestProfile[$partial[0]] ?? null], 'Nombre parecido — verifica');
        }

        return [null, $partial ? 'El nombre se parece a varios clientes' : null, $partial];
    }

    /** Los clientes con el puntaje más alto (mayor que cero). @return int[] */
    private function bestClients(callable $score): array
    {
        $best = [];
        $bestScore = 0;
        $this->bestProfile = [];
        foreach ($this->clientNames as $clientId => $names) {
            $scores = array_map($score, $names);
            $value = max($scores);
            if ($value <= 0) {
                continue;
            }
            // Si dos razones sociales del mismo cliente empatan igual, no se adivina cuál.
            $tied = array_unique(array_map(fn ($i) => $names[$i]['profile'], array_keys($scores, $value, true)));
            $this->bestProfile[$clientId] = count($tied) === 1 ? reset($tied) : null;
            if ($value > $bestScore) {
                [$best, $bestScore] = [[$clientId], $value];
            } elseif ($value === $bestScore) {
                $best[] = $clientId;
            }
        }

        return $best;
    }

    /**
     * @param  int[]|null  $clientIds  null: cualquier cliente.
     * @return array{0:?ClientPayment,1:?string}
     */
    private function pickPayment(BankMovement $movement, ?array $clientIds, ?int $profileId = null): array
    {
        $cents = (int) round((float) $movement->amount * 100);
        $date = Carbon::parse($movement->date);
        $used = array_flip($this->used);
        $regime = $this->regimes[$movement->bank_account_id] ?? null;

        $matches = $this->openPayments
            ->filter(fn (ClientPayment $p) => ! isset($used[$p->id]))
            ->filter(fn (ClientPayment $p) => $clientIds === null || in_array($p->client_id, $clientIds, true))
            // Si se sabe cuál de sus empresas pagó, solo sus pagos (o los que no
            // tienen razón social): el depósito de una no liquida el de otra.
            ->filter(fn (ClientPayment $p) => $profileId === null || $p->billing_profile_id === null || $p->billing_profile_id === $profileId)
            ->map(fn (ClientPayment $p) => [$p, self::amountMatch($p, $cents, $regime)])
            ->filter(fn ($pair) => $pair[1] !== null);

        if ($clientIds === null) {
            // Sin cliente, solo cerca en fechas y solo si es el único.
            $matches = $matches->filter(fn ($pair) => $pair[0]->due_date
                && $pair[0]->due_date->between($date->copy()->subDays(60), $date->copy()->addDays(30)));

            return $matches->count() === 1 ? $matches->first() : [null, null];
        }
        if (count($clientIds) > 1 && $matches->map(fn ($pair) => $pair[0]->client_id)->unique()->count() !== 1) {
            return [null, null];
        }

        return $matches->sortBy(fn ($pair) => $pair[0]->due_date?->timestamp ?? PHP_INT_MAX)->first() ?? [null, null];
    }

    /**
     * ¿El depósito es este pago? Los pagos programados se guardan antes de
     * IVA, y lo que llega al banco depende de quién emite: con IVA, y si el
     * cliente es persona moral, menos lo que retiene.
     *
     * Devuelve cómo coincide, o null.
     */
    public static function amountMatch(ClientPayment $payment, int $depositCents, ?string $regime): ?string
    {
        $currency = strtoupper($payment->currency ?: 'MXN');
        if ($currency !== 'MXN') {
            // Otra moneda: contra su equivalente con el tipo de cambio guardado,
            // con 2 % de holgura por la diferencia del día (y con o sin IVA).
            $base = (float) $payment->amount * (float) ($payment->exchange_rate ?: 0) * 100;
            foreach (['monto aprox. al tipo de cambio' => 1, 'monto + IVA aprox. al tipo de cambio' => 1.16] as $label => $factor) {
                if ($base > 0 && abs($base * $factor - $depositCents) / ($base * $factor) <= 0.02) {
                    return $label;
                }
            }

            return null;
        }

        $sub = (int) round((float) $payment->amount * 100);
        $variants = [
            'monto exacto' => $sub,
            'monto + IVA'  => CfdiTaxes::compute($sub, $regime, false)['total'],
        ];
        // Si el cliente es persona moral, retiene según el régimen del emisor.
        $withheld = CfdiTaxes::compute($sub, $regime, true)['total'];
        if ($regime === '626') {
            $variants['monto + IVA − ret. ISR 1.25 % (RESICO)'] = $withheld;
        } elseif ($regime === '612') {
            $variants['monto + IVA − retenciones (IVA 2/3, ISR 10 %)'] = $withheld;
        }

        foreach ($variants as $label => $expected) {
            if (abs($expected - $depositCents) <= 2) {
                return $label;
            }
        }

        return null;
    }

    private function profileName(int $id): string
    {
        static $names = [];

        return $names[$id] ??= (string) ClientBillingProfile::whereKey($id)->value('name');
    }

    /** Palabras que sí distinguen: largas y que no son de giro. @return string[] */
    private static function distinctive(array $tokens): array
    {
        return array_values(array_filter($tokens, fn ($t) => strlen($t) >= 4 && ! in_array($t, self::GENERIC, true)));
    }

    /** Las palabras que distinguen un nombre, sin acentos ni sufijos. @return string[] */
    public static function tokens(?string $name): array
    {
        $plain = preg_replace('/[^A-Z0-9Ñ ]/', ' ', Text::normalize($name));
        $words = preg_split('/\s+/', (string) $plain, -1, PREG_SPLIT_NO_EMPTY);
        $words = array_filter($words, fn ($w) => strlen($w) >= 2 && ! in_array($w, self::STOPWORDS, true));

        return array_values(array_unique($words));
    }
}
