<script setup>
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import BankingTabs from '@/Components/BankingTabs.vue';
import { useMoney } from '@/Composables/useMoney';

const props = defineProps({
    invoices:       { type: Object, required: true },
    filters:        { type: Object, default: () => ({}) },
    entities:       { type: Array,  default: () => [] },
    requests:       { type: Array,  default: () => [] },
    kpis:           { type: Object, default: () => ({}) },
    upload_summary: { type: Object, default: null },
});

const { fmt } = useMoney();
const f = ref({ fiscal_entity_id: props.filters.fiscal_entity_id || '', month: props.filters.month || '', status: props.filters.status || 'pendiente', q: props.filters.q || '' });
const apply = () => router.get(route('banking.received.index'), Object.fromEntries(Object.entries(f.value).filter(([, v]) => v !== '')), { preserveState: true, preserveScroll: true });
const setStatus = (s) => { f.value.status = s; apply(); };
const statuses = [
    { key: 'pendiente', label: 'Sin pago ligado' },
    { key: 'ligada',    label: 'Ligadas al banco' },
    { key: 'sin_pago',  label: 'Apartadas' },
    { key: 'todas',     label: 'Todas' },
];

// Subir XML / ZIP
const upload = useForm({ fiscal_entity_id: props.entities[0]?.id ?? '', files: [] });
const onFiles = (e) => { upload.files = Array.from(e.target.files); };
const submitUpload = () => upload.post(route('banking.received.upload'), { preserveScroll: true, forceFormData: true, onSuccess: () => { upload.files = []; } });

// Pedir al SAT
const firstOfMonth = new Date(new Date().getFullYear(), new Date().getMonth(), 1).toISOString().slice(0, 10);
const sat = useForm({ fiscal_entity_id: props.entities.find(e => e.has_fiel)?.id ?? '', from: firstOfMonth, to: new Date().toISOString().slice(0, 10) });
const submitSat = () => sat.post(route('banking.received.sat'), { preserveScroll: true });
const checkSat = (r) => router.post(route('banking.received.sat.check', r.id), {}, { preserveScroll: true });

const link = (inv, movementId) => router.post(route('banking.received.link', inv.id), { bank_movement_id: movementId }, { preserveScroll: true });
const unlink = (inv, m) => router.delete(route('banking.received.unlink', { invoice: inv.id, movement: m.id }), { preserveScroll: true });
const markStatus = (inv, status) => router.post(route('banking.received.status', inv.id), { status }, { preserveScroll: true });

const typeLabel = (t) => ({ I: 'Ingreso', E: 'Egreso (nota de crédito)', P: 'Pago' }[t] || t);
const requestBadge = (s) => ({ pendiente: 'bg-amber-100 text-amber-800', terminada: 'bg-emerald-100 text-emerald-800', vacia: 'bg-gray-100 text-gray-600', fallida: 'bg-rose-100 text-rose-700' }[s]);
</script>

