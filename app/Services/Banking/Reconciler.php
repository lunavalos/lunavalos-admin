<?php

namespace App\Services\Banking;

use App\Models\BankMovement;
use App\Models\ClientBankIdentifier;
use App\Models\ClientPayment;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lo que pasa cuando un administrador confirma (o deshace) que un depósito es
 * el pago de un cliente. Es el único lugar donde el estado de cuenta toca la
 * cobranza.
 *
 * Al confirmar, cada pago sigue la misma regla que «Registrar cobro» en
 * Cobranza: programado → registrado (queda listo para timbrar), facturado por
 * adelantado → conciliado. Y el sistema aprende la CLABE y el nombre con que
 * pagó el cliente, para reconocerlo solo la próxima vez.
 */
class Reconciler
{
    /**
     * @param  int[]  $paymentIds  Pagos que cubre el depósito. Vacío con
     *                             `$clientId` registra un pago nuevo no programado.
     */
    public function confirm(BankMovement $movement, array $paymentIds, ?int $clientId, User $user, ?string $concept = null): void
    {
        if ($movement->flow !== 'ingreso') {
            throw new \DomainException('Solo los depósitos se concilian contra la cobranza.');
        }
        if ($movement->reconciliation_status !== 'pendiente') {
            throw new \DomainException('Este depósito ya no está pendiente.');
        }

        DB::transaction(function () use ($movement, $paymentIds, $clientId, $user, $concept) {
            $movement->loadMissing('bankAccount');
            $note = sprintf(
                'Conciliado con depósito del %s en %s (%s) por %s.',
                $movement->date->format('d/m/Y'),
                $movement->bankAccount?->alias ?? 'banco',
                '$' . number_format((float) $movement->amount, 2),
                $user->name,
            );

            if ($paymentIds) {
                $payments = ClientPayment::query()->whereKey($paymentIds)->lockForUpdate()->get();
                if ($payments->count() !== count(array_unique($paymentIds))) {
                    throw new \DomainException('Alguno de los pagos ya no existe.');
                }
                if ($payments->pluck('client_id')->unique()->count() > 1) {
                    throw new \DomainException('Un depósito solo puede cubrir pagos de un mismo cliente.');
                }
                foreach ($payments as $payment) {
                    if (! in_array($payment->status, ['programado', 'facturado'], true) || $payment->bankMovements()->exists()) {
                        throw new \DomainException("El pago «{$payment->concept}» ya no está pendiente de cobro.");
                    }
                }
                $clientId = $payments->first()->client_id;

                foreach ($payments as $payment) {
                    $previous = $payment->only(['status', 'paid_at', 'payment_method', 'reference', 'notes', 'registered_by_user_id']);
                    $previous['paid_at'] = $payment->paid_at?->toDateString();

                    $payment->update([
                        'status'                => $payment->status === 'facturado' ? 'conciliado' : 'registrado',
                        'paid_at'               => $movement->date->toDateString(),
                        'payment_method'        => 'transferencia',
                        'reference'             => mb_substr($movement->reference ?? $payment->reference ?? '', 0, 100) ?: null,
                        'notes'                 => trim(($payment->notes ?? '') . "\n" . $note),
                        'registered_by_user_id' => $user->id,
                    ]);
                    $movement->payments()->attach($payment->id, ['previous_state' => json_encode($previous)]);
                }
            } else {
                if (! $clientId) {
                    throw new \DomainException('Escoge el cliente o los pagos que cubre este depósito.');
                }
                $payment = ClientPayment::create([
                    'client_id'             => $clientId,
                    'registered_by_user_id' => $user->id,
                    'type'                  => 'pago_unico',
                    'status'                => 'registrado',
                    'concept'               => $concept ?: 'Depósito sin pago programado',
                    'amount'                => $movement->amount,
                    'currency'              => $movement->bankAccount?->currency ?? 'MXN',
                    'exchange_rate'         => 1,
                    'payment_method'        => 'transferencia',
                    'reference'             => $movement->reference ? mb_substr($movement->reference, 0, 100) : null,
                    'paid_at'               => $movement->date->toDateString(),
                    'notes'                 => $note,
                ]);
                $movement->payments()->attach($payment->id, ['previous_state' => json_encode(['created' => true])]);
            }

            $movement->update([
                'client_id'             => $clientId,
                'reconciliation_status' => 'conciliado',
                'reconciled_by_user_id' => $user->id,
                'reconciled_at'         => now(),
            ]);

            $profiles = $movement->payments()->pluck('billing_profile_id')->unique();
            $this->learn($movement, $clientId, $profiles->count() === 1 ? $profiles->first() : null);
        });
    }

    /** Regresa el depósito a pendiente y los pagos a como estaban. */
    public function undo(BankMovement $movement): void
    {
        if ($movement->reconciliation_status !== 'conciliado') {
            throw new \DomainException('Este depósito no está conciliado.');
        }

        DB::transaction(function () use ($movement) {
            foreach ($movement->payments()->lockForUpdate()->get() as $payment) {
                $previous = json_decode((string) $payment->pivot->previous_state, true) ?: [];
                // Facturado por adelantado ya tenía su CFDI antes de conciliar;
                // cualquier otro con CFDI vigente se timbró después, y deshacer
                // dejaría una factura sobre un pago que vuelve a estar sin cobrar.
                if (($previous['status'] ?? null) !== 'facturado'
                    && Invoice::where('client_payment_id', $payment->id)->where('status', 'issued')->exists()) {
                    throw new \DomainException("El pago «{$payment->concept}» ya se timbró después de conciliarlo; cancela primero la factura.");
                }
                $movement->payments()->detach($payment->id);

                if (! empty($previous['created'])) {
                    $payment->delete();
                    continue;
                }
                $payment->update(array_intersect_key($previous, array_flip(['status', 'paid_at', 'payment_method', 'reference', 'notes', 'registered_by_user_id'])));
            }

            $movement->update([
                'reconciliation_status' => 'pendiente',
                'reconciled_by_user_id' => null,
                'reconciled_at'         => null,
                'suggested_client_payment_id' => null,
            ]);
        });

        (new PaymentMatcher())->suggest([$movement]);
        $movement->save();
    }

    public function ignore(BankMovement $movement, User $user): void
    {
        if ($movement->reconciliation_status !== 'pendiente') {
            throw new \DomainException('Solo se puede apartar un depósito pendiente.');
        }
        $movement->update([
            'reconciliation_status'       => 'ignorado',
            'suggested_client_payment_id' => null,
            'reconciled_by_user_id'       => $user->id,
            'reconciled_at'               => now(),
        ]);
    }

    public function restore(BankMovement $movement): void
    {
        if ($movement->reconciliation_status !== 'ignorado') {
            throw new \DomainException('Este depósito no está apartado.');
        }
        $movement->update(['reconciliation_status' => 'pendiente', 'reconciled_by_user_id' => null, 'reconciled_at' => null]);
        (new PaymentMatcher())->suggest([$movement]);
        $movement->save();
    }

    /** La CLABE, el RFC y el nombre con que pagó quedan ligados al cliente. */
    private function learn(BankMovement $movement, int $clientId, ?int $profileId = null): void
    {
        $keys = array_filter([
            'account' => $movement->counterparty_account,
            'rfc'     => $movement->counterparty_rfc,
            'name'    => implode(' ', PaymentMatcher::tokens($movement->counterparty_name)) ?: null,
        ]);
        foreach ($keys as $kind => $value) {
            ClientBankIdentifier::updateOrCreate(['kind' => $kind, 'value' => $value], ['client_id' => $clientId, 'billing_profile_id' => $profileId]);
        }
    }
}
