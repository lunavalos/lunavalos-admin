<?php

namespace App\Actions\Payments;

use App\Models\ClientBillingProfile;
use App\Models\ClientPayment;
use App\Models\Contract;
use App\Models\Invoice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reparte cada pago programado de un contrato en uno por razón social del
 * cliente, según la parte de cada una (p. ej. 23,000 = 7,000 + 7,000 + 7,000
 * + 2,000). Así cada razón social lleva su propio CFDI, su depósito empata
 * 1 a 1 y en Por cobrar se ve cuál no ha pagado.
 *
 * Solo toca pagos programados, sin razón social, sin CFDI vigente y sin
 * depósito ligado. Si las partes suman exactamente el pago, se usan tal cual;
 * si no (un anticipo distinto, por ejemplo), se reparte en proporción a ellas
 * y el redondeo va a la última.
 */
class SplitPaymentsByBillingProfile
{
    /** @return array{split:int, created:int} */
    public function split(Contract $contract): array
    {
        $profiles = ClientBillingProfile::where('client_id', $contract->client_id)
            ->where('is_active', true)->where('share_amount', '>', 0)->orderBy('id')->get();
        if ($profiles->count() < 2) {
            throw new \DomainException('Para repartir se necesitan al menos dos razones sociales activas con su parte de la mensualidad.');
        }

        $payments = $this->splittable($contract);
        if ($payments->isEmpty()) {
            throw new \DomainException('No hay pagos programados que repartir (los ya facturados, conciliados o repartidos no se tocan).');
        }

        return DB::transaction(function () use ($payments, $profiles) {
            $created = 0;
            foreach ($payments as $payment) {
                $parts = self::parts((int) round((float) $payment->amount * 100), $profiles);
                $concept = $payment->concept;

                foreach ($profiles->values() as $i => $profile) {
                    $data = [
                        'billing_profile_id' => $profile->id,
                        'amount'             => $parts[$i] / 100,
                        'concept'            => mb_substr("{$concept} — {$profile->name}", 0, 255),
                    ];
                    if ($i === 0) {
                        $payment->update($data);
                    } else {
                        // Los valores tal como están guardados: la fecha copiada por
                        // el cast cambiaría de formato y dejaría de agrupar con su pago.
                        ClientPayment::create(array_merge(array_intersect_key($payment->getRawOriginal(), array_flip([
                            'client_id', 'contract_id', 'quote_id', 'type', 'status', 'currency', 'exchange_rate', 'due_date', 'installment_number',
                        ])), $data, ['notes' => "Repartido del pago #{$payment->id}."]));
                        $created++;
                    }
                }
            }

            return ['split' => $payments->count(), 'created' => $created];
        });
    }

    /** Vuelve a juntar en un solo pago lo que se repartió y sigue programado. */
    public function merge(Contract $contract): int
    {
        $groups = ClientPayment::where('contract_id', $contract->id)
            ->where('status', 'programado')->whereNotNull('billing_profile_id')
            ->whereDoesntHave('bankMovements')
            ->whereNotIn('id', Invoice::where('status', 'issued')->whereNotNull('client_payment_id')->pluck('client_payment_id'))
            ->orderBy('id')->get()
            ->groupBy(fn ($p) => implode('|', [$p->type, $p->due_date?->toDateString(), $p->installment_number]));

        return DB::transaction(function () use ($groups) {
            $merged = 0;
            foreach ($groups as $rows) {
                $keep = $rows->first();
                $keep->update([
                    'billing_profile_id' => null,
                    'amount'             => round($rows->sum(fn ($p) => (float) $p->amount), 2),
                    'concept'            => preg_replace('/ — [^—]+$/u', '', (string) $keep->concept),
                ]);
                $rows->slice(1)->each->delete();
                $merged++;
            }

            return $merged;
        });
    }

    /**
     * Vuelve a repartir los pagos pendientes con las partes actuales: junta
     * lo repartido y lo reparte otra vez. Con menos de dos razones sociales
     * activas solo junta.
     *
     * @return array{merged:int, split:int}
     */
    public function resplit(Contract $contract): array
    {
        $merged = $this->merge($contract);
        $active = ClientBillingProfile::where('client_id', $contract->client_id)->where('is_active', true)->where('share_amount', '>', 0)->count();
        if ($active < 2 || $this->splittable($contract)->isEmpty()) {
            return ['merged' => $merged, 'split' => 0];
        }

        return ['merged' => $merged, 'split' => $this->split($contract)['split']];
    }

    /** @return Collection<int, ClientPayment> */
    public function splittable(Contract $contract): Collection
    {
        return ClientPayment::where('contract_id', $contract->id)
            ->where('status', 'programado')->whereNull('billing_profile_id')
            ->whereDoesntHave('bankMovements')
            ->whereNotIn('id', Invoice::where('status', 'issued')->whereNotNull('client_payment_id')->pluck('client_payment_id'))
            ->orderBy('due_date')->get();
    }

    /** Centavos de cada parte; suman exactamente el pago. @return int[] */
    public static function parts(int $amountCents, Collection $profiles): array
    {
        $shares = $profiles->map(fn ($p) => (int) round((float) $p->share_amount * 100))->values()->all();
        $sum = array_sum($shares);
        if ($sum === $amountCents) {
            return $shares;
        }
        $parts = array_map(fn ($s) => (int) floor($amountCents * $s / $sum), $shares);
        $parts[count($parts) - 1] += $amountCents - array_sum($parts);

        return $parts;
    }
}
