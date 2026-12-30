<script setup>
import { ref, computed } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';
import BankingTabs from '@/Components/BankingTabs.vue';
import { useMoney } from '@/Composables/useMoney';

const props = defineProps({
    movements:    { type: Array,  default: () => [] },
    openPayments: { type: Array,  default: () => [] },
    outstanding:  { type: Array,  default: () => [] },
    cutoff:       { type: String, default: '' },
    clients:      { type: Array,  default: () => [] },
    accounts:     { type: Array,  default: () => [] },
    imports:      { type: Array,  default: () => [] },
    filters:      { type: Object, default: () => ({}) },
    kpis:         { type: Object, default: () => ({}) },
});

const { fmt } = useMoney();
const f = ref({ bank_account_id: props.filters.bank_account_id || '', import: props.filters.import || '', status: props.filters.status || 'pendiente', q: props.filters.q || '' });
const apply = () => router.get(route('banking.reconcile'), Object.fromEntries(Object.entries(f.value).filter(([, v]) => v !== '')), { preserveScroll: true, preserveState: true });

const statuses = [
    { key: 'pendiente', label: 'Por conciliar' },
    { key: 'conciliado', label: 'Conciliados' },
    { key: 'ignorado', label: 'Apartados' },
    { key: 'todos', label: 'Todos' },
];
const setStatus = (s) => { f.value.status = s; apply(); };

const post = (name, id, data = {}) => router.post(route(name, id), data, { preserveScroll: true });

// Confirmar de un jalón los que traen pago propuesto.
const suggested = computed(() => props.movements.filter(m => m.status === 'pendiente' && m.suggested_payment));
const confirmAllSuggested = () => {
    if (!window.confirm(`¿Confirmar ${suggested.value.length} depósitos con su pago propuesto? Revisa antes los que dicen «Solo coincide el monto».`)) return;
    router.post(route('banking.movements.confirm-suggested'), { movement_ids: suggested.value.map(m => m.id) }, { preserveScroll: true });
};

// --- Asignar manualmente ---
const assigning = ref(null);
const assignClient = ref('');
const assignPayments = ref([]);
const newConcept = ref('');
const clientPayments = computed(() => props.openPayments.filter(p => String(p.client_id) === String(assignClient.value)));
const selectedTotal = computed(() => clientPayments.value.filter(p => assignPayments.value.includes(p.id)).reduce((s, p) => s + p.amount, 0));

const openAssign = (m) => {
    assigning.value = m;
    assignClient.value = m.client?.id ?? m.suggested_payment?.client_id ?? '';
    assignPayments.value = m.suggested_payment ? [m.suggested_payment.id] : [];
    newConcept.value = '';
};
const onClientChange = () => { assignPayments.value = []; };
const saveAssign = () => {
    const m = assigning.value;
    router.post(route('banking.movements.confirm', m.id), {
        payment_ids: assignPayments.value,
        client_id: assignClient.value || null,
        concept: newConcept.value || null,
    }, { preserveScroll: true, onSuccess: () => { assigning.value = null; } });
};

const undo = (m) => {
    if (!window.confirm('¿Deshacer esta conciliación? Los pagos vuelven a quedar pendientes de cobro.')) return;
    post('banking.movements.undo', m.id);
};

const expanded = ref({});
const statusBadge = (s) => ({
    pendiente: 'bg-amber-100 text-amber-800',
    conciliado: 'bg-emerald-100 text-emerald-800',
    ignorado: 'bg-gray-100 text-gray-600',
}[s]);
</script>

