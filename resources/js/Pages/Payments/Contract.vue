<script setup>
import { useMoney } from '@/Composables/useMoney';
import { ref, computed } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';

const props = defineProps({
    contract:       { type: Object, required: true },
    payments:       { type: Array,  default: () => [] },
    invoices:       { type: Array,  default: () => [] },
    totals:         { type: Object, default: () => ({}) },
    paymentMethods: { type: Array,  default: () => [] },
    types:          { type: Array,  default: () => [] },
    issuers:        { type: Array,  default: () => [] },
    billingProfiles: { type: Array, default: () => [] },
    splittable:     { type: Number, default: 0 },
    satRegimes:     { type: Object, default: () => ({}) },
    cfdiUses:       { type: Object, default: () => ({}) },
});

const { fmt: _fmtMoney } = useMoney();
const fmtMoney = (n, c) => _fmtMoney(n, c);
const fmtDate  = (d) => d ? new Date(d + 'T00:00:00').toLocaleDateString('es-MX', { day: 'numeric', month: 'short', year: 'numeric' }) : '—';

const statusColors = {
    programado: 'bg-amber-100 text-amber-800',
    registrado: 'bg-blue-100 text-blue-800',
    conciliado: 'bg-emerald-100 text-emerald-800',
    facturado:  'bg-purple-100 text-purple-800',
    cancelado:  'bg-gray-200 text-gray-600',
};

const methodLabel = (m) => ({
    efectivo: 'Efectivo',
    cheque: 'Cheque',
    transferencia: 'Transferencia',
    tarjeta: 'Tarjeta',
}[m] || m || '—');

// Invoice por payment_id (para mostrar UUID en el mismo row).
const invoiceByPaymentId = computed(() => {
    const map = {};
    // Un intento con error no bloquea reintentar; si hay uno vigente, ese manda.
    for (const inv of props.invoices) {
        if (!inv.client_payment_id || inv.status === 'error') continue;
        const prev = map[inv.client_payment_id];
        if (!prev || inv.status === 'issued') map[inv.client_payment_id] = inv;
    }
    return map;
});

// ----- Modal Registrar Pago -----
const showCreate = ref(false);
const createForm = useForm({
    client_id:      props.contract.client?.id ?? '',
    contract_id:    props.contract.id,
    type:           'pago_unico',
    concept:        '',
    amount:         '',
    currency:       'MXN',
    payment_method: 'transferencia',
    reference:      '',
    paid_at:        new Date().toISOString().slice(0, 10),
    evidence_file:  null,
    notes:          '',
});

const openCreate = () => {
    createForm.reset();
    createForm.client_id      = props.contract.client?.id ?? '';
    createForm.contract_id    = props.contract.id;
    createForm.payment_method = 'transferencia';
    createForm.type           = 'pago_unico';
    createForm.paid_at        = new Date().toISOString().slice(0, 10);
    showCreate.value = true;
};

const submitCreate = () => {
    createForm.post(route('payments.store'), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => { showCreate.value = false; },
    });
};

// ----- Modal Cobrar (settle programado) -----
const settleTarget = ref(null);
const settleForm = useForm({
    amount:         '',
    payment_method: 'transferencia',
    reference:      '',
    paid_at:        new Date().toISOString().slice(0, 10),
    evidence_file:  null,
    notes:          '',
});

const openSettle = (p) => {
    settleTarget.value = p;
    settleForm.reset();
    settleForm.amount         = p.amount;
    settleForm.payment_method = 'transferencia';
    settleForm.paid_at        = new Date().toISOString().slice(0, 10);
};

const submitSettle = () => {
    settleForm.post(route('payments.settle', settleTarget.value.id), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => { settleTarget.value = null; },
    });
};

const cancelPayment = (p) => {
    if (! confirm(`¿Cancelar pago «${p.concept}»?`)) return;
    router.post(route('payments.cancel', p.id), {}, { preserveScroll: true });
};

// El CFDI sólo se permite cuando el contrato/pago está en MXN. Facturama
// opera únicamente en MXN; las cobranzas en USD u otras divisas se manejan
// con el recibo de pago / solicitud de cobro.
const canInvoice = (p) => {
    const cur = (p?.currency || props.contract.currency || 'MXN').toUpperCase();
    if (cur !== 'MXN') return false;
    return ['programado', 'registrado', 'conciliado'].includes(p.status);
};

