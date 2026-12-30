<script setup>
import { ref, computed, watch } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import Modal from '@/Components/Modal.vue';

/**
 * Enviar una factura, un complemento o un recibo a varios correos: los que
 * el cliente tiene guardados (preseleccionados los que reciben ese tipo de
 * documento y son de la misma razón social) y los que se escriban al momento.
 *
 * Para un recibo (`receipt`) también se edita lo que dice el PDF, con vista previa.
 */
const props = defineProps({
    show:             { type: Boolean, default: false },
    heading:          { type: String,  default: 'Enviar por correo' },
    action:           { type: String,  default: '' },          // URL del POST
    kind:             { type: String,  default: 'invoices' },  // invoices | receipts
    addressBook:      { type: Array,   default: () => [] },
    billingProfileId: { type: Number,  default: null },
    subject:          { type: String,  default: '' },
    message:          { type: String,  default: '' },
    withXml:          { type: Boolean, default: false },
    receipt:          { type: Object,  default: null },        // { title, description, previewUrl }
    history:          { type: Array,   default: () => [] },
});
const emit = defineEmits(['close']);
const page = usePage();
const billingCopy = computed(() => page.props.billingCopy ?? 'facturacion@lunavalos.com');

const form = useForm({ recipients: [], subject: '', message: '', copy_me: false, save_new: true, attach_xml: true, title: '', description: '' });
const extra = ref('');

const defaults = () => props.addressBook
    .filter(c => (props.kind === 'receipts' ? c.receives_receipts : c.receives_invoices))
    .filter(c => !c.billing_profile_id || !props.billingProfileId || c.billing_profile_id === props.billingProfileId)
    .map(c => c.email.toLowerCase());

watch(() => props.show, (open) => {
    if (!open) return;
    form.reset();
    form.clearErrors();
    form.recipients = defaults();
    form.subject = props.subject;
    form.message = props.message;
    form.title = props.receipt?.title ?? '';
    form.description = props.receipt?.description ?? '';
    extra.value = '';
});

const known = computed(() => props.addressBook.map(c => c.email.toLowerCase()));
const typed = computed(() => form.recipients.filter(e => !known.value.includes(e)));

const addTyped = () => {
    // Acepta varios separados por coma, punto y coma o espacio.
    for (const e of extra.value.split(/[\s,;]+/).map(x => x.trim().toLowerCase()).filter(Boolean)) {
        if (!form.recipients.includes(e)) form.recipients.push(e);
    }
    extra.value = '';
};
const removeTyped = (e) => { form.recipients = form.recipients.filter(x => x !== e); };

const previewUrl = computed(() => {
    if (!props.receipt?.previewUrl) return null;
    const q = new URLSearchParams({ title: form.title, description: form.description });
    return `${props.receipt.previewUrl}?${q}`;
});

const submit = () => {
    if (extra.value.trim()) addTyped();
    form.post(props.action, { preserveScroll: true, onSuccess: () => emit('close') });
};
</script>

<template>
    <Teleport to="body">
        <Modal :show="show" @close="emit('close')" max-width="2xl">
            <form @submit.prevent="submit" class="p-6 space-y-4">
                <h3 class="font-semibold text-lg">{{ heading }}</h3>

                <div>
                    <p class="text-xs font-medium text-gray-600 mb-1">Para</p>
                    <div v-if="addressBook.length" class="border rounded divide-y max-h-48 overflow-y-auto">
                        <label v-for="c in addressBook" :key="c.email" class="flex items-center gap-3 px-3 py-1.5 text-sm hover:bg-gray-50">
                            <input type="checkbox" :value="c.email.toLowerCase()" v-model="form.recipients" class="rounded" />
                            <span class="flex-1">
                                {{ c.email }}
                                <span class="text-gray-500">{{ [c.name, c.role].filter(Boolean).join(' · ') }}</span>
                            </span>
                        </label>
                    </div>
                    <p v-else class="text-xs text-gray-500">Este cliente no tiene correos guardados: escribe uno abajo.</p>

                    <div class="flex gap-2 mt-2">
                        <input v-model="extra" @keydown.enter.prevent="addTyped" placeholder="Otro correo (puedes poner varios separados por coma)"
                            class="flex-1 rounded border-gray-300 text-sm" />
                        <button type="button" @click="addTyped" class="px-3 py-1.5 rounded border text-sm">Agregar</button>
                    </div>
                    <div v-if="typed.length" class="mt-2 flex flex-wrap gap-1">
                        <span v-for="e in typed" :key="e" class="text-xs bg-blue-50 text-blue-800 rounded px-2 py-0.5">
                            {{ e }} <button type="button" @click="removeTyped(e)" class="ml-1 text-blue-400 hover:text-rose-600">×</button>
                        </span>
                    </div>
                    <label v-if="typed.length" class="mt-1 flex items-center gap-2 text-xs text-gray-600">
                        <input type="checkbox" v-model="form.save_new" class="rounded h-3 w-3" /> Guardar los correos nuevos en los contactos del cliente
                    </label>
                </div>

                <template v-if="receipt">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Título del concepto en el recibo</label>
                        <input v-model="form.title" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Descripción en el recibo</label>
                        <textarea v-model="form.description" rows="3" class="mt-1 w-full rounded border-gray-300 text-sm"></textarea>
                        <a v-if="previewUrl" :href="previewUrl" target="_blank" class="text-xs text-[#264ab3] hover:underline">Ver cómo queda el PDF →</a>
                    </div>
                </template>

                <div>
                    <label class="block text-xs font-medium text-gray-600">Asunto</label>
                    <input v-model="form.subject" class="mt-1 w-full rounded border-gray-300 text-sm" />
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Mensaje</label>
                    <textarea v-model="form.message" rows="6" class="mt-1 w-full rounded border-gray-300 text-sm"></textarea>
                </div>

                <div class="flex flex-wrap gap-4 text-sm">
                    <label v-if="withXml" class="flex items-center gap-2"><input type="checkbox" v-model="form.attach_xml" class="rounded" /> Adjuntar XML</label>
                    <label class="flex items-center gap-2"><input type="checkbox" v-model="form.copy_me" class="rounded" /> Enviarme copia</label>
                </div>
                <p class="text-xs text-gray-500">Cada destinatario recibe su propio correo, sin ver a los demás. Siempre se envía una copia a {{ billingCopy }}.</p>

                <div v-if="history.length" class="text-xs text-gray-500 border-t pt-2">
                    <p class="font-medium text-gray-600">Ya se envió:</p>
                    <p v-for="(h, i) in history" :key="i" :class="h.status === 'failed' ? 'text-rose-600' : (h.status === 'partial' ? 'text-amber-700' : '')">
                        {{ h.at }} · {{ h.recipients.join(', ') }} · {{ h.user }}<span v-if="h.error"> · falló: {{ h.error }}</span>
                    </p>
                </div>

                <p v-for="(e, k) in form.errors" :key="k" class="text-xs text-rose-600">{{ e }}</p>
                <p v-if="page.props.errors.send" class="text-sm text-rose-700 bg-rose-50 rounded p-3">{{ page.props.errors.send }}</p>

                <div class="flex justify-end gap-2">
                    <button type="button" @click="emit('close')" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button type="submit" :disabled="form.processing || (!form.recipients.length && !extra.trim())" class="px-4 py-2 rounded bg-[#264ab3] text-white text-sm disabled:opacity-40">
                        {{ form.processing ? 'Enviando…' : `Enviar a ${form.recipients.length + (extra.trim() ? 1 : 0)}` }}
                    </button>
                </div>
            </form>
        </Modal>
    </Teleport>
</template>
