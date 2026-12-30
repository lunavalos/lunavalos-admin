<script setup>
import { ref, computed, onMounted } from 'vue';
import { Link } from '@inertiajs/vue3';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import { MagnifyingGlassIcon, ChevronDownIcon, XMarkIcon } from '@heroicons/vue/24/outline';
import { isItemActive } from './navigation';

const props = defineProps({
    navigation: { type: Array, required: true },
    // Escritorio: ancho completo (true) o solo iconos (false).
    expanded: { type: Boolean, default: true },
    // Móvil: cajón abierto sobre el contenido.
    mobileOpen: { type: Boolean, default: false },
});

const emit = defineEmits(['close-mobile', 'open-search']);

// En móvil el cajón siempre muestra etiquetas; en escritorio depende del modo.
const showLabels = computed(() => props.mobileOpen || props.expanded);

// Grupos plegados por el usuario. El grupo con la pantalla actual se
// muestra siempre abierto para no "perder" dónde estás.
const STORAGE_KEY = 'sidebarCollapsedGroups';
const collapsed = ref([]);

onMounted(() => {
    try {
        collapsed.value = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '[]');
    } catch {
        collapsed.value = [];
    }
});

const groupHasActive = (group) => group.items.some(isItemActive);

const isGroupOpen = (group) =>
    !showLabels.value || !group.label || groupHasActive(group) || !collapsed.value.includes(group.key);

const toggleGroup = (group) => {
    if (groupHasActive(group)) return;
    const i = collapsed.value.indexOf(group.key);
    if (i === -1) collapsed.value.push(group.key);
    else collapsed.value.splice(i, 1);
    localStorage.setItem(STORAGE_KEY, JSON.stringify(collapsed.value));
};

const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform);
</script>

<template>
    <!-- Fondo del cajón móvil -->
    <Transition
        enter-active-class="transition-opacity duration-200"
        enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-200"
        leave-to-class="opacity-0"
    >
        <div
            v-if="mobileOpen"
            class="fixed inset-0 z-40 bg-zinc-900/50 backdrop-blur-sm md:hidden"
            aria-hidden="true"
            @click="emit('close-mobile')"
        ></div>
    </Transition>

    <aside
        :class="[
            'bg-white dark:bg-zinc-900 border-r border-gray-200 dark:border-zinc-800 flex flex-col',
            // Móvil: cajón fijo fuera de pantalla, no ocupa espacio.
            'fixed inset-y-0 left-0 z-50 w-72 transform transition-transform duration-300 ease-in-out',
            mobileOpen ? 'translate-x-0 shadow-2xl' : '-translate-x-full',
            // Escritorio: en el flujo normal, ancho según el modo.
            'md:static md:z-20 md:translate-x-0 md:shadow-none md:transition-[width]',
            expanded ? 'md:w-64' : 'md:w-20',
        ]"
        aria-label="Menú principal"
    >
        <!-- Cabecera solo en móvil (el topbar queda detrás del cajón) -->
        <div class="flex h-16 shrink-0 items-center justify-between border-b border-gray-200 dark:border-zinc-800 px-4 md:hidden">
            <Link :href="route('dashboard')" class="flex items-center">
                <ApplicationLogo class="h-8 w-auto dark:brightness-200" />
            </Link>
            <button
                type="button"
                class="rounded-md p-2 text-gray-500 hover:bg-gray-100 dark:hover:bg-zinc-800"
                aria-label="Cerrar menú"
                @click="emit('close-mobile')"
            >
                <XMarkIcon class="h-6 w-6" />
            </button>
        </div>

        <!-- Buscador -->
        <div :class="['shrink-0 pt-4', showLabels ? 'px-3' : 'px-3 flex justify-center']">
            <button
                type="button"
                @click="emit('open-search')"
                :title="showLabels ? '' : 'Buscar'"
                :class="[
                    'flex items-center rounded-md border border-gray-200 dark:border-zinc-700 bg-gray-50 dark:bg-zinc-800/60 text-gray-400 hover:border-[#264ab3]/40 hover:text-[#264ab3] dark:hover:text-blue-400 transition-colors',
                    showLabels ? 'w-full gap-2 px-3 py-2 text-sm' : 'justify-center p-2.5',
                ]"
            >
                <MagnifyingGlassIcon class="h-5 w-5 shrink-0" />
                <template v-if="showLabels">
                    <span class="flex-1 text-left">Buscar…</span>
                    <kbd class="hidden md:inline-flex rounded border border-gray-200 dark:border-zinc-700 px-1.5 text-[10px] font-medium">{{ isMac ? '⌘' : 'Ctrl' }} K</kbd>
                </template>
            </button>
        </div>

        <!-- Navegación -->
        <nav class="flex-1 overflow-y-auto custom-scrollbar py-3">
            <div v-for="(group, gi) in navigation" :key="group.key" :class="gi > 0 ? 'mt-3' : ''">
                <!-- Título del grupo (plegable) -->
                <button
                    v-if="group.label && showLabels"
                    type="button"
                    @click="toggleGroup(group)"
                    :aria-expanded="isGroupOpen(group)"
                    class="group/header flex w-full items-center justify-between px-6 pb-1 pt-1 text-[11px] font-semibold uppercase tracking-wider text-gray-400 dark:text-zinc-500 hover:text-gray-600 dark:hover:text-zinc-300"
                >
                    <span>{{ group.label }}</span>
                    <ChevronDownIcon
                        v-if="!groupHasActive(group)"
                        :class="['h-3.5 w-3.5 transition-transform', isGroupOpen(group) ? '' : '-rotate-90']"
                    />
                </button>
                <!-- En modo compacto, un separador en lugar del título -->
                <div v-else-if="group.label" class="mx-5 mb-2 border-t border-gray-100 dark:border-zinc-800"></div>

                <ul v-show="isGroupOpen(group)" class="space-y-0.5 px-3">
                    <li v-for="item in group.items" :key="item.url">
                        <Link
                            :href="item.url"
                            :title="showLabels ? '' : item.label"
                            :aria-current="isItemActive(item) ? 'page' : undefined"
                            :class="[
                                isItemActive(item)
                                    ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold'
                                    : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                'flex items-center rounded-md text-sm transition-colors duration-150',
                                showLabels ? 'gap-3 px-3 py-2' : 'justify-center py-2.5',
                            ]"
                        >
                            <component :is="item.icon" class="h-5 w-5 shrink-0" aria-hidden="true" />
                            <span v-if="showLabels" class="truncate">{{ item.label }}</span>
                        </Link>
                    </li>
                </ul>
            </div>
        </nav>
    </aside>
</template>
