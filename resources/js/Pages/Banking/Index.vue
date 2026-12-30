<script setup>
import { ref, computed } from 'vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Modal from '@/Components/Modal.vue';
import BankingTabs from '@/Components/BankingTabs.vue';
import { useMoney } from '@/Composables/useMoney';

const props = defineProps({
    entities:   { type: Array,  default: () => [] },
    imports:    { type: Array,  default: () => [] },
    taxRegimes: { type: Object, default: () => ({}) },
    banks:      { type: Array,  default: () => [] },
    csvColumns: { type: Array,  default: () => [] },
    summary:    { type: Object, default: null },
    facturama:  { type: Object, default: () => ({}) },
});

const { fmt } = useMoney();
const accounts = computed(() => props.entities.flatMap(e => e.bank_accounts.map(a => ({ ...a, entity: e.name }))));

// --- Emisores ---
const entityModal = ref(false);
const editingEntity = ref(null);
const entityForm = useForm({ name: '', legal_name: '', rfc: '', person_type: 'fisica', tax_regime: '626', tax_zip_code: '', invoice_series: '', is_active: true });

const openEntity = (entity = null) => {
    editingEntity.value = entity;
    entityForm.reset();
    entityForm.clearErrors();
    if (entity) Object.keys(entityForm.data()).forEach(k => { entityForm[k] = entity[k] ?? ''; });
    entityModal.value = true;
};
const saveEntity = () => {
    const opts = { preserveScroll: true, onSuccess: () => { entityModal.value = false; } };
    editingEntity.value
        ? entityForm.put(route('banking.entities.update', editingEntity.value.id), opts)
        : entityForm.post(route('banking.entities.store'), opts);
};
const onRegime = () => {
    if (entityForm.tax_regime === '601') entityForm.person_type = 'moral';
    else entityForm.person_type = 'fisica';
};

// --- Cuentas ---
const accountModal = ref(false);
const editingAccount = ref(null);
const accountForm = useForm({ fiscal_entity_id: '', bank: 'Banamex', alias: '', account_number: '', clabe: '', currency: 'MXN', is_active: true });

const openAccount = (entity, account = null) => {
    editingAccount.value = account;
    accountForm.reset();
    accountForm.clearErrors();
    accountForm.fiscal_entity_id = entity.id;
    if (account) Object.keys(accountForm.data()).forEach(k => { accountForm[k] = account[k] ?? ''; });
    accountModal.value = true;
};
const saveAccount = () => {
    const opts = { preserveScroll: true, onSuccess: () => { accountModal.value = false; } };
    editingAccount.value
        ? accountForm.put(route('banking.accounts.update', editingAccount.value.id), opts)
        : accountForm.post(route('banking.accounts.store'), opts);
};

// --- Importar ---
const importForm = useForm({ bank_account_id: props.summary?.bank_account_id ?? '', file: null, step: 'preview' });
const fileInput = ref(null);
const onFile = (e) => { importForm.file = e.target.files[0] ?? null; };
const submitImport = (step) => {
    importForm.step = step;
    importForm.post(route('banking.imports.store'), { preserveScroll: true, preserveState: true, forceFormData: true });
};
const preview = computed(() => props.summary && props.summary.dry_run ? props.summary : null);

const undoImport = (imp) => {
    if (!window.confirm(`¿Deshacer la importación de «${imp.file_name}»? Se borran sus movimientos.`)) return;
    router.post(route('banking.imports.undo', imp.id), {}, { preserveScroll: true });
};

// --- CSD (Facturama Multiemisor) ---
const csdEntity = ref(null);
const csdForm = useForm({ certificate: null, private_key: null, password: '' });
const openCsd = (entity) => { csdEntity.value = entity; csdForm.reset(); csdForm.clearErrors(); };
const saveCsd = () => {
    csdForm.post(route('banking.entities.csd', csdEntity.value.id), {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => { csdEntity.value = null; },
        onFinish: () => { csdForm.password = ''; },
    });
};
// --- e.firma (FIEL) para descargar del SAT ---
const fielEntity = ref(null);
const fielForm = useForm({ certificate: null, private_key: null, password: '' });
const openFiel = (entity) => { fielEntity.value = entity; fielForm.reset(); fielForm.clearErrors(); };
const saveFiel = () => fielForm.post(route('banking.entities.fiel', fielEntity.value.id), {
    preserveScroll: true, forceFormData: true,
    onSuccess: () => { fielEntity.value = null; },
    onFinish: () => { fielForm.password = ''; },
});
const removeFiel = (e) => {
    if (!window.confirm(`¿Borrar la e.firma de ${e.rfc}? Ya no se podrán bajar sus facturas del SAT.`)) return;
    router.delete(route('banking.entities.fiel.destroy', e.id), { preserveScroll: true });
};
const toggleAuto = (e) => router.post(route('banking.entities.sat-auto', e.id), { enabled: !e.sat_auto_download }, { preserveScroll: true });