// ----- Modal Facturar (multiemisor) -----
// El monto del pago es el subtotal: encima va IVA 16 % y, si el cliente es
// persona moral, las retenciones del régimen del emisor. Misma regla que
// App\Services\Facturama\CfdiTaxes (el servidor recalcula al timbrar).
const invoiceTarget = ref(null);
const invoiceIssuer = ref('');
const invoiceMethod = ref('PUE');
const issueInvoice = (p) => {
    if (! canInvoice(p)) return;
    invoiceTarget.value = p;
    invoiceMethod.value = 'PUE';
    invoiceIssuer.value = props.contract.client?.fiscal_entity_id ?? (props.issuers.length === 1 ? props.issuers[0].id : '');
};
const selectedIssuer = computed(() => props.issuers.find(i => i.id === invoiceIssuer.value) || null);
const invoiceTaxes = computed(() => {
    const p = invoiceTarget.value;
    if (!p) return null;
    const sub = Math.round(Number(p.amount) * 100);
    const iva = Math.round(sub * 0.16);
    // El receptor es la razón social del pago si tiene una; si no, el cliente.
    const moral = (p.billing_profile?.rfc || props.contract.client?.rfc || '').trim().length === 12;
    const regime = selectedIssuer.value?.tax_regime;
    let isr = 0, ivaRet = 0;
    if (moral && regime === '626') isr = Math.round(sub * 0.0125);
    if (moral && regime === '612') { isr = Math.round(sub * 0.10); ivaRet = Math.round(sub * 0.106667); }
    return { sub: sub / 100, iva: iva / 100, isr: isr / 100, ivaRet: ivaRet / 100, total: (sub + iva - isr - ivaRet) / 100 };
});
const issuerProblem = computed(() => {
    const i = selectedIssuer.value;
    if (!i) return 'Escoge con qué RFC se factura.';
    if (!i.csd_uploaded_at) return `«${i.name}» todavía no sube su CSD a Facturama (Bancos → Emisores).`;
    if (!i.tax_zip_code) return `Falta el código postal fiscal de «${i.name}».`;
    return null;
});
const issuing = ref(false);
const submitInvoice = () => {
    const p = invoiceTarget.value;
    issuing.value = true;
    router.post(route('invoices.issueForPayment', p.id), { fiscal_entity_id: invoiceIssuer.value, payment_method: invoiceMethod.value }, {
        preserveScroll: true,
        onSuccess: () => { invoiceTarget.value = null; },
        onFinish: () => { issuing.value = false; },
    });
};

// ----- Modal Complemento de pago (REP) -----
const paymentForms = { '03': 'Transferencia', '01': 'Efectivo', '02': 'Cheque', '04': 'Tarjeta de crédito', '28': 'Tarjeta de débito' };
const complementTarget = ref(null);
const complementForm = useForm({ amount: '', payment_date: '', payment_form: '03' });
const openComplement = (inv) => {
    complementTarget.value = inv;
    const p = inv.complement_proposal || {};
    complementForm.amount = p.amount ?? inv.balance;
    complementForm.payment_date = p.date ?? new Date().toISOString().slice(0, 10);
    complementForm.payment_form = p.form ?? '03';
    complementForm.clearErrors();
};
const submitComplement = () => {
    complementForm.post(route('invoices.complements.store', complementTarget.value.id), {
        preserveScroll: true,
        onSuccess: () => { complementTarget.value = null; },
    });
};
const cancelComplement = (c) => {
    if (!confirm(`¿Cancelar ante el SAT el complemento ${c.series}${c.folio}? La factura vuelve a deber ese monto.`)) return;
    router.post(route('complements.cancel', c.id), {}, { preserveScroll: true });
};

