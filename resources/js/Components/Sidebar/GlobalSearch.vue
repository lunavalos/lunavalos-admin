<script setup>
import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import {
    MagnifyingGlassIcon, InboxIcon, ReceiptPercentIcon, ClipboardDocumentListIcon,
    DocumentCheckIcon, UsersIcon, ArrowRightIcon,
} from '@heroicons/vue/24/outline';

const props = defineProps({
    show: { type: Boolean, default: false },
    // Grupos del menú ya filtrados por rol: alimentan los atajos "Ir a…".
    navigation: { type: Array, default: () => [] },
});

const emit = defineEmits(['close']);

const TYPES = {
    page:     { label: 'Ir a',          icon: ArrowRightIcon },
    ticket:   { label: 'Tickets',       icon: InboxIcon },
    invoice:  { label: 'Facturas',      icon: ReceiptPercentIcon },
    quote:    { label: 'Cotizaciones',  icon: ClipboardDocumentListIcon },
    contract: { label: 'Contratos',     icon: DocumentCheckIcon },
    client:   { label: 'Clientes',      icon: UsersIcon },
};

const query = ref('');
const remote = ref([]);
const loading = ref(false);
const activeIndex = ref(0);
const input = ref(null);
let controller = null;
let timer = null;

const normalize = (s) => (s ?? '').toString().normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

const pageResults = computed(() => {
    const q = normalize(query.value.trim());
    if (!q) return [];
    const seen = new Set();
    return props.navigation.flatMap((group) =>
        group.items
            .filter((item) => normalize(item.label).includes(q) || normalize(group.label).includes(q))
            .map((item) => ({
                type: 'page',
                id: item.url,
                title: item.label,
                subtitle: group.label ?? 'General',
                url: item.url,
            })),
    ).filter((r) => (seen.has(r.url) ? false : seen.add(r.url))).slice(0, 5);
});

const flatResults = computed(() => [...pageResults.value, ...remote.value]);

const sections = computed(() => {
    const out = [];
    flatResults.value.forEach((result, index) => {
        let section = out.find((s) => s.type === result.type);
        if (!section) {
            section = { type: result.type, ...TYPES[result.type], items: [] };
            out.push(section);
        }
        section.items.push({ ...result, index });
    });
    return out;
});

const search = (term) => {
    controller?.abort();
    if (term.length < 2) {
        remote.value = [];
        loading.value = false;
        return;
    }
    controller = new AbortController();
    loading.value = true;
    axios.get(route('search'), { params: { q: term }, signal: controller.signal })
        .then(({ data }) => {
            remote.value = data.results ?? [];
            loading.value = false;
        })
        .catch((error) => {
            if (axios.isCancel(error)) return;
            remote.value = [];
            loading.value = false;
        });
};

watch(query, (value) => {
    activeIndex.value = 0;
    clearTimeout(timer);
    timer = setTimeout(() => search(value.trim()), 250);
});

watch(() => props.show, async (open) => {
    if (open) {
        await nextTick();
        input.value?.focus();
        input.value?.select();
    } else {
        controller?.abort();
    }
});

const close = () => emit('close');

const go = (result) => {
    if (!result) return;
    close();
    query.value = '';
    remote.value = [];
    router.visit(result.url);
};

const onKeydown = (e) => {
    const total = flatResults.value.length;
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (total) activeIndex.value = (activeIndex.value + 1) % total;
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (total) activeIndex.value = (activeIndex.value - 1 + total) % total;
    } else if (e.key === 'Enter') {
        e.preventDefault();
        go(flatResults.value[activeIndex.value]);
    } else if (e.key === 'Escape') {
        e.preventDefault();
        close();
    }
};

watch(activeIndex, async (i) => {
    await nextTick();
    document.querySelector(`[data-search-index="${i}"]`)?.scrollIntoView({ block: 'nearest' });
});

onBeforeUnmount(() => {
    clearTimeout(timer);
    controller?.abort();
});
</script>

<template>
    <Teleport to="body">
        <Transition
            enter-active-class="transition duration-150 ease-out"
            enter-from-class="opacity-0"
            leave-active-class="transition duration-100 ease-in"
            leave-to-class="opacity-0"
        >
            <div v-if="show" class="fixed inset-0 z-50 flex items-start justify-center p-4 pt-[10vh] sm:pt-[15vh]" role="dialog" aria-modal="true" aria-label="Buscar">
                <div class="absolute inset-0 bg-zinc-900/50 backdrop-blur-sm" @click="close"></div>

                <div class="relative w-full max-w-xl overflow-hidden rounded-xl bg-white dark:bg-zinc-900 shadow-2xl ring-1 ring-black/5 dark:ring-white/10">
                    <div class="flex items-center gap-3 border-b border-gray-100 dark:border-zinc-800 px-4">
                        <MagnifyingGlassIcon class="h-5 w-5 shrink-0 text-gray-400" />
                        <input
                            ref="input"
                            v-model="query"
                            type="search"
                            autocomplete="off"
                            placeholder="Buscar tickets, facturas, clientes…"
                            class="h-14 w-full border-0 bg-transparent p-0 text-sm text-gray-800 dark:text-gray-100 placeholder:text-gray-400 focus:ring-0"
                            @keydown="onKeydown"
                        />
                        <kbd class="hidden sm:inline-flex items-center rounded border border-gray-200 dark:border-zinc-700 px-1.5 py-0.5 text-[10px] font-medium text-gray-400">Esc</kbd>
                    </div>

                    <div class="max-h-[60vh] overflow-y-auto custom-scrollbar py-2">
                        <p v-if="!query.trim()" class="px-4 py-6 text-center text-sm text-gray-400">
                            Escribe al menos 2 caracteres. Puedes buscar por número (<span class="font-mono">#123</span>), folio, UUID o nombre de cliente.
                        </p>

                        <template v-else>
                            <div v-for="section in sections" :key="section.type" class="mb-1">
                                <p class="px-4 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-wider text-gray-400">{{ section.label }}</p>
                                <button
                                    v-for="item in section.items"
                                    :key="`${item.type}-${item.id}`"
                                    type="button"
                                    :data-search-index="item.index"
                                    @click="go(item)"
                                    @mousemove="activeIndex = item.index"
                                    :class="[
                                        'flex w-full items-center gap-3 px-4 py-2 text-left transition-colors',
                                        activeIndex === item.index ? 'bg-blue-50 dark:bg-blue-900/20' : '',
                                    ]"
                                >
                                    <component :is="section.icon" :class="['h-5 w-5 shrink-0', activeIndex === item.index ? 'text-[#264ab3] dark:text-blue-400' : 'text-gray-400']" />
                                    <span class="min-w-0 flex-1">
                                        <span class="block truncate text-sm font-medium text-gray-800 dark:text-gray-100">{{ item.title }}</span>
                                        <span v-if="item.subtitle" class="block truncate text-xs text-gray-500 dark:text-zinc-400">{{ item.subtitle }}</span>
                                    </span>
                                </button>
                            </div>

                            <p v-if="loading" class="px-4 py-3 text-center text-xs text-gray-400">Buscando…</p>
                            <p v-else-if="!flatResults.length && query.trim().length >= 2" class="px-4 py-6 text-center text-sm text-gray-400">
                                Sin resultados para “{{ query.trim() }}”.
                            </p>
                        </template>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
