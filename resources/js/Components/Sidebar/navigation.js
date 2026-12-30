import {
    HomeIcon, InboxIcon, ChatBubbleLeftRightIcon, ChatBubbleBottomCenterTextIcon,
    MegaphoneIcon, SparklesIcon, KeyIcon, ArrowPathIcon, EnvelopeIcon, SwatchIcon,
    LightBulbIcon, ServerIcon, DocumentChartBarIcon, BriefcaseIcon,
    ClipboardDocumentListIcon, BanknotesIcon, CreditCardIcon, BuildingLibraryIcon,
    DocumentCheckIcon, ArrowPathRoundedSquareIcon, ReceiptPercentIcon, UsersIcon,
    IdentificationIcon, Cog6ToothIcon,
} from '@heroicons/vue/24/outline';

/**
 * Menú lateral agrupado.
 *
 * Las condiciones `visible` son las mismas que tenía el sidebar antes de
 * agruparlo: el menú solo OCULTA enlaces, la protección real sigue en el
 * middleware/permisos de cada ruta. El buscador usa esta misma lista para
 * los atajos de "Ir a…", así que nunca sugiere una pantalla que el rol no ve.
 */
export function buildNavigation(user) {
    if (!user) return [];

    const perms = user.permissions ?? [];
    const has = (permission) => user.is_admin || perms.includes(permission);
    const can = user.can ?? {};
    const isClient = !!user.is_client;
    const isInternal = !isClient;

    const groups = [
        {
            key: 'general',
            label: null,
            items: [
                { label: 'Dashboard', icon: HomeIcon, route: 'dashboard', active: ['dashboard'], visible: true },
                { label: 'Tickets', icon: InboxIcon, route: 'tickets.index', active: ['tickets.*'], visible: true },
            ],
        },
        {
            key: 'account',
            label: 'Mi cuenta',
            items: [
                {
                    label: 'Recurrentes', icon: ArrowPathIcon, active: ['recurring.*'],
                    visible: isClient && !!user.client_id && has('Ver Recurrentes'),
                    href: () => route('recurring.clients.show', user.client_id),
                },
                { label: 'Reportes', icon: DocumentChartBarIcon, route: 'client.reports.index', active: ['client.reports.*'], visible: isClient && !!user.client_id },
                { label: 'Firma', icon: SwatchIcon, route: 'client.signatures', active: ['client.signatures'], visible: isClient },
                { label: 'Emails', icon: EnvelopeIcon, route: 'client.emails', active: ['client.emails'], visible: isClient && !!user.has_custom_email_config },
                { label: 'Config. Correo', icon: ServerIcon, route: 'client.mail-config', active: ['client.mail-config'], visible: isClient },
                { label: 'Briefing', icon: LightBulbIcon, route: 'client.briefing', active: ['client.briefing'], visible: isClient },
            ],
        },
        {
            key: 'communication',
            label: 'Comunicación',
            items: [
                { label: 'Conversaciones', icon: ChatBubbleLeftRightIcon, route: 'conversations.index', active: ['conversations.*'], visible: has('Ver Conversaciones') },
                { label: 'Plantillas WA', icon: ChatBubbleBottomCenterTextIcon, route: 'whatsapp.templates.index', active: ['whatsapp.templates.*'], visible: has('Gestionar Plantillas WhatsApp') },
                { label: 'Social', icon: MegaphoneIcon, route: 'social.index', active: ['social.*'], visible: has('Ver Social') },
                { label: 'Agentes IA', icon: SparklesIcon, route: 'ai.agents.index', active: ['ai.agents.*'], visible: has('Gestionar Agentes IA') },
            ],
        },
        {
            key: 'sales',
            label: 'Clientes y ventas',
            items: [
                { label: 'Clientes', icon: UsersIcon, route: 'clients.index', active: ['clients.*'], visible: isInternal && !!can.view_clients },
                { label: 'Servicios', icon: BriefcaseIcon, route: 'services.index', active: ['services.*'], visible: isInternal && !!can.view_services },
                { label: 'Cotizaciones', icon: ClipboardDocumentListIcon, route: 'quotes.index', active: ['quotes.*'], visible: isInternal && !!can.view_quotes },
                { label: 'Contratos', icon: DocumentCheckIcon, route: 'contracts.index', active: ['contracts.index', 'contracts.admin.*', 'contracts.edit'], visible: isInternal && has('Ver Contratos') },
                { label: 'Renovaciones', icon: ArrowPathRoundedSquareIcon, route: 'contracts.renewals.index', active: ['contracts.renewals.*'], visible: isInternal && has('Ver Contratos') },
                { label: 'Recurrentes', icon: ArrowPathIcon, route: 'recurring.index', active: ['recurring.*'], visible: isInternal && has('Ver Recurrentes') },
                { label: 'Reportes', icon: DocumentChartBarIcon, route: 'reports.index', active: ['reports.*'], visible: isInternal && !!can.view_reports },
            ],
        },
        {
            key: 'finance',
            label: 'Finanzas',
            items: [
                { label: 'Resumen', icon: BanknotesIcon, route: 'finances.index', active: ['finances.*'], visible: isInternal && has('Ver Finanzas') },
                { label: 'Cobranza', icon: CreditCardIcon, route: 'payments.index', active: ['payments.*'], visible: isInternal && has('Ver Pagos') },
                { label: 'Facturas (CFDI)', icon: ReceiptPercentIcon, route: 'invoices.index', active: ['invoices.*'], visible: isInternal && has('Ver Facturas') },
                { label: 'Bancos', icon: BuildingLibraryIcon, route: 'banking.reconcile', active: ['banking.*'], visible: isInternal && !!user.is_admin },
            ],
        },
        {
            key: 'team',
            label: 'Equipo',
            items: [
                { label: 'RRHH', icon: IdentificationIcon, route: 'employees.index', active: ['employees.*'], visible: isInternal && has('Ver RRHH') },
                { label: 'Firmas Empleados', icon: IdentificationIcon, route: 'email-signatures.index', active: ['email-signatures.*'], visible: isInternal && has('Gestionar Firmas de Empleados') },
                { label: 'Plantillas Firmas', icon: SwatchIcon, route: 'signature-templates.index', active: ['signature-templates.*'], visible: isInternal && has('Ver Plantillas de Firma') },
            ],
        },
        {
            key: 'system',
            label: 'Sistema',
            items: [
                { label: 'Integraciones', icon: KeyIcon, route: 'integraciones.index', active: ['integraciones.*'], visible: has('Gestionar Integraciones') },
                { label: 'Ajustes', icon: Cog6ToothIcon, route: 'settings.edit', active: ['settings.*'], visible: isInternal && !!user.is_admin },
            ],
        },
    ];

    return groups
        .map((group) => ({
            ...group,
            items: group.items
                .filter((item) => item.visible)
                .map((item) => ({
                    ...item,
                    url: item.href ? item.href() : route(item.route),
                })),
        }))
        .filter((group) => group.items.length > 0);
}

export function isItemActive(item) {
    return item.active.some((pattern) => route().current(pattern));
}
