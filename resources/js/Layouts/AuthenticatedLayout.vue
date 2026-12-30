<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    Bars3Icon, BellIcon, SunIcon, MoonIcon, EyeIcon, ArrowUturnLeftIcon, MagnifyingGlassIcon,
} from '@heroicons/vue/24/outline';
import AppSidebar from '@/Components/Sidebar/AppSidebar.vue';
import GlobalSearch from '@/Components/Sidebar/GlobalSearch.vue';
import { buildNavigation } from '@/Components/Sidebar/navigation';
import Toast from '@/Components/Toast.vue';

const page = usePage();

const notifications = ref([]);

// Marca TODAS las notificaciones como leídas (botón "Marcar como leídas")
const markAllAsRead = () => {
    router.post(route('notifications.markAsRead'), {}, {
        preserveScroll: true,
        onSuccess: () => {
            // Inertia refresca las props, el conteo se actualiza solo
        }
    });
};

// Marca UNA notificación como leída y navega al ticket relacionado
const markOneAsRead = (notif) => {
    // Generamos la URL en el frontend con Ziggy para evitar problemas con APP_URL
    // (que puede ser http://localhost aunque el app corra en otro host)
    const ticketId = notif.data?.ticket_id || null;
    const destination = ticketId
        ? route('tickets.show', ticketId)
        : (notif.data?.url || null);

    router.post(route('notifications.markOneRead', { id: notif.id }), {}, {
        preserveScroll: false,
        onSuccess: () => {
            if (destination) {
                router.visit(destination);
            }
        }
    });
};

// --- Modo "Ver como rol" (depuración de permisos) -------------------------
// El backend (App\Support\RolePreview) sustituye en memoria los roles del
// usuario, así que el menú y las pantallas se pintan exactamente como los ve
// el rol elegido. El estado llega en la prop compartida `role_preview` y se
// calcula con los roles REALES: por eso el botón de salir nunca desaparece.
const rolePreview = computed(() => page.props?.role_preview ?? {
    can_preview: false, active: false, roles: [], client: null,
    real_roles: [], available: [], can_bind_client: false,
});

// Selección en curso dentro del menú. Arranca desde lo que ya está aplicado
// para poder ajustar un preview activo sin volver a armarlo desde cero.
const selectedRoles = ref([...(page.props?.role_preview?.roles ?? [])]);
const selectedClientId = ref(page.props?.role_preview?.client?.id ?? null);

const toggleRole = (role) => {
    const i = selectedRoles.value.indexOf(role);
    if (i === -1) selectedRoles.value.push(role);
    else selectedRoles.value.splice(i, 1);
};

// El catálogo de clientes es una prop opcional: no viaja en cada visita, se
// pide la primera vez que se abre el menú.
const previewClients = computed(() => page.props?.role_preview_clients ?? []);
const clientsLoaded = ref(false);

const loadPreviewClients = () => {
    if (clientsLoaded.value || !rolePreview.value.can_bind_client) return;
    clientsLoaded.value = true;
    router.reload({ only: ['role_preview_clients'] });
};

const applyRolePreview = () => {
    if (!selectedRoles.value.length) return;
    router.post(route('role-preview.store'), {
        roles: selectedRoles.value,
        client_id: selectedClientId.value || null,
    });
};

const exitRolePreview = () => {
    selectedRoles.value = [];
    selectedClientId.value = null;
    router.delete(route('role-preview.destroy'));
};

// Menú agrupado y filtrado por rol (ver Components/Sidebar/navigation.js).
const navigation = computed(() => buildNavigation(page.props?.auth?.user));

// Escritorio: ancho completo o solo iconos (persistido).
// Móvil: el sidebar no ocupa espacio; se abre como cajón sobre el contenido.
const isSidebarExpanded = ref(true);
const isMobileSidebarOpen = ref(false);
const isDesktop = () => window.matchMedia('(min-width: 768px)').matches;

