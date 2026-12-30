<?php

namespace App\Actions\Payments;

use App\Models\ClientBankIdentifier;
use App\Models\ClientBillingProfile;
use App\Models\ClientPayment;
use Illuminate\Support\Facades\DB;

/**
 * Elimina una razón social de un cliente y decide qué pasa con sus pagos
 * pendientes (programados, sin CFDI ni depósito):
 *
 *  - `move`:   pasan a otra de sus razones sociales. Si esa ya tiene pago del
 *              mismo mes (mismo vencimiento, tipo y número), se suman a él;
 *              si no, el pago cambia de empresa.
 *  - `delete`: se quitan de la cobranza (la empresa dejó de pagar su parte).
 *
 * Lo ya facturado o cobrado no se toca y sigue diciendo a qué empresa fue:
 * la razón social se borra de forma lógica.
 */
class RemoveBillingProfile
{
    /** @return array{moved:int, merged:int, deleted:int, kept:int} */
    public function __invoke(ClientBillingProfile $profile, string $mode, ?ClientBillingProfile $target = null): array
    {
        if (! in_array($mode, ['move', 'delete'], true)) {
            throw new \DomainException('Escoge qué hacer con sus pagos pendientes.');
        }
        $pending = $profile->pendingPayments()->get();

        if ($pending->isNotEmpty() && $mode === 'move') {
            if (! $target || $target->id === $profile->id || $target->client_id !== $profile->client_id) {
                throw new \DomainException('Escoge a qué otra razón social de este cliente pasan sus pagos.');
            }
            if (! $target->is_active) {
                throw new \DomainException("«{$target->name}» está desactivada; actívala o escoge otra.");
            }
        }

        return DB::transaction(function () use ($profile, $mode, $target, $pending) {
            $result = ['moved' => 0, 'merged' => 0, 'deleted' => 0, 'kept' => $profile->payments()->count() - $pending->count()];

            foreach ($pending as $payment) {
                if ($mode === 'delete') {
                    $payment->delete();
                    $result['deleted']++;
                    continue;
                }

                $sibling = $target->pendingPayments()
                    ->where('contract_id', $payment->contract_id)
                    ->where('type', $payment->type)
                    ->where('due_date', $payment->getRawOriginal('due_date'))
                    ->where('installment_number', $payment->installment_number)
                    ->first();

                if ($sibling) {
                    $sibling->update(['amount' => round((float) $sibling->amount + (float) $payment->amount, 2)]);
                    $payment->delete();
                    $result['merged']++;
                } else {
                    $payment->update([
                        'billing_profile_id' => $target->id,
                        'concept'            => preg_replace('/ — [^—]+$/u', '', (string) $payment->concept) . " — {$target->name}",
                    ]);
                    $result['moved']++;
                }
            }

            // Lo que el banco aprendió de ella sigue identificando al cliente.
            ClientBankIdentifier::where('billing_profile_id', $profile->id)->update(['billing_profile_id' => null]);
            $profile->delete();

            return $result;
        });
    }
}
