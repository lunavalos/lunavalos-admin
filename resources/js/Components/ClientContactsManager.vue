<script setup>
import { ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import Modal from '@/Components/Modal.vue';

/** Las personas de un cliente que reciben facturas y recibos (dueño, contadora, pagos…). */
const props = defineProps({
    clientId: { type: Number, required: true },
    contacts: { type: Array,  default: () => [] },
    profiles: { type: Array,  default: () => [] },
});

const modal = ref(false);
const editing = ref(null);
const form = useForm({ name: '', email: '', role: '', billing_profile_id: '', receives_invoices: true, receives_receipts: true });
const roles = ['Contadora', 'Pagos / Tesorería', 'Dueño', 'Administración', 'Compras'];

const open = (c = null) => {
    editing.value = c;
    form.reset();
    form.clearErrors();
    if (c) Object.keys(form.data()).forEach(k => { form[k] = c[k] ?? ''; });
    modal.value = true;
};
const save = () => {
    const opts = { preserveScroll: true, onSuccess: () => { modal.value = false; } };
    editing.value
        ? form.put(route('client-contacts.update', editing.value.id), opts)
        : form.post(route('client-contacts.store', props.clientId), opts);
};
const remove = (c) => {
    if (!confirm(`¿Quitar a ${c.email} de los contactos?`)) return;
    router.delete(route('client-contacts.destroy', c.id), { preserveScroll: true });
};
const profileName = (id) => props.profiles.find(p => p.id === id)?.name;
</script>

<template>
    <div>
        <div class="flex items-center justify-between mb-2">
            <h4 class="font-semibold text-gray-700 dark:text-gray-200 uppercase text-xs tracking-wide">Quién recibe facturas y recibos</h4>
            <button type="button" @click="open()" class="text-xs text-[#264ab3] hover:underline">+ Agregar</button>
        </div>
        <p v-if="!contacts.length" class="text-xs text-gray-500">Agrega a la contadora, a quien paga o a quien deba recibir los documentos. Al enviar, se preseleccionan.</p>
        <ul class="divide-y text-sm">
            <li v-for="c in contacts" :key="c.id" class="py-1.5">
                <div class="flex justify-between gap-2">
                    <span class="text-gray-800 dark:text-gray-100">{{ c.email }}</span>
                    <span class="text-xs space-x-2 shrink-0">
                        <button type="button" @click="open(c)" class="text-gray-500 hover:underline">Editar</button>
                        <button type="button" @click="remove(c)" class="text-rose-600 hover:underline">Quitar</button>
                    </span>
                </div>
                <p class="text-xs text-gray-500">
                    {{ [c.name, c.role, profileName(c.billing_profile_id)].filter(Boolean).join(' · ') }}
                    <span class="ml-1">— {{ [c.receives_invoices && 'facturas', c.receives_receipts && 'recibos'].filter(Boolean).join(' y ') || 'no recibe nada por omisión' }}</span>
                </p>
            </li>
        </ul>

        <Teleport to="body">
            <Modal :show="modal" @close="modal = false" max-width="md">
                <form @submit.prevent="save" class="p-6 space-y-3">
                    <h3 class="font-semibold text-lg">{{ editing ? 'Editar contacto' : 'Nuevo contacto' }}</h3>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Correo</label>
                        <input v-model="form.email" type="email" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-600">Nombre</label>
                            <input v-model="form.name" class="mt-1 w-full rounded border-gray-300 text-sm" />
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600">Rol</label>
                            <input v-model="form.role" list="contact-roles" class="mt-1 w-full rounded border-gray-300 text-sm" />
                            <datalist id="contact-roles"><option v-for="r in roles" :key="r" :value="r" /></datalist>
                        </div>
                    </div>
                    <div v-if="profiles.length">
                        <label class="block text-xs font-medium text-gray-600">De qué razón social</label>
                        <select v-model="form.billing_profile_id" class="mt-1 w-full rounded border-gray-300 text-sm">
                            <option value="">De todas</option>
                            <option v-for="p in profiles" :key="p.id" :value="p.id">{{ p.name }}</option>
                        </select>
                        <p class="text-xs text-gray-500 mt-1">Si es de una sola, solo se preselecciona al enviar los documentos de esa empresa.</p>
                    </div>
                    <div class="flex gap-4 text-sm">
                        <label class="flex items-center gap-2"><input type="checkbox" v-model="form.receives_invoices" class="rounded" /> Recibe facturas</label>
                        <label class="flex items-center gap-2"><input type="checkbox" v-model="form.receives_receipts" class="rounded" /> Recibe recibos</label>
                    </div>
                    <p v-for="(e, k) in form.errors" :key="k" class="text-xs text-rose-600">{{ e }}</p>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" @click="modal = false" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                        <button type="submit" :disabled="form.processing" class="px-4 py-2 rounded bg-[#264ab3] text-white text-sm">Guardar</button>
                    </div>
                </form>
            </Modal>
        </Teleport>
    </div>
</template>