const toggleSidebar = () => {
    if (!isDesktop()) {
        isMobileSidebarOpen.value = !isMobileSidebarOpen.value;
        return;
    }
    isSidebarExpanded.value = !isSidebarExpanded.value;
    localStorage.setItem('sidebarExpanded', isSidebarExpanded.value);
};

// Buscador global: botón del sidebar, lupa del topbar en móvil y Ctrl/⌘+K.
const isSearchOpen = ref(false);
const openSearch = () => {
    isMobileSidebarOpen.value = false;
    isSearchOpen.value = true;
};

const onGlobalKeydown = (e) => {
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        isSearchOpen.value ? (isSearchOpen.value = false) : openSearch();
    } else if (e.key === 'Escape' && isMobileSidebarOpen.value) {
        isMobileSidebarOpen.value = false;
    }
};

const onResize = () => {
    if (isDesktop()) isMobileSidebarOpen.value = false;
};

// Al navegar desde el cajón móvil, se cierra solo.
const removeNavigateListener = router.on('navigate', () => {
    isMobileSidebarOpen.value = false;
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onGlobalKeydown);
    window.removeEventListener('resize', onResize);
    removeNavigateListener();
});

const isDarkMode = ref(false);

const toggleDarkMode = () => {
    isDarkMode.value = !isDarkMode.value;
    if (isDarkMode.value) {
        document.documentElement.classList.add('dark');
        localStorage.setItem('darkMode', 'true');
    } else {
        document.documentElement.classList.remove('dark');
        localStorage.setItem('darkMode', 'false');
    }
};