const syncCsds = () => router.post(route('banking.entities.csd-sync'), {}, { preserveScroll: true });

const regimeShort = (code) => ({ '626': 'RESICO', '612': 'PF Act. Empresarial', '601': 'Persona moral' }[code] || code);
</script>

<template>
    <Head title="Bancos" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center justify-between flex-wrap gap-3">
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">Bancos</h2>
                <BankingTabs />
            </div>
        </template>

        <div class="py-8">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">

                <!-- Importar estado de cuenta -->
                <div class="bg-white rounded-lg shadow p-6">
                    <h3 class="font-semibold text-gray-800">Importar estado de cuenta</h3>
                    <p class="text-sm text-gray-500 mt-1">
                        Sube el PDF tal como lo da el banco (lectores: {{ banks.join(', ') }}), o la
                        <a :href="route('banking.template')" class="text-[#264ab3] underline">plantilla CSV</a>
                        para cualquier otro banco. Primero se revisa sin guardar nada.
                    </p>

                    <div v-if="!accounts.length" class="mt-4 text-sm text-amber-700 bg-amber-50 rounded p-3">
                        Primero da de alta un emisor y su cuenta bancaria (abajo).
                    </div>

                    <div v-else class="mt-4 grid md:grid-cols-3 gap-4 items-end">
                        <div>
                            <label class="block text-xs font-medium text-gray-600">Cuenta</label>
                            <select v-model="importForm.bank_account_id" class="mt-1 w-full rounded border-gray-300 text-sm">
                                <option value="">Escoge la cuenta…</option>
                                <option v-for="a in accounts.filter(a => a.is_active)" :key="a.id" :value="a.id">
                                    {{ a.entity }} · {{ a.alias }} ({{ a.bank }})
                                </option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600">Archivo (.pdf o .csv)</label>
                            <input ref="fileInput" type="file" accept=".pdf,.csv" @change="onFile" class="mt-1 w-full text-sm" />
                        </div>
                        <div class="flex gap-2">
                            <button type="button" @click="submitImport('preview')" :disabled="importForm.processing || !importForm.file || !importForm.bank_account_id"
                                class="px-4 py-2 rounded border border-[#264ab3] text-[#264ab3] text-sm disabled:opacity-40">
                                Revisar
                            </button>
                            <button v-if="preview && preview.imported > 0" type="button" @click="submitImport('import')" :disabled="importForm.processing || !importForm.file"
                                class="px-4 py-2 rounded bg-[#264ab3] text-white text-sm disabled:opacity-40">
                                Importar {{ preview.imported }} movimientos
                            </button>
                        </div>
                    </div>
                    <p v-if="importForm.errors.file" class="mt-3 text-sm text-rose-600 bg-rose-50 rounded p-3">{{ importForm.errors.file }}</p>
                    <p v-if="importForm.errors.bank_account_id" class="mt-2 text-sm text-rose-600">{{ importForm.errors.bank_account_id }}</p>

                    <!-- Vista previa -->
                    <div v-if="preview" class="mt-6 border-t pt-4">
                        <p class="text-sm text-gray-700">
                            <strong>{{ preview.file_name }}</strong> · {{ preview.period_start }} a {{ preview.period_end }} ·
                            {{ preview.read }} movimientos leídos, <strong>{{ preview.imported }} nuevos</strong>,
                            {{ preview.duplicated }} ya estaban.
                        </p>
                        <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mt-3 text-sm">
                            <div class="bg-emerald-50 rounded p-3"><div class="text-xs text-gray-500">Depósitos nuevos</div><div class="font-semibold">{{ preview.deposits }} · {{ fmt(preview.deposits_total) }}</div></div>
                            <div class="bg-gray-50 rounded p-3"><div class="text-xs text-gray-500">Retiros nuevos</div><div class="font-semibold">{{ preview.withdrawals }} · {{ fmt(preview.withdrawals_total) }}</div></div>
                            <div class="bg-blue-50 rounded p-3"><div class="text-xs text-gray-500">Con cliente reconocido</div><div class="font-semibold">{{ preview.with_client }}</div></div>
                            <div class="bg-blue-50 rounded p-3"><div class="text-xs text-gray-500">Con pago propuesto</div><div class="font-semibold">{{ preview.with_payment }}</div></div>
                        </div>
                        <ul v-if="preview.warnings.length" class="mt-3 text-xs text-amber-700 list-disc pl-5">
                            <li v-for="(w, i) in preview.warnings" :key="i">{{ w }}</li>
                        </ul>
                        <table v-if="preview.preview.length" class="mt-4 w-full text-sm">
                            <thead class="text-xs text-gray-500 uppercase"><tr>
                                <th class="text-left py-1">Fecha</th><th class="text-left">Ordenante</th><th class="text-right">Monto</th><th class="text-left pl-4">Propuesta</th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="(d, i) in preview.preview" :key="i" class="border-t">
                                    <td class="py-1.5">{{ d.date }}</td>
                                    <td class="truncate max-w-xs">{{ d.counterparty || '—' }}</td>
                                    <td class="text-right">{{ fmt(d.amount) }}</td>
                                    <td class="pl-4">
                                        <span v-if="d.client" class="text-gray-800">{{ d.client }}<span v-if="d.payment" class="text-gray-500"> · {{ d.payment }}</span></span>
                                        <span v-else class="text-gray-400">Sin identificar</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Emisores y cuentas -->
                <div class="bg-white rounded-lg shadow p-6">
                    <div class="flex items-center justify-between">
                        <div>
                            <h3 class="font-semibold text-gray-800">Emisores (multiemisor)</h3>
                            <p class="text-sm text-gray-500">Cada RFC con el que se factura y sus cuentas bancarias.</p>
                        </div>
                        <div class="flex gap-2">
                            <button v-if="facturama.configured" @click="syncCsds" class="px-3 py-1.5 rounded border border-gray-300 text-gray-700 text-sm" title="Consulta en Facturama qué RFC tienen CSD">Verificar con Facturama</button>
                            <button @click="openEntity()" class="px-3 py-1.5 rounded bg-[#264ab3] text-white text-sm">+ Emisor</button>
                        </div>
                    </div>
                    <p v-if="!facturama.configured" class="mt-3 text-sm text-amber-700 bg-amber-50 rounded p-3">
                        Facturama no está configurado: faltan FACTURAMA_API_USER y FACTURAMA_API_PASSWORD en el entorno del servidor.
                    </p>
                    <p v-else class="mt-2 text-xs text-gray-500">Facturama: {{ facturama.mode === 'production' ? 'producción' : 'sandbox (pruebas, no válido ante el SAT)' }}.</p>
                    <p v-if="$page.props.errors.csd" class="mt-3 text-sm text-rose-700 bg-rose-50 rounded p-3">{{ $page.props.errors.csd }}</p>
                    <p v-if="$page.props.errors.fiel && !fielEntity" class="mt-3 text-sm text-rose-700 bg-rose-50 rounded p-3">{{ $page.props.errors.fiel }}</p>

                    <div v-if="!entities.length" class="mt-4 text-sm text-gray-500">Aún no hay emisores.</div>

                    <div v-for="e in entities" :key="e.id" class="mt-4 border rounded-lg p-4" :class="{ 'opacity-60': !e.is_active }">
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <p class="font-semibold text-gray-800">{{ e.name }} <span class="ml-2 text-xs px-2 py-0.5 rounded bg-gray-100 text-gray-600">{{ regimeShort(e.tax_regime) }}</span></p>
                                <p class="text-sm text-gray-500">{{ e.legal_name }} · {{ e.rfc }} <span v-if="e.tax_zip_code">· CP {{ e.tax_zip_code }}</span></p>
                                <p class="text-xs mt-1">
                                    <span v-if="e.csd_uploaded_at" class="text-emerald-700">✓ CSD en Facturama (desde {{ e.csd_uploaded_at.slice(0, 10) }}) · {{ e.clients_count }} clientes</span>
                                    <span v-else class="text-amber-700">Sin CSD: todavía no puede timbrar</span>
                                    <span v-if="!e.tax_zip_code" class="text-rose-600"> · falta CP fiscal (lugar de expedición)</span>
                                </p>
                                <p class="text-xs mt-0.5">
                                    <template v-if="e.has_fiel">
                                        <span class="text-emerald-700">✓ e.firma vigente hasta {{ e.fiel_valid_until?.slice(0, 10) }}</span>
                                        · <label class="inline-flex items-center gap-1 cursor-pointer"><input type="checkbox" :checked="e.sat_auto_download" @change="toggleAuto(e)" class="rounded h-3 w-3" /> bajar del SAT cada día</label>
                                        · <button @click="removeFiel(e)" class="text-gray-400 hover:text-rose-600">borrar e.firma</button>
                                    </template>
                                    <span v-else class="text-gray-500">Sin e.firma: no se bajan sus facturas recibidas del SAT</span>
                                </p>
                            </div>
                            <div class="flex gap-2 text-sm">
                                <button @click="openFiel(e)" class="text-gray-700 hover:underline">{{ e.has_fiel ? 'Reemplazar e.firma' : 'Subir e.firma' }}</button>
                                <button v-if="facturama.configured" @click="openCsd(e)" class="text-purple-700 hover:underline">{{ e.csd_uploaded_at ? 'Reemplazar CSD' : 'Subir CSD' }}</button>
                                <button @click="openAccount(e)" class="text-[#264ab3] hover:underline">+ Cuenta</button>
                                <button @click="openEntity(e)" class="text-gray-500 hover:underline">Editar</button>
                            </div>
                        </div>
                        <table v-if="e.bank_accounts.length" class="mt-3 w-full text-sm">
                            <tbody>
                                <tr v-for="a in e.bank_accounts" :key="a.id" class="border-t" :class="{ 'opacity-50': !a.is_active }">
                                    <td class="py-1.5">{{ a.alias }}</td>
                                    <td>{{ a.bank }}</td>
                                    <td class="text-gray-500">{{ a.clabe || a.account_number || '—' }}</td>
                                    <td class="text-gray-500">{{ a.currency }}</td>
                                    <td class="text-gray-500">{{ a.movements_count }} movimientos</td>
                                    <td class="text-right"><button @click="openAccount(e, a)" class="text-gray-500 hover:underline">Editar</button></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Importaciones -->
                <div class="bg-white rounded-lg shadow p-6">
                    <h3 class="font-semibold text-gray-800">Importaciones recientes</h3>
                    <p v-if="$page.props.errors.import" class="mt-2 text-sm text-rose-600">{{ $page.props.errors.import }}</p>
                    <table v-if="imports.length" class="mt-3 w-full text-sm">
                        <thead class="text-xs text-gray-500 uppercase"><tr>
                            <th class="text-left py-1">Archivo</th><th class="text-left">Cuenta</th><th class="text-left">Periodo</th>
                            <th class="text-right">Nuevos</th><th class="text-right">Conciliados</th><th class="text-left pl-4">Subió</th><th></th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="imp in imports" :key="imp.id" class="border-t" :class="{ 'line-through text-gray-400': imp.undone_at }">
                                <td class="py-1.5 truncate max-w-xs">{{ imp.file_name }}</td>
                                <td>{{ imp.account }}</td>
                                <td>{{ imp.period_start }} – {{ imp.period_end }}</td>
                                <td class="text-right">{{ imp.rows_imported }}</td>
                                <td class="text-right">{{ imp.reconciled }}</td>
                                <td class="pl-4">{{ imp.user }}</td>
                                <td class="text-right space-x-3">
                                    <template v-if="!imp.undone_at">
                                        <Link :href="route('banking.reconcile', { import: imp.id, status: 'todos' })" class="text-[#264ab3] hover:underline">Ver</Link>
                                        <button @click="undoImport(imp)" class="text-rose-600 hover:underline">Deshacer</button>
                                    </template>
                                    <span v-else class="text-xs">deshecha</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="mt-2 text-sm text-gray-500">Aún no se ha importado nada.</p>
                </div>
            </div>
        </div>

        <!-- Modal emisor -->
        <Modal :show="entityModal" @close="entityModal = false" max-width="lg">
            <form @submit.prevent="saveEntity" class="p-6 space-y-3">
                <h3 class="font-semibold text-lg">{{ editingEntity ? 'Editar emisor' : 'Nuevo emisor' }}</h3>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Nombre corto</label>
                    <input v-model="entityForm.name" class="mt-1 w-full rounded border-gray-300 text-sm" placeholder="Ej. Luna RESICO" />
                    <p v-if="entityForm.errors.name" class="text-xs text-rose-600">{{ entityForm.errors.name }}</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Nombre o razón social (como en la constancia del SAT)</label>
                    <input v-model="entityForm.legal_name" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    <p class="text-xs text-gray-500 mt-1">Exactamente como en la constancia de situación fiscal; en persona moral, sin «SA de CV» (se quita solo al timbrar).</p>
                    <p v-if="entityForm.errors.legal_name" class="text-xs text-rose-600">{{ entityForm.errors.legal_name }}</p>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">RFC</label>
                        <input v-model="entityForm.rfc" class="mt-1 w-full rounded border-gray-300 text-sm uppercase" maxlength="13" />
                        <p v-if="entityForm.errors.rfc" class="text-xs text-rose-600">{{ entityForm.errors.rfc }}</p>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">CP fiscal</label>
                        <input v-model="entityForm.tax_zip_code" class="mt-1 w-full rounded border-gray-300 text-sm" maxlength="5" />
                        <p v-if="entityForm.errors.tax_zip_code" class="text-xs text-rose-600">{{ entityForm.errors.tax_zip_code }}</p>
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Régimen fiscal</label>
                    <select v-model="entityForm.tax_regime" @change="onRegime" class="mt-1 w-full rounded border-gray-300 text-sm">
                        <option v-for="(label, code) in taxRegimes" :key="code" :value="code">{{ code }} — {{ label }}</option>
                    </select>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Tipo de persona</label>
                        <select v-model="entityForm.person_type" class="mt-1 w-full rounded border-gray-300 text-sm">
                            <option value="fisica">Física</option>
                            <option value="moral">Moral</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Serie de facturas</label>
                        <input v-model="entityForm.invoice_series" class="mt-1 w-full rounded border-gray-300 text-sm" maxlength="10" placeholder="Opcional" />
                    </div>
                </div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="entityForm.is_active" class="rounded" /> Activo</label>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="entityModal = false" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button type="submit" :disabled="entityForm.processing" class="px-4 py-2 rounded bg-[#264ab3] text-white text-sm">Guardar</button>
                </div>
            </form>
        </Modal>

        <!-- Modal cuenta -->
        <Modal :show="accountModal" @close="accountModal = false" max-width="lg">
            <form @submit.prevent="saveAccount" class="p-6 space-y-3">
                <h3 class="font-semibold text-lg">{{ editingAccount ? 'Editar cuenta' : 'Nueva cuenta bancaria' }}</h3>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Banco</label>
                        <input v-model="accountForm.bank" list="known-banks" class="mt-1 w-full rounded border-gray-300 text-sm" />
                        <datalist id="known-banks"><option v-for="b in banks" :key="b" :value="b" /></datalist>
                        <p v-if="accountForm.errors.bank" class="text-xs text-rose-600">{{ accountForm.errors.bank }}</p>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Alias</label>
                        <input v-model="accountForm.alias" class="mt-1 w-full rounded border-gray-300 text-sm" placeholder="Ej. Banamex Priority" />
                        <p v-if="accountForm.errors.alias" class="text-xs text-rose-600">{{ accountForm.errors.alias }}</p>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-600">Número de cuenta</label>
                        <input v-model="accountForm.account_number" class="mt-1 w-full rounded border-gray-300 text-sm" />
                        <p v-if="accountForm.errors.account_number" class="text-xs text-rose-600">{{ accountForm.errors.account_number }}</p>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600">CLABE</label>
                        <input v-model="accountForm.clabe" class="mt-1 w-full rounded border-gray-300 text-sm" maxlength="18" />
                        <p v-if="accountForm.errors.clabe" class="text-xs text-rose-600">{{ accountForm.errors.clabe }}</p>
                    </div>
                </div>
                <p class="text-xs text-gray-500">Con la CLABE capturada, el sistema rechaza un estado de cuenta que sea de otra cuenta.</p>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Moneda</label>
                    <select v-model="accountForm.currency" class="mt-1 w-full rounded border-gray-300 text-sm">
                        <option value="MXN">MXN</option><option value="USD">USD</option>
                    </select>
                </div>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="accountForm.is_active" class="rounded" /> Activa</label>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="accountModal = false" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button type="submit" :disabled="accountForm.processing" class="px-4 py-2 rounded bg-[#264ab3] text-white text-sm">Guardar</button>
                </div>
            </form>
        </Modal>
        <!-- Modal CSD -->
        <Modal :show="!!csdEntity" @close="csdEntity = null" max-width="lg">
            <form v-if="csdEntity" @submit.prevent="saveCsd" class="p-6 space-y-3">
                <h3 class="font-semibold text-lg">CSD de {{ csdEntity.name }} ({{ csdEntity.rfc }})</h3>
                <p class="text-sm text-gray-500">
                    Es el <strong>Certificado de Sello Digital</strong> que se tramita en el SAT con CertiSAT (no la e.firma).
                    Los archivos y la contraseña se mandan directo a Facturama, que es quien sella; el sistema no los guarda.
                </p>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Certificado (.cer)</label>
                    <input type="file" accept=".cer" @change="e => csdForm.certificate = e.target.files[0]" class="mt-1 w-full text-sm" />
                    <p v-if="csdForm.errors.certificate" class="text-xs text-rose-600">{{ csdForm.errors.certificate }}</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Llave privada (.key)</label>
                    <input type="file" accept=".key" @change="e => csdForm.private_key = e.target.files[0]" class="mt-1 w-full text-sm" />
                    <p v-if="csdForm.errors.private_key" class="text-xs text-rose-600">{{ csdForm.errors.private_key }}</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Contraseña de la llave</label>
                    <input type="password" v-model="csdForm.password" autocomplete="off" class="mt-1 w-full rounded border-gray-300 text-sm" />
                    <p v-if="csdForm.errors.password" class="text-xs text-rose-600">{{ csdForm.errors.password }}</p>
                </div>
                <p v-if="$page.props.errors.csd" class="text-sm text-rose-700 bg-rose-50 rounded p-3">{{ $page.props.errors.csd }}</p>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="csdEntity = null" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button type="submit" :disabled="csdForm.processing || !csdForm.certificate || !csdForm.private_key || !csdForm.password" class="px-4 py-2 rounded bg-purple-700 text-white text-sm disabled:opacity-40">Subir a Facturama</button>
                </div>
            </form>
        </Modal>
        <!-- Modal e.firma -->
        <Modal :show="!!fielEntity" @close="fielEntity = null" max-width="lg">
            <form v-if="fielEntity" @submit.prevent="saveFiel" class="p-6 space-y-3">
                <h3 class="font-semibold text-lg">e.firma de {{ fielEntity.name }} ({{ fielEntity.rfc }})</h3>
                <p class="text-sm text-gray-500">
                    La <strong>e.firma (FIEL)</strong>, no el CSD. Sirve para pedir al SAT las facturas recibidas.
                    Se guarda en el servidor con la llave y la contraseña <strong>cifradas</strong>; nunca se muestra ni se descarga.
                    Con ella se puede firmar ante el SAT a nombre de {{ fielEntity.legal_name }}: súbela solo si estás de acuerdo.
                </p>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Certificado (.cer)</label>
                    <input type="file" accept=".cer" @change="e => fielForm.certificate = e.target.files[0]" class="mt-1 w-full text-sm" />
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Llave privada (.key)</label>
                    <input type="file" accept=".key" @change="e => fielForm.private_key = e.target.files[0]" class="mt-1 w-full text-sm" />
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600">Contraseña de la e.firma</label>
                    <input type="password" v-model="fielForm.password" autocomplete="off" class="mt-1 w-full rounded border-gray-300 text-sm" />
                </div>
                <p v-for="(e, k) in fielForm.errors" :key="k" class="text-xs text-rose-600">{{ e }}</p>
                <p v-if="$page.props.errors.fiel" class="text-sm text-rose-700 bg-rose-50 rounded p-3">{{ $page.props.errors.fiel }}</p>
                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" @click="fielEntity = null" class="px-4 py-2 text-sm text-gray-600">Cancelar</button>
                    <button type="submit" :disabled="fielForm.processing || !fielForm.certificate || !fielForm.private_key || !fielForm.password" class="px-4 py-2 rounded bg-[#264ab3] text-white text-sm disabled:opacity-40">Guardar e.firma</button>
                </div>
            </form>
        </Modal>
    </AuthenticatedLayout>
</template>
