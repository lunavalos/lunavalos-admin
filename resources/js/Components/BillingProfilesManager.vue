<script setup>
import { ref, computed } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import Modal from '@/Components/Modal.vue';
import { useMoney } from '@/Composables/useMoney';

/**
 * Administración de las razones sociales con que factura y paga un cliente
 * que tiene varias empresas: alta, edición, activar/desactivar, eliminar
 * (decidiendo qué pasa con sus pagos pendientes) y reparto de mensualidades.
 *
 * Con `contractId` muestra además el reparto de ese contrato.
 */
const props = defineProps({
    clientId:      { type: Number, required: true },
    profiles:      { type: Array,  default: () => [] },
    satRegimes:    { type: Object, default: () => ({}) },
    cfdiUses:      { type: Object, default: () => ({}) },
    contractId:    { type: Number, default: null },
    monthlyAmount: { type: Number, default: null },
    splittable:    { type: Number, default: 0 },
});

const { fmt } = useMoney();
const page = usePage();
const opts = { preserveScroll: true };

const active = computed(() => props.profiles.filter(b => b.is_active));
const sharesTotal = computed(() => active.value.reduce((s, b) => s + Number(b.share_amount || 0), 0));
const pendingSplit = computed(() => props.profiles.some(b => b.pending_count > 0));

// --- Alta / edición ---
const modal = ref(false);
const editing = ref(null);
const form = useForm({ name: '', legal_name: '', rfc: '', tax_regime: '601', cfdi_use: 'G03', tax_zip_code: '', email: '', share_amount: '', is_active: true });
const shareChanged = ref(false);
const open = (b = null) => {
    editing.value = b;
    form.reset();
    form.clearErrors();
    if (b) Object.keys(form.data()).forEach(k => { form[k] = b[k] ?? ''; });
    modal.value = true;
};
const save = () => {
    const before = editing.value?.share_amount;
    const done = { ...opts, onSuccess: () => {
        modal.value = false;
        shareChanged.value = !!editing.value && Number(before) !== Number(form.share_amount) && pendingSplit.value;
    } };
    editing.value
        ? form.put(route('billing-profiles.update', editing.value.id), done)
        : form.post(route('billing-profiles.store', props.clientId), done);
};

const toggle = (b) => router.post(route('billing-profiles.toggle', b.id), {}, opts);

// --- Eliminar ---
const removing = ref(null);
const removeMode = ref('move');
const removeTarget = ref('');
const others = computed(() => props.profiles.filter(b => b.id !== removing.value?.id && b.is_active));
const askRemove = (b) => {
    removing.value = b;
    removeMode.value = others.value.length ? 'move' : 'delete';
    removeTarget.value = others.value[0]?.id ?? '';
};
const confirmRemove = () => {
    router.delete(route('billing-profiles.destroy', removing.value.id), {
        ...opts,
        data: { mode: removeMode.value, target_profile_id: removeMode.value === 'move' ? removeTarget.value : null },
        onSuccess: () => { removing.value = null; },
    });
};

// --- Reparto ---
const split = () => {
    const parts = active.value.map(b => `${b.name} ${fmt(b.share_amount)}`).join(' + ');
    if (!confirm(`¿Repartir ${props.splittable} pagos programados en ${active.value.length} razones sociales?\n\n${parts}\n\nCada una tendrá su propio pago, su factura y su depósito.`)) return;
    router.post(route('contracts.payments.split', props.contractId), {}, opts);
};
const merge = () => {
    if (!confirm('¿Volver a juntar en un solo pago lo repartido que sigue programado (sin factura ni depósito)?')) return;
    router.post(route('contracts.payments.merge', props.contractId), {}, opts);
};
const resplit = () => {
    if (!confirm('¿Volver a repartir los pagos pendientes de todos los contratos de este cliente con las partes actuales? Lo facturado o cobrado no se toca.')) return;
    router.post(route('billing-profiles.resplit', props.clientId), {}, { ...opts, onSuccess: () => { shareChanged.value = false; } });
};
</script>