onMounted(() => {
    window.addEventListener('keydown', onGlobalKeydown);
    window.addEventListener('resize', onResize);

    const savedSidebarState = localStorage.getItem('sidebarExpanded');
    if (savedSidebarState !== null) {
        isSidebarExpanded.value = savedSidebarState === 'true';
    }

    const savedDarkMode = localStorage.getItem('darkMode');
    if (savedDarkMode === 'true' || (!savedDarkMode && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
        isDarkMode.value = true;
        document.documentElement.classList.add('dark');
    }

    const authUser = page.props?.auth?.user;
    const authNotifications = page.props?.auth?.notifications ?? [];

    if (authUser && window.Echo?.private) {
        try {
            window.Echo.private(`App.Models.User.${authUser.id}`)
                .notification((notification) => {
                    console.log('Real-time notification received:', notification);

                    // Evitar duplicados: solo agregar si el ID no existe ya en el array
                    const alreadyExists = authNotifications.some(n => n.id === notification.id);
                    if (!alreadyExists) {
                        page.props.auth.notifications.unshift({
                            id: notification.id,
                            data: notification,
                            created_at: new Date().toISOString(),
                            read_at: null
                        });
                    }

                    // Notificación visual del navegador (si tiene permisos)
                    if ("Notification" in window && Notification.permission === "granted") {
                        new Notification(notification.title, {
                            body: notification.message
                        });
                    }
                });
        } catch (error) {
            console.warn('Echo subscription skipped because it is not available or failed:', error);
        }
    }
});

</script>

<template>
    <div class="flex flex-col h-screen bg-[#f9fafb] dark:bg-zinc-950 font-sans overflow-hidden transition-colors duration-300">
        
        <!-- Topbar: spans full width -->
        <header class="h-14 md:h-16 bg-white dark:bg-zinc-900 flex items-center justify-between gap-2 px-2 sm:px-6 border-b border-gray-200 dark:border-zinc-800 z-30 shrink-0">
            <div class="flex items-center min-w-0">
                <!-- Sidebar Toggle -->
                <button
                    type="button"
                    @click="toggleSidebar"
                    aria-label="Mostrar u ocultar menú"
                    class="p-1.5 md:p-2 mr-2 md:mr-3 shrink-0 bg-white dark:bg-zinc-800 border border-gray-200 dark:border-zinc-700 text-[#264ab3] dark:text-blue-400 shadow-sm hover:bg-gray-50 dark:hover:bg-zinc-700 focus:outline-none rounded-md transition-colors"
                >
                    <Bars3Icon class="h-5 w-5 md:h-6 md:w-6"/>
                </button>
                <!-- Logo -->
                <Link :href="route('dashboard')" class="flex items-center min-w-0">
                    <ApplicationLogo class="h-6 md:h-8 w-auto max-w-[120px] md:max-w-none dark:brightness-200" />
                </Link>
            </div>

            <!-- Notifications & DarkMode & User Dropdown -->
            <div class="flex items-center gap-1 sm:gap-3 shrink-0">

                <!-- Buscador en móvil (el sidebar está oculto) -->
                <button
                    type="button"
                    @click="openSearch"
                    class="md:hidden p-1.5 text-gray-400 hover:text-[#264ab3] dark:hover:text-blue-400 transition-colors focus:outline-none bg-gray-50 dark:bg-zinc-800 rounded-full"
                    aria-label="Buscar"
                >
                    <MagnifyingGlassIcon class="h-5 w-5" />
                </button>
                
                <!-- Ver como… (depuración de permisos) -->
                <div v-if="rolePreview.can_preview" class="relative">
                    <Dropdown align="right" width="80">
                        <template #trigger>
                            <button
                                type="button"
                                @click="loadPreviewClients"
                                :title="rolePreview.active ? `Viendo como ${rolePreview.roles.join(' + ')}` : 'Ver el sistema como otro rol'"
                                :class="[
                                    'relative p-1.5 md:p-2 rounded-full transition-colors focus:outline-none',
                                    rolePreview.active
                                        ? 'bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-300'
                                        : 'bg-gray-50 dark:bg-zinc-800 text-gray-400 hover:text-[#264ab3] dark:hover:text-blue-400'
                                ]"
                            >
                                <EyeIcon class="h-5 w-5 md:h-6 md:w-6" />
                            </button>
                        </template>

                        <template #content>
                            <!-- @click.stop: el Dropdown se cierra al hacer clic
                                 en su contenido, y aquí hay que poder marcar
                                 varios roles antes de aplicar. -->
                            <div class="dark:bg-zinc-900" @click.stop>
                                <div class="px-4 py-3 border-b border-gray-100 dark:border-zinc-800">
                                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-400">Ver como…</p>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        Recorre el sistema con los permisos de otros roles. No cambia nada en la base de datos.
                                    </p>
                                </div>

                                <button
                                    v-if="rolePreview.active"
                                    type="button"
                                    @click="exitRolePreview"
                                    class="w-full flex items-center gap-2 px-4 py-2 text-start text-sm font-medium text-amber-700 dark:text-amber-300 hover:bg-amber-50 dark:hover:bg-amber-500/10 transition border-b border-gray-100 dark:border-zinc-800"
                                >
                                    <ArrowUturnLeftIcon class="h-4 w-4" />
                                    Volver a mi rol ({{ rolePreview.real_roles.join(', ') }})
                                </button>

                                <!-- Varios roles a la vez: hay cuentas reales que
                                     los combinan (la de revisión de Meta lleva
                                     Revisor de Plataforma + Cliente) y el preview
                                     tiene que poder reproducirlas tal cual. -->
                                <div class="max-h-60 overflow-y-auto py-1">
                                    <label
                                        v-for="role in rolePreview.available"
                                        :key="role"
                                        class="flex items-center gap-3 px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-zinc-800 cursor-pointer transition"
                                    >
                                        <input
                                            type="checkbox"
                                            :checked="selectedRoles.includes(role)"
                                            @change="toggleRole(role)"
                                            class="rounded border-gray-300 dark:border-zinc-600 dark:bg-zinc-800 text-[#264ab3] focus:ring-[#264ab3]"
                                        />
                                        <span>{{ role }}</span>
                                    </label>
                                    <p v-if="!rolePreview.available.length" class="px-4 py-3 text-sm text-gray-500">
                                        No hay roles para previsualizar.
                                    </p>
                                </div>

                                <!-- El amarre `users.client_id` es lo que aísla a
                                     las cuentas de cliente en Social y en
                                     Conversaciones: sin él, el preview enseñaría
                                     datos que esa cuenta no ve. -->
                                <div v-if="rolePreview.can_bind_client" class="px-4 py-3 border-t border-gray-100 dark:border-zinc-800">
                                    <label class="block text-xs font-semibold uppercase tracking-wide text-gray-400">
                                        Acotar a un cliente
                                    </label>
                                    <select
                                        v-model="selectedClientId"
                                        class="mt-1 w-full rounded-md border-gray-300 dark:border-zinc-700 dark:bg-zinc-800 dark:text-gray-200 text-sm focus:border-[#264ab3] focus:ring-[#264ab3]"
                                    >
                                        <option :value="null">Sin cliente (ve todo lo que el rol permita)</option>
                                        <option v-for="c in previewClients" :key="c.id" :value="c.id">{{ c.name }}</option>
                                    </select>
                                    <p class="mt-1 text-[11px] text-gray-500 dark:text-gray-400">
                                        Simula <code>users.client_id</code>, el amarre real de las cuentas de cliente.
                                    </p>
                                </div>

                                <div class="px-4 py-3 border-t border-gray-100 dark:border-zinc-800">
                                    <button
                                        type="button"
                                        @click="applyRolePreview"
                                        :disabled="!selectedRoles.length"
                                        class="w-full rounded-md bg-[#264ab3] px-3 py-2 text-sm font-semibold text-white hover:bg-[#1e3c94] disabled:opacity-40 disabled:cursor-not-allowed transition"
                                    >
                                        Aplicar vista
                                    </button>
                                </div>
                            </div>
                        </template>
                    </Dropdown>
                </div>

                <!-- Dark Mode Toggle -->
                <button
                    type="button"
                    @click="toggleDarkMode"
                    class="hidden md:inline-flex p-2 text-gray-400 hover:text-[#264ab3] dark:hover:text-blue-400 transition-colors focus:outline-none bg-gray-50 dark:bg-zinc-800 rounded-full"
                    :title="isDarkMode ? 'Modo Claro' : 'Modo Oscuro'"
                >
                    <SunIcon v-if="isDarkMode" class="h-6 w-6" />
                    <MoonIcon v-else class="h-6 w-6" />
                </button>

                <!-- Notifications Dropdown -->
                <div class="relative">
                    <Dropdown align="right" width="80">
                        <template #trigger>
                            <button type="button" class="relative p-1.5 md:p-2 text-gray-400 hover:text-[#264ab3] dark:hover:text-blue-400 transition-colors focus:outline-none bg-gray-50 dark:bg-zinc-800 rounded-full">
                                <BellIcon class="h-5 w-5 md:h-6 md:w-6" />
                                <span v-if="$page.props.auth.notifications.length > 0" class="absolute top-0 right-0 block h-4 w-4 rounded-full bg-red-500 text-white text-[10px] font-bold flex items-center justify-center border-2 border-white dark:border-zinc-900 ring-red-500">
                                    {{ $page.props.auth.notifications.length }}
                                </span>
                            </button>
                        </template>

                        <template #content>
                            <div class="p-4 border-b border-gray-100 dark:border-zinc-800 flex justify-between items-center bg-gray-50/50 dark:bg-zinc-900 text-gray-800 dark:text-gray-100">
                                <h3 class="text-xs font-bold uppercase tracking-widest text-[#264ab3] dark:text-blue-400">Notificaciones</h3>
                                <button 
                                    v-if="$page.props.auth.notifications.length > 0"
                                    @click="markAllAsRead" 
                                    class="text-[10px] text-blue-600 dark:text-blue-400 hover:underline font-bold"
                                >
                                    Marcar como leídas
                                </button>
                            </div>
                            <div class="max-h-96 overflow-y-auto custom-scrollbar dark:bg-zinc-900">
                                <div v-if="$page.props.auth.notifications.length === 0" class="p-8 text-center">
                                    <BellIcon class="h-8 w-8 text-gray-200 dark:text-zinc-800 mx-auto mb-2" />
                                    <p class="text-xs text-gray-400 dark:text-zinc-500">Sin notificaciones pendientes</p>
                                </div>
                                <div v-else>
                                    <template v-for="notif in $page.props.auth.notifications" :key="notif.id">
                                        <div 
                                            class="block p-4 hover:bg-blue-50 dark:hover:bg-zinc-800/50 transition-colors border-b border-gray-50 dark:border-zinc-800 last:border-0 cursor-pointer"
                                            @click="markOneAsRead(notif)"
                                        >
                                            <div class="flex items-start">
                                                <div class="flex-1">
                                                    <p class="text-xs font-bold text-gray-800 dark:text-gray-200 mb-1 line-clamp-2">
                                                        {{ notif.data.message }}
                                                    </p>
                                                    <p class="text-[10px] text-gray-400 dark:text-zinc-500">
                                                        Ticket #{{ notif.data.ticket_id }}
                                                    </p>
                                                </div>
                                                <div class="h-2 w-2 rounded-full bg-blue-600 mt-1 shrink-0 ml-2"></div>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </Dropdown>
                </div>

                <!-- Settings/User Dropdown -->
                <div class="relative">
                    <Dropdown align="right" width="48">
                        <template #trigger>
                            <span class="inline-flex rounded-md items-center">
                                <button type="button" class="inline-flex items-center gap-1 md:gap-2 border border-transparent bg-white dark:bg-zinc-900 pl-1 pr-0 md:pl-3 md:pr-2 py-1 text-sm font-medium text-gray-700 dark:text-gray-300 transition duration-150 ease-in-out hover:text-[#264ab3] dark:hover:text-blue-400 focus:outline-none">
                                    <img 
                                        :src="$page.props.auth.user.profile_photo_url" 
                                        :alt="$page.props.auth.user.name" 
                                        width="32"
                                        height="32"
                                        class="h-8 w-8 rounded-full border border-gray-200 dark:border-zinc-800 object-cover"
                                    />
                                    <svg class="hidden md:block h-4 w-4 text-gray-400" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
                                        <path fill-rule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clip-rule="evenodd" />
                                    </svg>
                                </button>
                            </span>
                        </template>

                        <template #content>
                            <div class="dark:bg-zinc-900">
                                <DropdownLink :href="route('profile.edit')">
                                    Mi Perfil
                                </DropdownLink>
                                <!-- En móvil el botón de tema vive aquí para aligerar el topbar -->
                                <button
                                    type="button"
                                    @click="toggleDarkMode"
                                    class="md:hidden flex w-full items-center gap-2 px-4 py-2 text-start text-sm leading-5 text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-zinc-800 transition"
                                >
                                    <SunIcon v-if="isDarkMode" class="h-4 w-4" />
                                    <MoonIcon v-else class="h-4 w-4" />
                                    {{ isDarkMode ? 'Modo claro' : 'Modo oscuro' }}
                                </button>
                                <DropdownLink :href="route('logout')" method="post" as="button">
                                    Cerrar Sesión
                                </DropdownLink>
                            </div>
                        </template>
                    </Dropdown>
                </div>
            </div>
        </header>

        <!-- Aviso permanente del modo "Ver como rol". Va fuera del menú a
             propósito: el rol previsualizado puede no tener acceso a nada,
             y aun así hay que poder salir. -->
        <div
            v-if="rolePreview.active"
            class="shrink-0 bg-amber-500 text-amber-950 px-4 sm:px-6 py-2 flex flex-wrap items-center justify-between gap-2 text-sm z-30"
        >
            <p class="flex items-center gap-2 font-medium">
                <EyeIcon class="h-4 w-4 shrink-0" />
                <span>
                    Modo depuración: estás viendo el sistema como
                    <strong>{{ rolePreview.roles.join(' + ') }}</strong><template v-if="rolePreview.client">, acotado al cliente <strong>{{ rolePreview.client.name }}</strong></template>.
                    Tus permisos de {{ rolePreview.real_roles.join(', ') }} están suspendidos.
                </span>
            </p>
            <button
                type="button"
                @click="exitRolePreview"
                class="inline-flex items-center gap-1.5 rounded-md bg-amber-950/90 px-3 py-1 text-xs font-semibold text-amber-50 hover:bg-amber-950 transition"
            >
                <ArrowUturnLeftIcon class="h-3.5 w-3.5" />
                Volver a mi rol
            </button>
        </div>

        <!-- Main Body Area -->
        <div class="flex flex-1 overflow-hidden">
            
            <AppSidebar
                :navigation="navigation"
                :expanded="isSidebarExpanded"
                :mobile-open="isMobileSidebarOpen"
                @close-mobile="isMobileSidebarOpen = false"
                @open-search="openSearch"
            />

            <!-- Main Content Area -->
            <div class="flex-1 flex flex-col overflow-hidden bg-gray-50 dark:bg-zinc-950 relative z-10">
                <!-- Page Header -->
                <div class="page-header bg-white dark:bg-zinc-900 px-4 py-4 sm:px-6 sm:py-6 lg:px-8 border-b border-gray-200 dark:border-zinc-800" v-if="$slots.header">
                    <slot name="header" />
                </div>

                <!-- Page Main Content -->
                <main class="flex-1 overflow-x-hidden overflow-y-auto p-3 sm:p-6 lg:p-8">
                    <slot />
                </main>
            </div>
        </div>
        <GlobalSearch :show="isSearchOpen" :navigation="navigation" @close="isSearchOpen = false" />
        <Toast />
    </div>
