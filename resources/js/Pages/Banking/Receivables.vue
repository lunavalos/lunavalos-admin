<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import BankingTabs from '@/Components/BankingTabs.vue';
import { useMoney } from '@/Composables/useMoney';

const props = defineProps({
    clients:     { type: Array,  default: () => [] },
    totals:      { type: Object, default: () => ({}) },
    complements: { type: Array,  default: () => [] },
    entities:    { type: Array,  default: () => [] },
    filters:     { type: Object, default: () => ({}) },
    today:       { type: String, default: '' },
});

const { fmt } = useMoney();
const entity = ref(props.filters.fiscal_entity_id || '');
const apply = () => router.get(route('banking.receivables'), entity.value ? { fiscal_entity_id: entity.value } : {}, { preserveState: true, preserveScroll: true });

const buckets = [
    { key: 'por_vencer', label: 'Por vencer (30 días)', cls: 'text-gray-700' },
    { key: 'd1_30',      label: '1–30 días',            cls: 'text-amber-600' },
    { key: 'd31_60',     label: '31–60 días',           cls: 'text-orange-600' },
    { key: 'd61_90',     label: '61–90 días',           cls: 'text-rose-600' },
    { key: 'd90',        label: '+90 días',             cls: 'text-rose-800' },
];
const open = ref({});
</script>

<template>
    <Head title="Cuentas por cobrar" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between flex-wrap gap-3">
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">Cuentas por cobrar</h2>
                <BankingTabs />
            </div>
        </template>

        <div class="py-8">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">

                <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">Por cobrar</p>
                        <p class="text-2xl font-bold text-gray-800 mt-1">{{ fmt(totals.all) }}</p>
                        <p class="text-xs text-gray-500">{{ clients.length }} clientes</p>
                    </div>
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">Vencido</p>
                        <p class="text-2xl font-bold text-rose-600 mt-1">{{ fmt(totals.overdue) }}</p>
                    </div>
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">Programado a futuro</p>
                        <p class="text-2xl font-bold text-gray-500 mt-1">{{ fmt(totals.future) }}</p>
                        <p class="text-xs text-gray-500">vence en más de 30 días</p>
                    </div>
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">Complementos por emitir</p>
                        <p class="text-2xl font-bold text-purple-700 mt-1">{{ complements.length }}</p>
                    </div>
                </div>

                <div class="bg-white rounded-lg shadow p-4 flex flex-wrap items-center gap-4">
                    <select v-model="entity" @change="apply" class="rounded border-gray-300 text-sm">
                        <option value="">Todos los emisores</option>
                        <option v-for="e in entities" :key="e.id" :value="e.id">{{ e.name }}</option>
                    </select>
                    <div class="flex flex-wrap gap-4 text-sm">
                        <span v-for="b in buckets" :key="b.key"><span class="text-gray-500">{{ b.label }}:</span> <strong :class="b.cls">{{ fmt(totals[b.key]) }}</strong></span>
                    </div>
                    <p class="text-xs text-gray-400 w-full">Montos con IVA y retenciones, como se esperan en el banco. Las facturas cuentan por su total timbrado; los pagos sin factura, según el emisor del cliente.</p>
                </div>

                <!-- Complementos por emitir -->
                <div v-if="complements.length" class="bg-purple-50 border border-purple-200 rounded-lg p-4">
                    <h3 class="font-semibold text-purple-900 text-sm">Facturas PPD ya cobradas: falta su complemento de pago</h3>
                    <ul class="mt-2 text-sm divide-y divide-purple-100">
                        <li v-for="c in complements" :key="c.invoice_id" class="py-1.5 flex justify-between gap-3">
                            <span>{{ c.client }} · {{ c.folio }} · cobrado el {{ c.paid_at }} · {{ fmt(c.amount) }}</span>
                            <Link v-if="c.contract_id" :href="route('payments.contract.show', c.contract_id)" class="text-purple-700 font-semibold hover:underline">Emitir →</Link>
                        </li>
                    </ul>
                </div>

                <!-- Por cliente -->
                <div class="bg-white rounded-lg shadow overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                            <tr>
                                <th class="px-4 py-2 text-left">Cliente</th>
                                <th v-for="b in buckets" :key="b.key" class="px-3 py-2 text-right">{{ b.label }}</th>
                                <th class="px-4 py-2 text-right">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="c in clients" :key="c.client_id">
                                <tr class="border-t hover:bg-gray-50 cursor-pointer" @click="open[c.client_id] = !open[c.client_id]">
                                    <td class="px-4 py-2">
                                        <span class="font-medium text-gray-800">{{ c.client }}</span>
                                        <span v-if="c.max_days > 0" class="ml-2 text-xs text-rose-600">{{ c.max_days }} días</span>
                                        <span v-if="c.by_billing.length" class="block text-xs text-gray-500">
                                            <span v-for="b in c.by_billing" :key="b.name" class="mr-3" :class="b.overdue ? 'text-rose-600' : ''">{{ b.name }}: {{ fmt(b.total) }}</span>
                                        </span>
                                    </td>
                                    <td v-for="b in buckets" :key="b.key" class="px-3 py-2 text-right" :class="c.buckets[b.key] ? b.cls : 'text-gray-300'">
                                        {{ c.buckets[b.key] ? fmt(c.buckets[b.key]) : '—' }}
                                    </td>
                                    <td class="px-4 py-2 text-right font-semibold">{{ fmt(c.total) }}</td>
                                </tr>
                                <tr v-if="open[c.client_id]" class="bg-gray-50">
                                    <td :colspan="buckets.length + 2" class="px-6 py-2">
                                        <table class="w-full text-xs">
                                            <tr v-for="(i, k) in c.items" :key="k" class="border-t border-gray-200">
                                                <td class="py-1">{{ i.due_date || 'sin fecha' }}</td>
                                                <td>{{ i.concept }}</td>
                                                <td class="text-gray-500"><strong v-if="i.billing" class="text-gray-700">{{ i.billing }} · </strong>{{ i.reference }}<span v-if="i.entity"> · {{ i.entity }}</span></td>
                                                <td class="text-amber-700">{{ i.note }}</td>
                                                <td class="text-right">{{ fmt(i.amount) }}</td>
                                                <td class="text-right pl-3">
                                                    <Link v-if="i.contract_id" :href="route('payments.contract.show', i.contract_id)" class="text-[#264ab3] hover:underline">{{ i.contract || 'contrato' }}</Link>
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </template>
                            <tr v-if="!clients.length"><td :colspan="buckets.length + 2" class="px-4 py-8 text-center text-emerald-700">Nadie debe nada con este filtro.</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