// ----- Razones sociales de facturación -----
const activeProfiles = computed(() => props.billingProfiles.filter(b => b.is_active));
const sharesTotal = computed(() => activeProfiles.value.reduce((s, b) => s + Number(b.share_amount || 0), 0));
const profileModal = ref(false);
const editingProfile = ref(null);
const profileForm = useForm({ name: '', legal_name: '', rfc: '', tax_regime: '601', cfdi_use: 'G03', tax_zip_code: '', email: '', share_amount: '', is_active: true });
const openProfile = (b = null) => {
    editingProfile.value = b;
    profileForm.reset();
    profileForm.clearErrors();
    if (b) Object.keys(profileForm.data()).forEach(k => { profileForm[k] = b[k] ?? ''; });
    profileModal.value = true;
};
const saveProfile = () => {
    const opts = { preserveScroll: true, onSuccess: () => { profileModal.value = false; } };
    editingProfile.value
        ? profileForm.put(route('billing-profiles.update', editingProfile.value.id), opts)
        : profileForm.post(route('billing-profiles.store', props.contract.client.id), opts);
};
const removeProfile = (b) => {
    if (!confirm(`¿Quitar la razón social ${b.name}? Si ya tiene pagos, solo se desactiva.`)) return;
    router.delete(route('billing-profiles.destroy', b.id), { preserveScroll: true });
};
const splitPayments = () => {
    const parts = activeProfiles.value.map(b => `${b.name} ${fmtMoney(b.share_amount)}`).join(' + ');
    if (!confirm(`¿Repartir ${props.splittable} pagos programados en ${activeProfiles.value.length} razones sociales?\n\n${parts}\n\nCada una tendrá su propio pago, su factura y su depósito.`)) return;
    router.post(route('contracts.payments.split', props.contract.id), {}, { preserveScroll: true });
};
const mergePayments = () => {
    if (!confirm('¿Volver a juntar en un solo pago lo repartido que sigue programado (sin factura ni depósito)?')) return;
    router.post(route('contracts.payments.merge', props.contract.id), {}, { preserveScroll: true });
};

// Solicitud de pago / recibo (PDF en la moneda original del pago).
const paymentReceiptUrl = (p) => route('payments.receipt', p.id);
</script>