</template>

<style>
/*
 * Headers de módulo en móvil.
 *
 * Las ~67 páginas pasan su header por el slot `header` y la mayoría usa
 * `flex justify-between items-center` sin `flex-wrap`: en pantallas angostas
 * los filtros y botones se salían de la pantalla. En vez de tocar cada
 * página, aquí se hace que el header se apile: título arriba, acciones
 * abajo y envolviéndose en varias líneas si no caben. Sin `scoped` porque
 * el contenido del slot pertenece a cada página.
 */
@media (max-width: 767px) {
    .page-header > .flex,
    .page-header > div > .flex {
        flex-wrap: wrap;
        gap: 0.75rem;
    }
    .page-header > .flex > *,
    .page-header > div > .flex > * {
        min-width: 0;
        max-width: 100%;
    }
    /* Grupo de acciones (2º hijo): ocupa todo el ancho y se envuelve. */
    .page-header > .flex > .flex:last-child:not(:first-child) {
        width: 100%;
        flex-wrap: wrap;
        gap: 0.5rem;
    }
    /* Los `space-x-*` dejan margen izquierdo al envolverse: se reemplaza por gap. */
    .page-header [class*="space-x-"] > :not([hidden]) ~ :not([hidden]) {
        margin-left: 0 !important;
    }
    .page-header [class*="space-x-"] {
        flex-wrap: wrap;
        gap: 0.5rem;
    }
    /* Controles de ancho fijo (p. ej. w-[220px]) se adaptan al ancho disponible. */
    .page-header > .flex > .flex:last-child > * {
        flex: 1 1 auto;
    }
    .page-header > .flex > .flex:last-child > a,
    .page-header > .flex > .flex:last-child > button {
        justify-content: center;
    }
    .page-header > .flex > .flex:last-child select {
        width: 100%;
    }
    /* Listas desplegables (p. ej. filtro de clientes) dentro del ancho de pantalla. */
    .page-header .absolute {
        max-width: calc(100vw - 2rem);
    }
    .page-header select,
    .page-header input:not([type="checkbox"]):not([type="radio"]) {
        max-width: 100%;
    }
    .page-header h2 {
        font-size: 1.25rem;
        line-height: 1.75rem;
    }
}
</style>
