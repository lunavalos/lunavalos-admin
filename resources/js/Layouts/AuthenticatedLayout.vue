<script setup>
import { ref, computed, onMounted } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { 
    HomeIcon, ShieldCheckIcon, UserGroupIcon, 
    BriefcaseIcon, DocumentTextIcon, UsersIcon, Cog6ToothIcon,
    ChevronLeftIcon, ChevronRightIcon, ArrowRightOnRectangleIcon,
    IdentificationIcon, Bars3Icon, InboxIcon, BellIcon, EnvelopeIcon, PencilSquareIcon,
    SwatchIcon, BanknotesIcon, LightBulbIcon, SunIcon, MoonIcon, DocumentChartBarIcon, ServerIcon, ArrowPathIcon, MegaphoneIcon,
    ChatBubbleLeftRightIcon, SparklesIcon, EyeIcon, ArrowUturnLeftIcon, KeyIcon, BuildingLibraryIcon
} from '@heroicons/vue/24/outline';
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

const isSidebarExpanded = ref(true);

const toggleSidebar = () => {
    isSidebarExpanded.value = !isSidebarExpanded.value;
    localStorage.setItem('sidebarExpanded', isSidebarExpanded.value);
};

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
        <header class="h-16 bg-white dark:bg-zinc-900 flex items-center justify-between px-4 sm:px-6 border-b border-gray-200 dark:border-zinc-800 z-30 shrink-0">
            <div class="flex items-center">
                <!-- Sidebar Toggle -->
                <button 
                    @click="toggleSidebar" 
                    class="p-2 mr-3 bg-white dark:bg-zinc-800 border border-gray-200 dark:border-zinc-700 text-[#264ab3] dark:text-blue-400 shadow-sm hover:bg-gray-50 dark:hover:bg-zinc-700 focus:outline-none rounded-md transition-colors"
                >
                    <Bars3Icon class="h-6 w-6"/>
                </button>
                <!-- Logo -->
                <Link :href="route('dashboard')" class="flex items-center">
                    <ApplicationLogo class="h-8 auto dark:brightness-200" />
                </Link>
            </div>

            <!-- Notifications & DarkMode & User Dropdown -->
            <div class="flex items-center space-x-3">
                
                <!-- Ver como… (depuración de permisos) -->
                <div v-if="rolePreview.can_preview" class="relative">
                    <Dropdown align="right" width="80">
                        <template #trigger>
                            <button
                                type="button"
                                @click="loadPreviewClients"
                                :title="rolePreview.active ? `Viendo como ${rolePreview.roles.join(' + ')}` : 'Ver el sistema como otro rol'"
                                :class="[
                                    'relative p-2 rounded-full transition-colors focus:outline-none',
                                    rolePreview.active
                                        ? 'bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-300'
                                        : 'bg-gray-50 dark:bg-zinc-800 text-gray-400 hover:text-[#264ab3] dark:hover:text-blue-400'
                                ]"
                            >
                                <EyeIcon class="h-6 w-6" />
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
                    @click="toggleDarkMode" 
                    class="p-2 text-gray-400 hover:text-[#264ab3] dark:hover:text-blue-400 transition-colors focus:outline-none bg-gray-50 dark:bg-zinc-800 rounded-full"
                    :title="isDarkMode ? 'Modo Claro' : 'Modo Oscuro'"
                >
                    <SunIcon v-if="isDarkMode" class="h-6 w-6" />
                    <MoonIcon v-else class="h-6 w-6" />
                </button>

                <!-- Notifications Dropdown -->
                <div class="relative">
                    <Dropdown align="right" width="80">
                        <template #trigger>
                            <button type="button" class="relative p-2 text-gray-400 hover:text-[#264ab3] dark:hover:text-blue-400 transition-colors focus:outline-none bg-gray-50 dark:bg-zinc-800 rounded-full">
                                <BellIcon class="h-6 w-6" />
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
                                <button type="button" class="inline-flex items-center gap-2 border border-transparent bg-white dark:bg-zinc-900 pl-3 pr-2 py-1 text-sm font-medium text-gray-700 dark:text-gray-300 transition duration-150 ease-in-out hover:text-[#264ab3] dark:hover:text-blue-400 focus:outline-none">
                                    <img 
                                        :src="$page.props.auth.user.profile_photo_url" 
                                        :alt="$page.props.auth.user.name" 
                                        width="32"
                                        height="32"
                                        class="h-8 w-8 rounded-full border border-gray-200 dark:border-zinc-800 object-cover"
                                    />
                                    <svg class="h-4 w-4 text-gray-400" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor">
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
            
            <!-- Sidebar -->
            <aside 
                :class="[
                    'bg-white dark:bg-zinc-900 border-r border-gray-200 dark:border-zinc-800 flex flex-col transition-all duration-300 ease-in-out z-20', 
                    isSidebarExpanded ? 'w-20 md:w-64 flex' : 'hidden md:flex md:w-20'
                ]"
            >
                <!-- Navigation Links -->
                <nav class="flex-1 overflow-y-auto py-4">
                    <ul class="space-y-2 px-3">
                        <!-- Dashboard (Visible to everyone) -->
                        <li>
                            <Link 
                                :href="route('dashboard')"
                                :class="[
                                    route().current('dashboard') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Dashboard' : ''"
                            >
                                <HomeIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Dashboard
                                </span>
                            </Link>
                        </li>

                        <!-- Tickets Link (Visible to everyone) -->
                        <li>
                            <Link 
                                :href="route('tickets.index')"
                                :class="[
                                    route().current('tickets.*') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Tickets' : ''"
                            >
                                <InboxIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Tickets
                                </span>
                            </Link>
                        </li>

                        <!-- Conversaciones de WhatsApp -->
                        <li v-if="$page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Ver Conversaciones'))">
                            <Link
                                :href="route('conversations.index')"
                                :class="[
                                    route().current('conversations.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Conversaciones' : ''"
                            >
                                <ChatBubbleLeftRightIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Conversaciones
                                </span>
                            </Link>
                        </li>

                        <!-- Plantillas de WhatsApp: lo único que Meta entrega
                             fuera de la ventana de 24 h. -->
                        <li v-if="$page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Gestionar Plantillas WhatsApp'))">
                            <Link
                                :href="route('whatsapp.templates.index')"
                                :class="[
                                    route().current('whatsapp.templates.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Plantillas WhatsApp' : ''"
                            >
                                <DocumentTextIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Plantillas WA
                                </span>
                            </Link>
                        </li>

                        <!-- Integraciones: los tokens con los que otros
                             sistemas usan nuestro WhatsApp. -->
                        <li v-if="$page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Gestionar Integraciones'))">
                            <Link
                                :href="route('integraciones.index')"
                                :class="[
                                    route().current('integraciones.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Integraciones' : ''"
                            >
                                <KeyIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Integraciones
                                </span>
                            </Link>
                        </li>

                        <!-- Agentes de IA: quién contesta solo, con qué
                             instrucciones y con cuánto tope. -->
                        <li v-if="$page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Gestionar Agentes IA'))">
                            <Link
                                :href="route('ai.agents.index')"
                                :class="[
                                    route().current('ai.agents.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Agentes de IA' : ''"
                            >
                                <SparklesIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Agentes IA
                                </span>
                            </Link>
                        </li>

                        <!-- Recurring Clients Link (Admin / internal team) -->
                        <li v-if="($page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Ver Recurrentes'))) && (!$page.props.auth.user.is_client || $page.props.auth.user.client_id)">
                            <Link
                                :href="$page.props.auth.user.is_client ? ($page.props.auth.user.client_id ? route('recurring.clients.show', $page.props.auth.user.client_id) : '#') : route('recurring.index')"
                                :class="[
                                    route().current('recurring.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Clientes Recurrentes' : ''"
                            >
                                <ArrowPathIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Recurrentes
                                </span>
                            </Link>
                        </li>

                        <!-- Social Publishing Link (Admin / internal team) -->
                        <li v-if="$page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Ver Social'))">
                            <Link
                                :href="route('social.index')"
                                :class="[
                                    route().current('social.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Social Publishing' : ''"
                            >
                                <MegaphoneIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Social
                                </span>
                            </Link>
                        </li>

                        <!-- Emails Link (Only for clients with custom config) -->
                        <li v-if="$page.props.auth.user.is_client && $page.props.auth.user.has_custom_email_config">
                            <Link 
                                :href="route('client.emails')"
                                :class="[
                                    route().current('client.emails') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Configuracion de Emails' : ''"
                            >
                                <EnvelopeIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Emails
                                </span>
                            </Link>
                        </li>

                        <!-- Signature Link (For all clients) -->
                        <li v-if="$page.props.auth.user.is_client">
                            <Link 
                                :href="route('client.signatures')"
                                :class="[
                                    route().current('client.signatures') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Generador de Firma' : ''"
                            >
                                <SwatchIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Firma
                                </span>
                            </Link>
                        </li>

                        <!-- Briefing Link (For all clients) -->
                        <li v-if="$page.props.auth.user.is_client">
                            <Link 
                                :href="route('client.briefing')"
                                :class="[
                                    route().current('client.briefing') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Briefing Creativo' : ''"
                            >
                                <LightBulbIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Briefing
                                </span>
                            </Link>
                        </li>

                        <!-- Mail Config Link (For all clients) -->
                        <li v-if="$page.props.auth.user.is_client">
                            <Link 
                                :href="route('client.mail-config')"
                                :class="[
                                    route().current('client.mail-config') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Config. de Correo' : ''"
                            >
                                <ServerIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Config. Correo
                                </span>
                            </Link>
                        </li>


                        <!-- Reports Link (For clients with linked client_id) -->
                        <li v-if="$page.props.auth.user.is_client && $page.props.auth.user.client_id">
                            <Link 
                                :href="route('client.reports.index')"
                                :class="[
                                    route().current('client.reports.*') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Mis Reportes' : ''"
                            >
                                <DocumentChartBarIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Reportes
                                </span>
                            </Link>
                        </li>

                        <!-- ADMIN LINKS EXCLUSIVE -->
                        <template v-if="!$page.props.auth.user.is_client">

                        <!-- Services Link -->
                        <li v-if="$page.props.auth.user.can.view_services">
                            <Link 
                                :href="route('services.index')"
                                :class="[
                                    route().current('services.*') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Servicios' : ''"
                            >
                                <BriefcaseIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Servicios
                                </span>
                            </Link>
                        </li>
                        <!-- Quotes Link -->
                        <li v-if="$page.props.auth.user.can.view_quotes">
                            <Link 
                                :href="route('quotes.index')"
                                :class="[
                                    route().current('quotes.*') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Cotizaciones' : ''"
                            >
                                <DocumentTextIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Cotizaciones
                                </span>
                            </Link>
                        </li>
                        
                        <!-- Finances Link -->
                        <li v-if="$page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Ver Finanzas'))">
                            <Link 
                                :href="route('finances.index')"
                                :class="[
                                    route().current('finances.*') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Finanzas' : ''"
                            >
                                <BanknotesIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Finanzas
                                </span>
                            </Link>
                        </li>

                        <!-- Cobranza / Pagos Link -->
                        <li v-if="$page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Ver Pagos'))">
                            <Link
                                :href="route('payments.index')"
                                :class="[
                                    route().current('payments.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Cobranza' : ''"
                            >
                                <BanknotesIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Cobranza
                                </span>
                            </Link>
                        </li>

                        <!-- Bancos (solo administradores) -->
                        <li v-if="$page.props.auth.user.is_admin">
                            <Link
                                :href="route('banking.reconcile')"
                                :class="[
                                    route().current('banking.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Bancos' : ''"
                            >
                                <BuildingLibraryIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Bancos
                                </span>
                            </Link>
                        </li>

                        <!-- Contratos Link -->
                        <li v-if="$page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Ver Contratos'))">
                            <Link
                                :href="route('contracts.index')"
                                :class="[
                                    route().current('contracts.index')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Contratos' : ''"
                            >
                                <DocumentTextIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Contratos
                                </span>
                            </Link>
                        </li>

                        <!-- Renovaciones Link -->
                        <li v-if="$page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Ver Contratos'))">
                            <Link
                                :href="route('contracts.renewals.index')"
                                :class="[
                                    route().current('contracts.renewals.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Renovaciones' : ''"
                            >
                                <DocumentTextIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Renovaciones
                                </span>
                            </Link>
                        </li>

                        <!-- Facturas Link -->
                        <li v-if="$page.props.auth.user.is_admin || ($page.props.auth.user.permissions && $page.props.auth.user.permissions.includes('Ver Facturas'))">
                            <Link
                                :href="route('invoices.index')"
                                :class="[
                                    route().current('invoices.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Facturas' : ''"
                            >
                                <DocumentTextIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Facturas (CFDI)
                                </span>
                            </Link>
                        </li>

                        <!-- Reports Link -->
                        <li v-if="$page.props.auth.user.can.view_reports">
                            <Link 
                                :href="route('reports.index')"
                                :class="[
                                    route().current('reports.*') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Reportes' : ''"
                            >
                                <DocumentChartBarIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Reportes
                                </span>
                            </Link>
                        </li>

                        <!-- Clients Link -->
                        <li v-if="$page.props.auth.user.can.view_clients">
                            <Link 
                                :href="route('clients.index')"
                                :class="[
                                    route().current('clients.*') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Clientes' : ''"
                            >
                                <UsersIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Clientes
                                </span>
                            </Link>
                        </li>
                        
                        <!-- HR Link -->
                        <li v-if="$page.props.auth.user.is_admin || $page.props.auth.user.permissions.includes('Ver RRHH')">
                            <Link 
                                :href="route('employees.index')"
                                :class="[
                                    route().current('employees.*') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Recursos Humanos' : ''"
                            >
                                <IdentificationIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    RRHH
                                </span>
                            </Link>
                        </li>
                        <!-- Settings Link -->
                        <li v-if="$page.props.auth.user.is_admin">
                            <Link 
                                :href="route('settings.edit')"
                                :class="[
                                    route().current('settings.*') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Ajustes' : ''"
                            >
                                <Cog6ToothIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Ajustes
                                </span>
                            </Link>
                        </li>

                        <!-- Signature Templates (Admin o rol con permiso) -->
                        <li v-if="$page.props.auth.user.is_admin || $page.props.auth.user.permissions.includes('Ver Plantillas de Firma')">
                            <Link 
                                :href="route('signature-templates.index')"
                                :class="[
                                    route().current('signature-templates.*') 
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm' 
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Plantillas de Firmas' : ''"
                            >
                                <SwatchIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Plantillas Firmas
                                </span>
                            </Link>
                        </li>

                        <!-- Firmas por empleado -->
                        <li v-if="$page.props.auth.user.is_admin || $page.props.auth.user.permissions.includes('Gestionar Firmas de Empleados')">
                            <Link
                                :href="route('email-signatures.index')"
                                :class="[
                                    route().current('email-signatures.*')
                                        ? 'bg-blue-50 dark:bg-blue-900/20 text-[#264ab3] dark:text-blue-400 font-semibold shadow-sm'
                                        : 'text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800/50 hover:text-[#264ab3] dark:hover:text-blue-400',
                                    'group flex items-center rounded-md transition-colors duration-200 cursor-pointer',
                                    isSidebarExpanded ? 'px-3 py-2.5' : 'justify-center py-3'
                                ]"
                                :title="!isSidebarExpanded ? 'Firmas de Empleados' : ''"
                            >
                                <IdentificationIcon class="h-6 w-6 flex-shrink-0" aria-hidden="true" />
                                <span v-if="isSidebarExpanded" class="ml-4 uppercase text-sm tracking-wide truncate">
                                    Firmas Empleados
                                </span>
                            </Link>
                        </li>
                        </template>
                    </ul>
                </nav>
            </aside>

            <!-- Main Content Area -->
            <div class="flex-1 flex flex-col overflow-hidden bg-gray-50 dark:bg-zinc-950 relative z-10">
                <!-- Page Header -->
                <div class="bg-white dark:bg-zinc-900 px-4 py-6 sm:px-6 lg:px-8 border-b border-gray-200 dark:border-zinc-800" v-if="$slots.header">
                    <slot name="header" />
                </div>

                <!-- Page Main Content -->
                <main class="flex-1 overflow-x-hidden overflow-y-auto p-4 sm:p-6 lg:p-8">
                    <slot />
                </main>
            </div>
        </div>
        <Toast />
    </div>
</template>

<style scoped>
@media (max-width: 767px) {
    aside {
        width: 5rem !important;
    }
    aside span {
        display: none !important;
    }
    aside a {
        justify-content: center !important;
        padding-left: 0 !important;
        padding-right: 0 !important;
        padding-top: 0.75rem !important;
        padding-bottom: 0.75rem !important;
    }
}
</style>