<template>
    <div>
        <div class="flex items-center justify-between mb-2">
            <h4 class="font-semibold text-gray-700 dark:text-gray-200 uppercase text-xs tracking-wide">Razones sociales que facturan</h4>
            <button type="button" @click="open()" class="text-xs text-[#264ab3] hover:underline">+ Agregar</button>
        </div>
        <p v-if="!profiles.length" class="text-xs text-gray-500">
            Si el cliente paga desde varias empresas (cada una con su factura), agrégalas aquí con su parte de la mensualidad.
        </p>

        <ul class="divide-y text-sm">
            <li v-for="b in profiles" :key="b.id" class="py-2" :class="{ 'opacity-60': !b.is_active }">
                <div class="flex justify-between gap-2">
                    <span class="font-medium text-gray-800 dark:text-gray-100">
                        {{ b.name }}
                        <span v-if="!b.is_active" class="ml-1 text-[10px] uppercase px-1.5 py-0.5 rounded bg-gray-200 text-gray-600">inactiva</span>
                    </span>
                    <span class="text-gray-700 dark:text-gray-300">{{ b.share_amount ? fmt(b.share_amount) : '—' }}</span>
                </div>
                <p class="text-xs text-gray-500">{{ b.legal_name }} · {{ b.rfc }} · CP {{ b.tax_zip_code }} · {{ b.tax_regime }} · {{ b.cfdi_use }}</p>
                <p v-if="b.pending_count || b.kept_count" class="text-xs text-gray-400">
                    {{ b.pending_count }} pagos pendientes ({{ fmt(b.pending_total) }})<span v-if="b.kept_count"> · {{ b.kept_count }} facturados o cobrados</span>
                </p>
                <div class="text-xs space-x-3 mt-0.5">
                    <button type="button" @click="open(b)" class="text-gray-600 hover:underline">Editar</button>
                    <button type="button" @click="toggle(b)" class="text-gray-600 hover:underline">{{ b.is_active ? 'Desactivar' : 'Activar' }}</button>
                    <button type="button" @click="askRemove(b)" class="text-rose-600 hover:underline">Eliminar</button>
                </div>
            </li>
        </ul>

        <div v-if="shareChanged" class="mt-2 text-xs rounded bg-amber-50 text-amber-800 p-2">
            Cambiaste la parte de una razón social. Los pagos ya repartidos siguen con las partes anteriores.
            <button type="button" @click="resplit" class="font-semibold underline">Recalcular el reparto</button>
        </div>

        <template v-if="contractId && active.length >= 2">
            <p class="text-xs mt-2" :class="monthlyAmount === null || Math.abs(sharesTotal - monthlyAmount) < 0.01 ? 'text-emerald-700' : 'text-amber-700'">
                Suman {{ fmt(sharesTotal) }} antes de IVA<span v-if="monthlyAmount !== null"> · mensualidad del contrato {{ fmt(monthlyAmount) }}</span>
                <span v-if="monthlyAmount !== null && Math.abs(sharesTotal - monthlyAmount) >= 0.01">(se repartirá en proporción)</span>
            </p>
            <button v-if="splittable" type="button" @click="split" class="mt-2 w-full px-3 py-1.5 rounded bg-[#264ab3] text-white text-xs">
                Repartir {{ splittable }} pagos programados entre las {{ active.length }} razones sociales
            </button>
            <button type="button" @click="merge" class="mt-1 w-full text-xs text-gray-400 hover:text-gray-600">Volver a juntar los pagos repartidos</button>
        </template>
        <button v-else-if="!contractId && pendingSplit" type="button" @click="resplit" class="mt-2 text-xs text-gray-500 hover:underline">
            Recalcular el reparto de sus pagos pendientes
        </button>

        <p v-if="page.props.errors.split" class="text-xs text-rose-600 mt-2">{{ page.props.errors.split }}</p>
        <p v-if="page.props.errors.profile" class="text-xs text-rose-600 mt-2">{{ page.props.errors.profile }}</p>

        <!-- Los modales van al <body>: el componente puede vivir dentro de otro
             formulario (la ficha del cliente) y un <form> no se puede anidar. -->
        <Teleport to="body">
        <!-- Alta / edición -->
        <Modal :show="modal" @close="modal = false" max-width="lg">
            <form @submit.prevent="save" class="p-6 space-y-3">
                <h3 class="font-semibold text-lg">{{ editing ? 'Editar razón social' : 'Nueva razón social que factura' }}</h3>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Nombre corto</label>
                        <input v-model="form.name" placeholder="Kandado Operativo" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Su parte por mensualidad (antes de IVA)</label>
                        <input v-model="form.share_amount" type="number" step="0.01" min="0" placeholder="7000" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Razón social (como en su constancia, sin «SA de CV»)</label>
                    <input v-model="form.legal_name" class="mt-1 w-full rounded border-gray-300 text-sm" />
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">RFC</label>
                        <input v-model="form.rfc" maxlength="13" class="mt-1 w-full rounded border-gray-300 text-sm uppercase" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">CP fiscal</label>
                        <input v-model="form.tax_zip_code" maxlength="5" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Régimen fiscal</label>
                        <select v-model="form.tax_regime" class="mt-1 w-full rounded border-gray-300 text-sm">
                            <option v-for="(r, code) in satRegimes" :key="code" :value="code">{{ code }} — {{ r.label ?? r }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Uso de CFDI</label>
                        <select v-model="form.cfdi_use" class="mt-1 w-full rounded border-gray-300 text-sm">
                            <option v-for="(label, code) in cfdiUses" :key="code" :value="code">{{ code }} — {{ label.label ?? label }}</option>
                        </select>
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Correo para su factura</label>
                    <input v-model="form.email" type="email" class="mt-1 w-full rounded border-gray-300 text-sm" />
                </div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="form.is_active" class="rounded" /> Activa</label>
                <p v-for="(e, k) in form.errors" :key="k" class="text-xs text-rose-600">{{ e }}</p>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="modal = false" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button type="submit" :disabled="form.processing" class="px-4 py-2 rounded bg-[#264ab3] text-white text-sm">Guardar</button>
                </div>
            </form>
        </Modal>

        <!-- Eliminar -->
        <Modal :show="!!removing" @close="removing = null" max-width="md">
            <div v-if="removing" class="p-6 space-y-3">
                <h3 class="font-semibold text-lg">Eliminar {{ removing.name }}</h3>
                <p v-if="removing.kept_count" class="text-sm text-gray-600">
                    Sus {{ removing.kept_count }} pagos ya facturados o cobrados se quedan en el historial con su nombre.
                </p>
                <template v-if="removing.pending_count">
                    <p class="text-sm text-gray-700">Tiene <strong>{{ removing.pending_count }} pagos pendientes</strong> por {{ fmt(removing.pending_total) }}. ¿Qué hacemos con ellos?</p>
                    <label class="flex items-start gap-2 text-sm" :class="{ 'opacity-40': !others.length }">
                        <input type="radio" value="move" v-model="removeMode" :disabled="!others.length" class="mt-1" />
                        <span>Pasarlos a otra razón social
                            <select v-model="removeTarget" :disabled="removeMode !== 'move'" class="mt-1 block w-full rounded border-gray-300 text-sm">
                                <option v-for="o in others" :key="o.id" :value="o.id">{{ o.name }} · {{ o.rfc }}</option>
                            </select>
                            <span class="block text-xs text-gray-500">Si esa ya tiene pago del mismo mes, se suman en uno solo.</span>
                        </span>
                    </label>
                    <label class="flex items-start gap-2 text-sm">
                        <input type="radio" value="delete" v-model="removeMode" class="mt-1" />
                        <span>Quitarlos de la cobranza <span class="block text-xs text-gray-500">La empresa dejó de pagar su parte: el cliente deberá menos cada mes.</span></span>
                    </label>
                </template>
                <p v-else class="text-sm text-gray-600">No tiene pagos pendientes.</p>
                <p v-if="page.props.errors.profile" class="text-xs text-rose-600">{{ page.props.errors.profile }}</p>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="removing = null" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button type="button" @click="confirmRemove" :disabled="removing.pending_count && removeMode === 'move' && !removeTarget"
                        class="px-4 py-2 rounded bg-rose-600 text-white text-sm disabled:opacity-40">Eliminar</button>
                </div>
            </div>
        </Modal>
        </Teleport>
    </div>
</template>