<template>
    <Head :title="`Pagos: ${contract.contract_number}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-3">
                <Link :href="route('payments.index')" class="text-gray-500 hover:text-indigo-600 text-sm">‹ Cobranza</Link>
                <h2 class="font-semibold text-xl text-gray-800">Pagos: {{ contract.contract_number }}</h2>
            </div>
        </template>

        <div class="py-8">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 grid grid-cols-1 lg:grid-cols-3 gap-6">

                <!-- Columna izquierda -->
                <div class="lg:col-span-2 space-y-6">

                    <!-- Resumen del contrato -->
                    <div class="bg-white rounded-lg shadow p-5">
                        <div class="grid grid-cols-3 gap-4">
                            <div>
                                <p class="text-xs text-gray-500 uppercase">Total contrato</p>
                                <p class="text-xl font-bold text-gray-800">{{ fmtMoney(totals.total) }}</p>
                            </div>
                            <div>
                                <p class="text-xs text-gray-500 uppercase">Cobrado</p>
                                <p class="text-xl font-bold text-emerald-600">{{ fmtMoney(totals.collected) }}</p>
                            </div>
                            <div>
                                <p class="text-xs text-gray-500 uppercase">Saldo pendiente</p>
                                <p class="text-xl font-bold text-rose-600">{{ fmtMoney(totals.pending) }}</p>
                            </div>
                        </div>
                        <div class="mt-4">
                            <div class="bg-gray-200 rounded-full h-2 overflow-hidden">
                                <div class="bg-rose-500 h-2 rounded-full" :style="{ width: Math.min(100, totals.progress) + '%' }"></div>
                            </div>
                            <p class="text-xs text-gray-500 mt-1 text-right">{{ totals.progress }}%</p>
                        </div>
                    </div>

                    <!-- Historial de Pagos -->
                    <div class="bg-white rounded-lg shadow">
                        <div class="flex items-center justify-between p-5 pb-3">
                            <h3 class="font-semibold text-gray-800">Historial de Pagos</h3>
                            <button
                                @click="openCreate"
                                class="bg-amber-500 hover:bg-amber-600 text-white px-4 py-1.5 rounded text-sm font-semibold inline-flex items-center gap-1"
                            >
                                <span class="text-lg leading-none">+</span> Registrar Pago
                            </button>
                        </div>

                        <div class="overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead class="bg-gray-50 text-xs uppercase text-gray-500">
                                    <tr>
                                        <th class="px-4 py-2 text-left">#</th>
                                        <th class="px-4 py-2 text-left">Concepto</th>
                                        <th class="px-4 py-2 text-left">Vence</th>
                                        <th class="px-4 py-2 text-left">Pagado</th>
                                        <th class="px-4 py-2 text-right">Monto</th>
                                        <th class="px-4 py-2 text-left">Método</th>
                                        <th class="px-4 py-2 text-left">Estatus</th>
                                        <th class="px-4 py-2 text-left">CFDI</th>
                                        <th class="px-4 py-2 text-right">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y">
                                    <tr v-if="!payments.length">
                                        <td colspan="9" class="px-4 py-8 text-center text-gray-400">Sin pagos registrados.</td>
                                    </tr>
                                    <tr v-for="(p, idx) in payments" :key="p.id">
                                        <td class="px-4 py-2 text-gray-400">{{ idx + 1 }}</td>
                                        <td class="px-4 py-2">
                                            <div class="font-medium text-gray-800">{{ p.concept }}</div>
                                            <div class="text-xs text-gray-500" v-if="p.reference">Ref: {{ p.reference }}</div>
                                        </td>
                                        <td class="px-4 py-2 text-gray-600">{{ fmtDate(p.due_date) }}</td>
                                        <td class="px-4 py-2 text-gray-600">{{ fmtDate(p.paid_at) }}</td>
                                        <td class="px-4 py-2 text-right font-mono text-emerald-700">{{ fmtMoney(p.amount) }}</td>
                                        <td class="px-4 py-2 text-gray-600">
                                            <span class="inline-block px-2 py-0.5 rounded bg-gray-100 text-xs">{{ methodLabel(p.payment_method) }}</span>
                                        </td>
                                        <td class="px-4 py-2">
                                            <span :class="['inline-block px-2 py-0.5 rounded text-xs font-semibold', statusColors[p.status] || 'bg-gray-100']">
                                                {{ p.status }}
                                            </span>
                                        </td>
                                        <td class="px-4 py-2 text-xs">
                                            <template v-if="invoiceByPaymentId[p.id]">
                                                <div class="font-mono text-purple-700">{{ invoiceByPaymentId[p.id].folio || invoiceByPaymentId[p.id].uuid?.slice(0,8) }}</div>
                                                <div class="flex gap-1 mt-0.5">
                                                    <a v-if="invoiceByPaymentId[p.id].pdf_path"
                                                       :href="route('invoices.download', { invoice: invoiceByPaymentId[p.id].id, type: 'pdf' })"
                                                       class="text-rose-600 hover:underline">PDF</a>
                                                    <a v-if="invoiceByPaymentId[p.id].xml_path"
                                                       :href="route('invoices.download', { invoice: invoiceByPaymentId[p.id].id, type: 'xml' })"
                                                       class="text-blue-600 hover:underline">XML</a>
                                                </div>
                                                <template v-if="invoiceByPaymentId[p.id].payment_method === 'PPD'">
                                                    <div class="mt-1 text-[11px]" :class="invoiceByPaymentId[p.id].balance > 0 ? 'text-amber-700' : 'text-emerald-700'">
                                                        PPD · {{ invoiceByPaymentId[p.id].balance > 0 ? 'saldo ' + fmtMoney(invoiceByPaymentId[p.id].balance) : 'pagada' }}
                                                    </div>
                                                    <div v-for="c in invoiceByPaymentId[p.id].complements" :key="c.id" class="text-[11px] text-gray-600" :class="{ 'line-through': c.status === 'canceled' }">
                                                        REP {{ c.series }}{{ c.folio }} · {{ fmtMoney(c.amount) }}
                                                        <a v-if="c.pdf_path && c.status === 'issued'" :href="route('complements.download', { complement: c.id, type: 'pdf' })" class="text-rose-600 hover:underline">PDF</a>
                                                        <a v-if="c.xml_path && c.status === 'issued'" :href="route('complements.download', { complement: c.id, type: 'xml' })" class="text-blue-600 hover:underline">XML</a>
                                                        <button v-if="c.status === 'issued'" @click="cancelComplement(c)" class="text-gray-400 hover:text-rose-600">cancelar</button>
                                                    </div>
                                                    <button v-if="invoiceByPaymentId[p.id].complement_proposal" @click="openComplement(invoiceByPaymentId[p.id])"
                                                        class="mt-1 text-[11px] font-semibold text-white bg-purple-700 rounded px-2 py-0.5">Emitir complemento</button>
                                                </template>
                                            </template>
                                            <span v-else class="text-gray-400">—</span>
                                        </td>
                                        <td class="px-4 py-2 text-right whitespace-nowrap space-x-2">
                                            <button v-if="p.status === 'programado'"
                                                @click="openSettle(p)"
                                                class="text-emerald-700 hover:underline text-xs font-semibold">Cobrar</button>
                                            <a :href="paymentReceiptUrl(p)" target="_blank"
                                                class="text-amber-700 hover:underline text-xs font-semibold">Solicitud / Recibo</a>
                                            <button v-if="canInvoice(p) && !invoiceByPaymentId[p.id]"
                                                @click="issueInvoice(p)"
                                                class="text-purple-700 hover:underline text-xs font-semibold">Facturar</button>
                                            <a v-if="p.evidence_file_path"
                                                :href="`/storage/${p.evidence_file_path}`" target="_blank"
                                                class="text-indigo-600 hover:underline text-xs">Evidencia</a>
                                            <button v-if="['programado','registrado'].includes(p.status)"
                                                @click="cancelPayment(p)"
                                                class="text-rose-600 hover:underline text-xs">Cancelar</button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Columna derecha (contrato + cliente) -->
                <aside class="space-y-6">
                    <div class="bg-white rounded-lg shadow p-5">
                        <h4 class="font-semibold text-gray-700 uppercase text-xs tracking-wide mb-3">Contrato</h4>
                        <p class="text-sm">Número: <span class="font-mono text-amber-700">{{ contract.contract_number }}</span></p>
                        <p class="text-sm">Estado: <span class="font-semibold">{{ contract.status }}</span></p>
                        <p class="text-sm">Inicio: {{ fmtDate(contract.start_date) }}</p>
                        <p class="text-sm">Fin: {{ fmtDate(contract.end_date) }}</p>
                        <a v-if="contract.pdf_file_path" :href="`/storage/${contract.pdf_file_path}`" target="_blank"
                           class="mt-2 inline-block text-xs text-indigo-600 hover:underline">Descargar PDF</a>
                    </div>

                    <div v-if="contract.client" class="bg-white rounded-lg shadow p-5">
                        <h4 class="font-semibold text-gray-700 uppercase text-xs tracking-wide mb-3">Cliente</h4>
                        <p class="text-base font-semibold text-gray-800">{{ contract.client.business_name }}</p>
                        <p v-if="contract.client.contact_name" class="text-sm text-gray-600">{{ contract.client.contact_name }}</p>
                        <p v-if="contract.client.phone" class="text-sm text-amber-700 mt-2">{{ contract.client.phone }}</p>
                        <p v-if="contract.client.email" class="text-sm text-gray-600">{{ contract.client.email }}</p>
                        <p v-if="contract.client.rfc" class="text-xs text-gray-500 mt-2">RFC: {{ contract.client.rfc }}</p>
                    </div>

                    <!-- Razones sociales que facturan -->
                    <div v-if="contract.client" class="bg-white rounded-lg shadow p-5">
                        <div class="flex items-center justify-between mb-2">
                            <h4 class="font-semibold text-gray-700 uppercase text-xs tracking-wide">Razones sociales que facturan</h4>
                            <button @click="openProfile()" class="text-xs text-[#264ab3] hover:underline">+ Agregar</button>
                        </div>
                        <p v-if="!billingProfiles.length" class="text-xs text-gray-500">
                            Si el cliente paga desde varias empresas (cada una con su factura), agrégalas aquí con su parte de la mensualidad.
                        </p>
                        <ul class="divide-y text-sm">
                            <li v-for="b in billingProfiles" :key="b.id" class="py-1.5" :class="{ 'opacity-50': !b.is_active }">
                                <div class="flex justify-between gap-2">
                                    <span class="font-medium text-gray-800">{{ b.name }}</span>
                                    <span class="text-gray-700">{{ b.share_amount ? fmtMoney(b.share_amount) : '—' }}</span>
                                </div>
                                <p class="text-xs text-gray-500">{{ b.rfc }} · CP {{ b.tax_zip_code }} · {{ b.tax_regime }} · {{ b.cfdi_use }}</p>
                                <div class="text-xs space-x-2">
                                    <button @click="openProfile(b)" class="text-gray-500 hover:underline">Editar</button>
                                    <button @click="removeProfile(b)" class="text-gray-400 hover:text-rose-600">Quitar</button>
                                </div>
                            </li>
                        </ul>
                        <template v-if="activeProfiles.length >= 2">
                            <p class="text-xs mt-2" :class="Math.abs(sharesTotal - contract.monthly_amount) < 0.01 ? 'text-emerald-700' : 'text-amber-700'">
                                Suman {{ fmtMoney(sharesTotal) }} antes de IVA · mensualidad del contrato {{ fmtMoney(contract.monthly_amount) }}
                                <span v-if="Math.abs(sharesTotal - contract.monthly_amount) >= 0.01">(se repartirá en proporción)</span>
                            </p>
                            <button v-if="splittable" @click="splitPayments" class="mt-2 w-full px-3 py-1.5 rounded bg-[#264ab3] text-white text-xs">
                                Repartir {{ splittable }} pagos programados entre las {{ activeProfiles.length }} razones sociales
                            </button>
                            <button @click="mergePayments" class="mt-1 w-full text-xs text-gray-400 hover:text-gray-600">Volver a juntar los pagos repartidos</button>
                        </template>
                        <p v-if="$page.props.errors.split" class="text-xs text-rose-600 mt-2">{{ $page.props.errors.split }}</p>
                    </div>

                    <div class="bg-amber-50 border border-amber-200 rounded-lg p-5 text-center">
                        <p class="text-xs text-amber-800 uppercase tracking-wide">Saldo pendiente</p>
                        <p class="text-2xl font-bold text-amber-700 mt-1">{{ fmtMoney(totals.pending) }}</p>
                    </div>
                </aside>
            </div>
        </div>

        <!-- Modal Registrar Pago -->
        <div v-if="showCreate" class="fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4" @click.self="showCreate = false">
            <div class="bg-white rounded-lg shadow-xl max-w-lg w-full p-6 max-h-[90vh] overflow-y-auto">
                <h3 class="text-lg font-bold mb-4">Registrar pago</h3>
                <form @submit.prevent="submitCreate" class="space-y-3">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Tipo *</label>
                            <select v-model="createForm.type" class="w-full border rounded px-2 py-1.5 text-sm">
                                <option v-for="t in types" :key="t" :value="t">{{ t }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Método *</label>
                            <select v-model="createForm.payment_method" class="w-full border rounded px-2 py-1.5 text-sm">
                                <option v-for="m in paymentMethods" :key="m" :value="m">{{ methodLabel(m) }}</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Concepto *</label>
                        <input v-model="createForm.concept" class="w-full border rounded px-2 py-1.5 text-sm" required />
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Monto *</label>
                            <input v-model="createForm.amount" type="number" step="0.01" min="0.01" class="w-full border rounded px-2 py-1.5 text-sm" required />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Fecha de pago *</label>
                            <input v-model="createForm.paid_at" type="date" class="w-full border rounded px-2 py-1.5 text-sm" required />
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Referencia</label>
                        <input v-model="createForm.reference" class="w-full border rounded px-2 py-1.5 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Evidencia (PDF/imagen)</label>
                        <input type="file" @change="createForm.evidence_file = $event.target.files[0]" class="w-full text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Notas</label>
                        <textarea v-model="createForm.notes" rows="2" class="w-full border rounded px-2 py-1.5 text-sm"></textarea>
                    </div>
                    <div v-if="Object.keys(createForm.errors).length" class="p-2 bg-rose-50 text-rose-800 text-xs rounded">
                        <p v-for="(msg, k) in createForm.errors" :key="k">{{ msg }}</p>
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="showCreate = false" class="px-4 py-1.5 rounded border text-sm">Cancelar</button>
                        <button type="submit" :disabled="createForm.processing" class="px-4 py-1.5 rounded bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold disabled:opacity-50">
                            {{ createForm.processing ? 'Guardando…' : 'Registrar pago' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Modal Cobrar -->
        <div v-if="settleTarget" class="fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4" @click.self="settleTarget = null">
            <div class="bg-white rounded-lg shadow-xl max-w-md w-full p-6">
                <h3 class="text-lg font-bold mb-1">Cobrar mensualidad</h3>
                <p class="text-xs text-gray-500 mb-4">{{ settleTarget.concept }} · Vence {{ fmtDate(settleTarget.due_date) }}</p>
                <form @submit.prevent="submitSettle" class="space-y-3">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Monto</label>
                            <input v-model="settleForm.amount" type="number" step="0.01" min="0.01" class="w-full border rounded px-2 py-1.5 text-sm" />
                        </div>
                        <div>
                            <label class="block text-xs font-semibold text-gray-600 mb-1">Método</label>
                            <select v-model="settleForm.payment_method" class="w-full border rounded px-2 py-1.5 text-sm">
                                <option v-for="m in paymentMethods" :key="m" :value="m">{{ methodLabel(m) }}</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Fecha de pago</label>
                        <input v-model="settleForm.paid_at" type="date" class="w-full border rounded px-2 py-1.5 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Referencia</label>
                        <input v-model="settleForm.reference" class="w-full border rounded px-2 py-1.5 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Evidencia</label>
                        <input type="file" @change="settleForm.evidence_file = $event.target.files[0]" class="w-full text-sm" />
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="settleTarget = null" class="px-4 py-1.5 rounded border text-sm">Cancelar</button>
                        <button type="submit" :disabled="settleForm.processing" class="px-4 py-1.5 rounded bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold disabled:opacity-50">
                            Cobrar
                        </button>
                    </div>
                </form>
            </div>
        </div>
        <!-- Modal Facturar -->
        <Modal :show="!!invoiceTarget" @close="invoiceTarget = null" max-width="lg">
            <div v-if="invoiceTarget" class="p-6 space-y-4">
                <div>
                    <h3 class="font-semibold text-lg">Emitir CFDI</h3>
                    <p class="text-sm text-gray-500">{{ invoiceTarget.concept }} · se factura a
                        <strong>{{ invoiceTarget.billing_profile?.legal_name || contract.client?.legal_name || contract.client?.business_name }}</strong>
                        ({{ invoiceTarget.billing_profile?.rfc || contract.client?.rfc || 'sin RFC' }})</p>
                    <p v-if="invoiceTarget.status === 'programado'" class="text-xs text-amber-700 mt-1">Es por adelantado: el pago quedará facturado y, cuando llegue el depósito, lo concilias.</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Emisor</label>
                    <select v-model="invoiceIssuer" class="mt-1 w-full rounded border-gray-300 text-sm">
                        <option value="">Escoge el RFC con que se factura…</option>
                        <option v-for="i in issuers" :key="i.id" :value="i.id">{{ i.name }} · {{ i.rfc }} ({{ i.tax_regime }})</option>
                    </select>
                    <p v-if="contract.client?.fiscal_entity_id && invoiceIssuer !== contract.client.fiscal_entity_id" class="text-xs text-amber-700 mt-1">No es el emisor predeterminado de este cliente.</p>
                    <p v-if="!issuers.length" class="text-xs text-rose-600 mt-1">No hay emisores dados de alta (Bancos → Emisores).</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Método de pago</label>
                    <select v-model="invoiceMethod" class="mt-1 w-full rounded border-gray-300 text-sm">
                        <option value="PUE">PUE — en una sola exhibición</option>
                        <option value="PPD" :disabled="invoiceTarget.status !== 'programado'">PPD — a crédito (se cobra después, lleva complemento de pago)</option>
                    </select>
                    <p v-if="invoiceMethod === 'PPD'" class="text-xs text-gray-500 mt-1">Cuando llegue el depósito, aquí mismo aparecerá «Emitir complemento».</p>
                </div>
                <table v-if="invoiceTaxes" class="w-full text-sm">
                    <tbody>
                        <tr><td class="py-0.5 text-gray-600">Subtotal</td><td class="text-right">{{ fmtMoney(invoiceTaxes.sub) }}</td></tr>
                        <tr><td class="py-0.5 text-gray-600">IVA 16 %</td><td class="text-right">{{ fmtMoney(invoiceTaxes.iva) }}</td></tr>
                        <tr v-if="invoiceTaxes.ivaRet"><td class="py-0.5 text-gray-600">IVA retenido (2/3)</td><td class="text-right">−{{ fmtMoney(invoiceTaxes.ivaRet) }}</td></tr>
                        <tr v-if="invoiceTaxes.isr"><td class="py-0.5 text-gray-600">ISR retenido ({{ selectedIssuer?.tax_regime === '626' ? '1.25' : '10' }} %)</td><td class="text-right">−{{ fmtMoney(invoiceTaxes.isr) }}</td></tr>
                        <tr class="border-t font-semibold"><td class="py-1">Total a cobrar</td><td class="text-right">{{ fmtMoney(invoiceTaxes.total) }}</td></tr>
                    </tbody>
                </table>
                <p v-if="issuerProblem" class="text-sm text-rose-600">{{ issuerProblem }}</p>
                <p v-if="$page.props.errors.invoice" class="text-sm text-rose-700 bg-rose-50 rounded p-3">{{ $page.props.errors.invoice }}</p>
                <div class="flex justify-end gap-2">
                    <button @click="invoiceTarget = null" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button @click="submitInvoice" :disabled="!!issuerProblem || issuing" class="px-4 py-2 rounded bg-purple-700 text-white text-sm disabled:opacity-40">
                        {{ issuing ? 'Timbrando…' : 'Timbrar CFDI' }}
                    </button>
                </div>
            </div>
        </Modal>
        <!-- Modal Complemento de pago -->
        <Modal :show="!!complementTarget" @close="complementTarget = null" max-width="md">
            <form v-if="complementTarget" @submit.prevent="submitComplement" class="p-6 space-y-3">
                <h3 class="font-semibold text-lg">Complemento de pago</h3>
                <p class="text-sm text-gray-500">Factura {{ complementTarget.series }}{{ complementTarget.folio }} · total {{ fmtMoney(complementTarget.total) }} · saldo {{ fmtMoney(complementTarget.balance) }}</p>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Monto pagado (lo que llegó al banco)</label>
                    <input v-model="complementForm.amount" type="number" step="0.01" min="0.01" :max="complementTarget.balance" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    <p v-if="Number(complementForm.amount) < complementTarget.balance" class="text-xs text-amber-700 mt-1">Parcialidad: quedará un saldo de {{ fmtMoney(complementTarget.balance - Number(complementForm.amount || 0)) }}.</p>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Fecha del pago</label>
                        <input v-model="complementForm.payment_date" type="date" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Forma de pago</label>
                        <select v-model="complementForm.payment_form" class="mt-1 w-full rounded border-gray-300 text-sm">
                            <option v-for="(label, code) in paymentForms" :key="code" :value="code">{{ code }} — {{ label }}</option>
                        </select>
                    </div>
                </div>
                <p v-for="(e, k) in complementForm.errors" :key="k" class="text-xs text-rose-600">{{ e }}</p>
                <p v-if="$page.props.errors.complement" class="text-sm text-rose-700 bg-rose-50 rounded p-3">{{ $page.props.errors.complement }}</p>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="complementTarget = null" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button type="submit" :disabled="complementForm.processing" class="px-4 py-2 rounded bg-purple-700 text-white text-sm">{{ complementForm.processing ? 'Timbrando…' : 'Timbrar complemento' }}</button>
                </div>
            </form>
        </Modal>
        <!-- Modal razón social -->
        <Modal :show="profileModal" @close="profileModal = false" max-width="lg">
            <form @submit.prevent="saveProfile" class="p-6 space-y-3">
                <h3 class="font-semibold text-lg">{{ editingProfile ? 'Editar razón social' : 'Nueva razón social que factura' }}</h3>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Nombre corto</label>
                        <input v-model="profileForm.name" placeholder="Kandado Operativo" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Su parte por mensualidad (antes de IVA)</label>
                        <input v-model="profileForm.share_amount" type="number" step="0.01" min="0" placeholder="7000" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Razón social (como en su constancia, sin «SA de CV»)</label>
                    <input v-model="profileForm.legal_name" class="mt-1 w-full rounded border-gray-300 text-sm" />
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">RFC</label>
                        <input v-model="profileForm.rfc" maxlength="13" class="mt-1 w-full rounded border-gray-300 text-sm uppercase" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">CP fiscal</label>
                        <input v-model="profileForm.tax_zip_code" maxlength="5" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Régimen fiscal</label>
                        <select v-model="profileForm.tax_regime" class="mt-1 w-full rounded border-gray-300 text-sm">
                            <option v-for="(r, code) in satRegimes" :key="code" :value="code">{{ code }} — {{ r.label }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Uso de CFDI</label>
                        <select v-model="profileForm.cfdi_use" class="mt-1 w-full rounded border-gray-300 text-sm">
                            <option v-for="(label, code) in cfdiUses" :key="code" :value="code">{{ code }} — {{ label }}</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Correo para su factura</label>
                    <input v-model="profileForm.email" type="email" class="mt-1 w-full rounded border-gray-300 text-sm" />
                </div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="profileForm.is_active" class="rounded" /> Activa</label>
                <p v-for="(e, k) in profileForm.errors" :key="k" class="text-xs text-rose-600">{{ e }}</p>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="profileModal = false" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button type="submit" :disabled="profileForm.processing" class="px-4 py-2 rounded bg-[#264ab3] text-white text-sm">Guardar</button>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