<template>
    <Head title="Conciliación bancaria" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between flex-wrap gap-3">
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">Conciliación de cobranza</h2>
                <BankingTabs />
            </div>
        </template>

        <div class="py-8">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">

                <p v-if="$page.props.errors.movement" class="text-sm text-rose-700 bg-rose-50 rounded p-3">{{ $page.props.errors.movement }}</p>

                <!-- KPIs -->
                <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">Depósitos por conciliar</p>
                        <p class="text-2xl font-bold text-gray-800 mt-1">{{ kpis.pending_count }}</p>
                        <p class="text-xs text-gray-500">{{ fmt(kpis.pending_total) }}</p>
                    </div>
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">Con pago propuesto</p>
                        <p class="text-2xl font-bold text-[#264ab3] mt-1">{{ kpis.suggested_count }}</p>
                    </div>
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">Clientes que faltan de pagar</p>
                        <p class="text-2xl font-bold text-rose-600 mt-1">{{ kpis.outstanding_clients }}</p>
                        <p class="text-xs text-gray-500">vencido al {{ cutoff }}</p>
                    </div>
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">Monto que falta</p>
                        <p class="text-2xl font-bold text-rose-600 mt-1">{{ fmt(kpis.outstanding_total) }}</p>
                    </div>
                </div>

                <!-- Filtros -->
                <div class="bg-white rounded-lg shadow p-4 flex flex-wrap gap-3 items-end">
                    <div class="flex gap-2">
                        <button v-for="s in statuses" :key="s.key" @click="setStatus(s.key)"
                            :class="['px-3 py-1.5 rounded border text-sm', f.status === s.key ? 'bg-[#264ab3] text-white border-[#264ab3]' : 'text-gray-600 border-gray-300 hover:bg-gray-50']">
                            {{ s.label }}
                        </button>
                    </div>
                    <select v-model="f.bank_account_id" @change="apply" class="rounded border-gray-300 text-sm">
                        <option value="">Todas las cuentas</option>
                        <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.fiscal_entity?.name }} · {{ a.alias }}</option>
                    </select>
                    <select v-model="f.import" @change="apply" class="rounded border-gray-300 text-sm">
                        <option value="">Todos los estados de cuenta</option>
                        <option v-for="i in imports" :key="i.id" :value="i.id">{{ i.bank_account?.alias }} · {{ i.period_start }} – {{ i.period_end }}</option>
                    </select>
                    <input v-model="f.q" @keyup.enter="apply" placeholder="Buscar ordenante, cliente, concepto…" class="rounded border-gray-300 text-sm flex-1 min-w-[200px]" />
                    <button v-if="suggested.length" @click="confirmAllSuggested" class="px-3 py-1.5 rounded bg-emerald-600 text-white text-sm">
                        Confirmar {{ suggested.length }} propuestos
                    </button>
                </div>

                <div class="grid lg:grid-cols-3 gap-6">
                    <!-- Depósitos -->
                    <div class="lg:col-span-2 bg-white rounded-lg shadow">
                        <div class="p-4 border-b">
                            <h3 class="font-semibold text-gray-800">Depósitos del banco</h3>
                        </div>
                        <div v-if="!movements.length" class="p-6 text-sm text-gray-500">No hay depósitos con este filtro.</div>
                        <ul class="divide-y">
                            <li v-for="m in movements" :key="m.id" class="p-4">
                                <div class="flex items-start justify-between gap-4">
                                    <div class="min-w-0">
                                        <p class="text-sm">
                                            <span class="font-semibold text-gray-800">{{ fmt(m.amount) }}</span>
                                            <span class="text-gray-500"> · {{ m.date }}</span>
                                            <span :class="['ml-2 text-xs px-2 py-0.5 rounded', statusBadge(m.status)]">{{ m.status }}</span>
                                        </p>
                                        <p class="text-sm text-gray-700 truncate">{{ m.counterparty_name || 'Ordenante no identificado' }}</p>
                                        <button @click="expanded[m.id] = !expanded[m.id]" class="text-xs text-gray-400 hover:text-gray-600">
                                            {{ expanded[m.id] ? 'ocultar detalle' : 'ver concepto del banco' }}
                                        </button>
                                        <p v-if="expanded[m.id]" class="text-xs text-gray-500 mt-1 break-words">{{ m.description }} <span class="block">{{ m.account }}</span></p>

                                        <!-- Propuesta -->
                                        <div v-if="m.status === 'pendiente'" class="mt-2 text-sm">
                                            <div v-if="m.suggested_payment" class="rounded bg-blue-50 px-3 py-2">
                                                <p class="text-gray-800"><strong>{{ m.client?.name }}</strong> · {{ m.suggested_payment.concept }}
                                                    <span class="text-gray-500">({{ fmt(m.suggested_payment.amount, m.suggested_payment.currency) }}, vence {{ m.suggested_payment.due_date || '—' }})</span></p>
                                                <p class="text-xs" :class="m.suggestion_reason?.startsWith('Solo') ? 'text-amber-700' : 'text-blue-700'">{{ m.suggestion_reason }}</p>
                                            </div>
                                            <div v-else-if="m.client" class="rounded bg-gray-50 px-3 py-2">
                                                <p><strong>{{ m.client.name }}</strong></p>
                                                <p class="text-xs text-gray-500">{{ m.suggestion_reason }}</p>
                                            </div>
                                            <p v-else class="text-xs text-gray-400">{{ m.suggestion_reason || 'Sin cliente reconocido' }}</p>
                                        </div>

                                        <!-- Conciliado -->
                                        <div v-if="m.status === 'conciliado'" class="mt-2 text-sm rounded bg-emerald-50 px-3 py-2">
                                            <p><strong>{{ m.client?.name }}</strong></p>
                                            <p v-for="p in m.payments" :key="p.id" class="text-xs text-gray-600">✓ {{ p.concept }} · {{ fmt(p.amount, p.currency) }} ({{ p.status }})</p>
                                            <p class="text-xs text-gray-400">por {{ m.reconciled_by }} · {{ m.reconciled_at }}</p>
                                        </div>
                                    </div>

                                    <div class="flex flex-col items-end gap-1 shrink-0 text-sm">
                                        <template v-if="m.status === 'pendiente'">
                                            <button v-if="m.suggested_payment" @click="post('banking.movements.confirm', m.id, { payment_ids: [m.suggested_payment.id] })"
                                                class="px-3 py-1 rounded bg-emerald-600 text-white">Confirmar</button>
                                            <button @click="openAssign(m)" class="px-3 py-1 rounded border border-gray-300 text-gray-700">
                                                {{ m.suggested_payment ? 'Cambiar' : 'Asignar' }}
                                            </button>
                                            <button @click="post('banking.movements.ignore', m.id)" class="text-xs text-gray-400 hover:text-gray-600" title="Traspaso propio, préstamo, etc.">No es cobranza</button>
                                        </template>
                                        <button v-else-if="m.status === 'conciliado'" @click="undo(m)" class="text-xs text-rose-600 hover:underline">Deshacer</button>
                                        <button v-else @click="post('banking.movements.restore', m.id)" class="text-xs text-[#264ab3] hover:underline">Regresar a pendientes</button>
                                    </div>
                                </div>
                            </li>
                        </ul>
                    </div>

                    <!-- Faltan de pagar -->
                    <div class="bg-white rounded-lg shadow">
                        <div class="p-4 border-b">
                            <h3 class="font-semibold text-gray-800">Faltan de pagar</h3>
                            <p class="text-xs text-gray-500">Pagos programados vencidos al {{ cutoff }} sin depósito conciliado.</p>
                        </div>
                        <div v-if="!outstanding.length" class="p-6 text-sm text-emerald-700">Nadie debe al corte. 🎉</div>
                        <ul class="divide-y">
                            <li v-for="o in outstanding" :key="o.client_id" class="p-4">
                                <div class="flex justify-between gap-2">
                                    <p class="font-medium text-gray-800 text-sm">{{ o.client }}</p>
                                    <p class="text-sm font-semibold text-rose-600">{{ fmt(o.total) }}</p>
                                </div>
                                <p class="text-xs text-gray-500">
                                    {{ o.count }} {{ o.count === 1 ? 'pago' : 'pagos' }} · el más viejo venció {{ o.oldest_due }} ({{ o.days_overdue }} días)
                                </p>
                                <p v-if="o.has_proposal" class="text-xs text-blue-700 mt-1">Hay un depósito propuesto: confírmalo a la izquierda.</p>
                                <ul class="mt-1">
                                    <li v-for="p in o.payments" :key="p.id" class="text-xs text-gray-500">· {{ p.concept }} — {{ fmt(p.amount, p.currency) }} ({{ p.due_date }})</li>
                                </ul>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal asignar -->
        <Modal :show="!!assigning" @close="assigning = null" max-width="2xl">
            <div v-if="assigning" class="p-6 space-y-4">
                <div>
                    <h3 class="font-semibold text-lg">Asignar depósito de {{ fmt(assigning.amount) }}</h3>
                    <p class="text-sm text-gray-500">{{ assigning.date }} · {{ assigning.counterparty_name || assigning.description.slice(0, 80) }}</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Cliente</label>
                    <select v-model="assignClient" @change="onClientChange" class="mt-1 w-full rounded border-gray-300 text-sm">
                        <option value="">Escoge el cliente…</option>
                        <option v-for="c in clients" :key="c.id" :value="c.id">{{ c.business_name }}</option>
                    </select>
                </div>
                <div v-if="assignClient">
                    <p class="text-xs font-medium text-gray-600">¿Qué pagos cubre? (puedes marcar varios)</p>
                    <div v-if="clientPayments.length" class="mt-2 max-h-64 overflow-y-auto border rounded divide-y">
                        <label v-for="p in clientPayments" :key="p.id" class="flex items-center gap-3 px-3 py-2 text-sm hover:bg-gray-50">
                            <input type="checkbox" :value="p.id" v-model="assignPayments" class="rounded" />
                            <span class="flex-1">{{ p.concept }} <span class="text-gray-400">{{ p.contract }}</span></span>
                            <span class="text-gray-500">vence {{ p.due_date || '—' }}</span>
                            <span class="font-medium">{{ fmt(p.amount, p.currency) }}</span>
                        </label>
                    </div>
                    <p v-else class="mt-2 text-sm text-gray-500">Este cliente no tiene pagos pendientes de cobro.</p>
                    <p v-if="assignPayments.length" class="mt-2 text-xs" :class="Math.abs(selectedTotal - assigning.amount) < 0.01 ? 'text-emerald-700' : 'text-amber-700'">
                        Seleccionado: {{ fmt(selectedTotal) }} · depósito: {{ fmt(assigning.amount) }}
                        <span v-if="Math.abs(selectedTotal - assigning.amount) >= 0.01">(diferencia {{ fmt(assigning.amount - selectedTotal) }})</span>
                    </p>
                    <div v-if="!assignPayments.length" class="mt-3">
                        <label class="block text-xs font-medium text-gray-600">Sin pago programado: se registrará un pago nuevo por el monto del depósito</label>
                        <input v-model="newConcept" placeholder="Concepto (ej. Diseño de logo)" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    </div>
                </div>
                <div class="flex justify-end gap-2">
                    <button @click="assigning = null" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button @click="saveAssign" :disabled="!assignClient" class="px-4 py-2 rounded bg-emerald-600 text-white text-sm disabled:opacity-40">
                        Confirmar conciliación
                    </button>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