<template>
    <Head title="Facturas recibidas" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between flex-wrap gap-3">
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">Facturas recibidas</h2>
                <BankingTabs />
            </div>
        </template>

        <div class="py-8">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">

                <p v-if="$page.props.errors.sat" class="text-sm text-rose-700 bg-rose-50 rounded p-3">{{ $page.props.errors.sat }}</p>
                <p v-if="$page.props.errors.link" class="text-sm text-rose-700 bg-rose-50 rounded p-3">{{ $page.props.errors.link }}</p>

                <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">Facturas de gasto</p>
                        <p class="text-2xl font-bold text-gray-800 mt-1">{{ kpis.count }}</p>
                        <p class="text-xs text-gray-500">{{ fmt(kpis.total) }}</p>
                    </div>
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">IVA trasladado</p>
                        <p class="text-2xl font-bold text-gray-800 mt-1">{{ fmt(kpis.iva) }}</p>
                        <p class="text-xs text-gray-500">acreditable si se pagó</p>
                    </div>
                    <div class="bg-white rounded-lg shadow p-4">
                        <p class="text-xs text-gray-500 uppercase tracking-wide">Sin pago ligado</p>
                        <p class="text-2xl font-bold text-amber-600 mt-1">{{ kpis.pending_count }}</p>
                        <p class="text-xs text-gray-500">{{ fmt(kpis.pending_total) }}</p>
                    </div>
                    <div class="bg-white rounded-lg shadow p-4 text-xs text-gray-500 flex items-center">
                        Ligar cada factura con su retiro del banco dice qué gasto ya está pagado y comprobado.
                    </div>
                </div>

                <div class="grid md:grid-cols-2 gap-6">
                    <!-- SAT -->
                    <div class="bg-white rounded-lg shadow p-5">
                        <h3 class="font-semibold text-gray-800">Descargar del SAT</h3>
                        <p class="text-xs text-gray-500 mt-1">Con la e.firma del emisor (súbela en «Estados de cuenta y emisores»). El SAT tarda de minutos a horas; el sistema revisa solo cada hora.</p>
                        <div class="mt-3 grid grid-cols-3 gap-2 items-end">
                            <select v-model="sat.fiscal_entity_id" class="col-span-3 rounded border-gray-300 text-sm">
                                <option value="">Emisor…</option>
                                <option v-for="e in entities" :key="e.id" :value="e.id" :disabled="!e.has_fiel">{{ e.name }} · {{ e.rfc }}{{ e.has_fiel ? '' : ' (sin e.firma)' }}</option>
                            </select>
                            <input type="date" v-model="sat.from" class="rounded border-gray-300 text-sm" />
                            <input type="date" v-model="sat.to" class="rounded border-gray-300 text-sm" />
                            <button @click="submitSat" :disabled="sat.processing || !sat.fiscal_entity_id" class="px-3 py-2 rounded bg-[#264ab3] text-white text-sm disabled:opacity-40">Pedir al SAT</button>
                        </div>
                        <ul v-if="requests.length" class="mt-4 text-xs divide-y">
                            <li v-for="r in requests" :key="r.id" class="py-1.5 flex items-start justify-between gap-2">
                                <div>
                                    <span :class="['px-1.5 py-0.5 rounded', requestBadge(r.status)]">{{ r.status }}</span>
                                    {{ r.entity }} · {{ r.period_start }} – {{ r.period_end }}
                                    <span class="block text-gray-500">{{ r.message }}</span>
                                </div>
                                <button v-if="r.status === 'pendiente'" @click="checkSat(r)" class="text-[#264ab3] hover:underline shrink-0">Revisar ahora</button>
                            </li>
                        </ul>
                    </div>

                    <!-- Subir -->
                    <div class="bg-white rounded-lg shadow p-5">
                        <h3 class="font-semibold text-gray-800">Subir XML o ZIP</h3>
                        <p class="text-xs text-gray-500 mt-1">Los XML que te mandan los proveedores, o el ZIP que baja el portal del SAT. Los repetidos se descartan solos.</p>
                        <div class="mt-3 space-y-2">
                            <select v-model="upload.fiscal_entity_id" class="w-full rounded border-gray-300 text-sm">
                                <option v-for="e in entities" :key="e.id" :value="e.id">{{ e.name }} · {{ e.rfc }}</option>
                            </select>
                            <input type="file" multiple accept=".xml,.zip" @change="onFiles" class="w-full text-sm" />
                            <button @click="submitUpload" :disabled="upload.processing || !upload.files.length || !upload.fiscal_entity_id" class="px-3 py-2 rounded bg-[#264ab3] text-white text-sm disabled:opacity-40">Subir {{ upload.files.length || '' }} archivo(s)</button>
                        </div>
                        <ul v-if="upload_summary?.reasons?.length" class="mt-3 text-xs text-amber-700 list-disc pl-4">
                            <li v-for="(r, i) in upload_summary.reasons" :key="i">{{ r }}</li>
                        </ul>
                    </div>
                </div>

                <!-- Filtros -->
                <div class="bg-white rounded-lg shadow p-4 flex flex-wrap gap-3 items-center">
                    <button v-for="s in statuses" :key="s.key" @click="setStatus(s.key)"
                        :class="['px-3 py-1.5 rounded border text-sm', f.status === s.key ? 'bg-[#264ab3] text-white border-[#264ab3]' : 'text-gray-600 border-gray-300']">{{ s.label }}</button>
                    <select v-model="f.fiscal_entity_id" @change="apply" class="rounded border-gray-300 text-sm">
                        <option value="">Todos los emisores</option>
                        <option v-for="e in entities" :key="e.id" :value="e.id">{{ e.name }}</option>
                    </select>
                    <input type="month" v-model="f.month" @change="apply" class="rounded border-gray-300 text-sm" />
                    <input v-model="f.q" @keyup.enter="apply" placeholder="Proveedor, RFC, concepto, UUID…" class="rounded border-gray-300 text-sm flex-1 min-w-[200px]" />
                </div>

                <!-- Lista -->
                <div class="bg-white rounded-lg shadow divide-y">
                    <div v-if="!invoices.data.length" class="p-6 text-sm text-gray-500">No hay facturas con este filtro.</div>
                    <div v-for="inv in invoices.data" :key="inv.id" class="p-4">
                        <div class="flex justify-between gap-4">
                            <div class="min-w-0">
                                <p class="text-sm"><strong>{{ inv.issuer_name || inv.issuer_rfc }}</strong> <span class="text-gray-500">· {{ inv.issuer_rfc }}</span></p>
                                <p class="text-xs text-gray-500">{{ inv.issued_at }} · {{ typeLabel(inv.cfdi_type) }} {{ inv.payment_method }} · {{ inv.folio || inv.uuid.slice(0, 8) }} · para {{ inv.entity }} · {{ inv.source === 'sat' ? 'del SAT' : 'XML subido' }}</p>
                                <p v-if="inv.concept" class="text-xs text-gray-600 truncate">{{ inv.concept }}</p>
                            </div>
                            <div class="text-right shrink-0">
                                <p class="font-semibold">{{ fmt(inv.total, inv.currency) }}</p>
                                <p class="text-xs text-gray-500">IVA {{ fmt(inv.taxes) }}<span v-if="inv.retentions"> · ret. {{ fmt(inv.retentions) }}</span></p>
                                <a :href="route('banking.received.xml', inv.id)" class="text-xs text-blue-600 hover:underline">XML</a>
                            </div>
                        </div>

                        <div v-if="inv.movements.length" class="mt-2 text-xs rounded bg-emerald-50 px-3 py-2">
                            <p v-for="m in inv.movements" :key="m.id">✓ Pagada con el retiro del {{ m.date }} por {{ fmt(m.amount) }}
                                <button @click="unlink(inv, m)" class="ml-2 text-gray-400 hover:text-rose-600">deshacer</button></p>
                        </div>
                        <div v-else-if="inv.status === 'pendiente'" class="mt-2 text-xs">
                            <div v-for="c in inv.candidates" :key="c.id" class="flex items-center justify-between gap-3 rounded bg-blue-50 px-3 py-1.5 mt-1">
                                <span>{{ c.date }} · {{ fmt(c.amount) }} · {{ c.account }} · <span class="text-gray-500">{{ c.description }}</span> <span class="text-blue-700">({{ c.why }})</span></span>
                                <button @click="link(inv, c.id)" class="px-2 py-0.5 rounded bg-emerald-600 text-white shrink-0">Ligar</button>
                            </div>
                            <p v-if="!inv.candidates.length" class="text-gray-400">Sin retiro del banco por ese monto cerca de la fecha.</p>
                            <button @click="markStatus(inv, 'sin_pago')" class="mt-1 text-gray-400 hover:text-gray-600" title="Pagada con tarjeta, efectivo u otra cuenta">Apartar (se pagó por otro lado)</button>
                        </div>
                        <div v-else-if="inv.status === 'sin_pago'" class="mt-2 text-xs text-gray-500">
                            Apartada. <button v-if="inv.cfdi_type !== 'P'" @click="markStatus(inv, 'pendiente')" class="text-[#264ab3] hover:underline">Regresar a pendientes</button>
                        </div>
                    </div>
                </div>

                <div v-if="invoices.last_page > 1" class="flex gap-2 justify-center text-sm">
                    <Link v-for="l in invoices.links" :key="l.label" :href="l.url || '#'" v-html="l.label"
                        :class="['px-3 py-1 rounded', l.active ? 'bg-[#264ab3] text-white' : 'text-gray-600', !l.url && 'opacity-40 pointer-events-none']" preserve-scroll />
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
