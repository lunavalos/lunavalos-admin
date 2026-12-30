<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::redirect('/', '/login');

// ⚠️  TEMPORAL — borrar después de usar
if (app()->environment('local')) {
    Route::get('/run-report-permissions-seeder', function () {
        app(\Database\Seeders\ReportPermissionsSeeder::class)->run();
        return response()->json(['ok' => true, 'message' => 'ReportPermissionsSeeder ejecutado correctamente.']);
    });

    Route::get('/debug-pdf/{report}', function (\App\Models\Report $report) {
        try {
            $report->load(['client', 'creator']);
            $tickets  = collect($report->tickets_snapshot ?? [])->values()->toArray();
            $settings = \App\Models\Setting::pluck('value', 'key')->toArray();

            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('reports.pdf', [
                'report'   => $report,
                'tickets'  => $tickets,
                'settings' => $settings,
            ])->setPaper('letter', 'portrait');

            return $pdf->download('debug-report.pdf');
        } catch (\Throwable $e) {
            return response()->json([
                'error'   => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
                'class'   => get_class($e),
            ], 500);
        }
    });
}


Route::get('/two-factor-challenge', [\App\Http\Controllers\TwoFactorController::class, 'showChallenge'])
    ->name('two-factor.challenge');
Route::post('/two-factor-challenge', [\App\Http\Controllers\TwoFactorController::class, 'storeChallenge'])
    ->name('two-factor.challenge.store');


Route::get('/dashboard', [\App\Http\Controllers\DashboardController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');
Route::get('/client/emails', [\App\Http\Controllers\DashboardController::class, 'clientEmails'])
    ->middleware(['auth', 'verified'])
    ->name('client.emails');
Route::get('/client/briefing', [\App\Http\Controllers\DashboardController::class, 'clientBriefing'])
    ->middleware(['auth', 'verified'])
    ->name('client.briefing');
Route::post('/client/briefing', [\App\Http\Controllers\DashboardController::class, 'updateBriefing'])
    ->middleware(['auth', 'verified'])
    ->name('client.briefing.update');
Route::get('/client/mail-config', [\App\Http\Controllers\DashboardController::class, 'clientMailConfig'])
    ->middleware(['auth', 'verified'])
    ->name('client.mail-config');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('/profile/vault', [ProfileController::class, 'updateVault'])->name('profile.vault.update');
    Route::post('/profile/verify-password', [ProfileController::class, 'verifyPassword'])->name('profile.vault.verify');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // 2FA Routes
    Route::post('/two-factor/enable', [\App\Http\Controllers\TwoFactorController::class, 'enable'])->name('two-factor.enable');
    Route::post('/two-factor/confirm', [\App\Http\Controllers\TwoFactorController::class, 'confirm'])->name('two-factor.confirm');
    Route::delete('/two-factor/disable', [\App\Http\Controllers\TwoFactorController::class, 'disable'])->name('two-factor.disable');
    Route::get('/two-factor/recovery-codes', [\App\Http\Controllers\TwoFactorController::class, 'recoveryCodes'])->name('two-factor.recovery-codes');


    // Modo "Ver como rol": el admin recorre el sistema con los permisos de otro
    // rol para depurar. Sin comprobación de rol en la ruta de salida, para que
    // se pueda abandonar el modo desde un rol sin permisos. Ver App\Support\RolePreview.
    Route::post('role-preview', [\App\Http\Controllers\RolePreviewController::class, 'store'])->name('role-preview.store');
    Route::delete('role-preview', [\App\Http\Controllers\RolePreviewController::class, 'destroy'])->name('role-preview.destroy');

    // Buscador global del sidebar (tickets, facturas, cotizaciones, contratos,
    // clientes). Cada sección filtra con el permiso de su propia pantalla.
    Route::get('search', \App\Http\Controllers\GlobalSearchController::class)
        ->middleware(['verified', 'throttle:60,1'])
        ->name('search');

    Route::resource('roles', \App\Http\Controllers\RoleController::class);
    Route::resource('users', \App\Http\Controllers\UserController::class);
    // Service addons (subrecurso visible en /services/addons-* y dentro del catálogo)
    Route::resource('service-addons', \App\Http\Controllers\ServiceAddonController::class)
        ->except(['show']);
    Route::resource('services', \App\Http\Controllers\ServiceController::class);

    // Quote wizard (debe declararse antes del resource para evitar colisión con {quote}).
    Route::get('quotes/wizard',  [\App\Http\Controllers\QuoteWizardController::class, 'create'])->name('quotes.wizard.create');
    Route::post('quotes/wizard', [\App\Http\Controllers\QuoteWizardController::class, 'store'])->name('quotes.wizard.store');
    Route::get('quotes/{quote}/wizard/edit', [\App\Http\Controllers\QuoteWizardController::class, 'edit'])->name('quotes.wizard.edit');
    Route::put('quotes/{quote}/wizard',      [\App\Http\Controllers\QuoteWizardController::class, 'update'])->name('quotes.wizard.update');
    Route::post('quotes/{quote}/transition', [\App\Http\Controllers\QuoteWizardController::class, 'transition'])->name('quotes.transition');

    // Pantalla de gestión post-creación (Inertia) + cierre de venta a contrato.
    Route::get('quotes/{quote}/manage',   [\App\Http\Controllers\QuoteManagementController::class, 'show'])->name('quotes.manage');
    Route::post('quotes/{quote}/convert', [\App\Http\Controllers\QuoteManagementController::class, 'convert'])->name('quotes.convert');

    // Pagos / cobranza
    Route::get('payments',                  [\App\Http\Controllers\PaymentController::class, 'index'])->name('payments.index');
    Route::get('payments/contracts/{contract}', [\App\Http\Controllers\PaymentController::class, 'showContract'])->name('payments.contract.show');
    Route::post('payments',                 [\App\Http\Controllers\PaymentController::class, 'store'])->name('payments.store');
    Route::post('payments/{payment}/settle',[\App\Http\Controllers\PaymentController::class, 'settle'])->name('payments.settle');
    Route::post('payments/{payment}/cancel',[\App\Http\Controllers\PaymentController::class, 'cancel'])->name('payments.cancel');
    Route::get('payments/{payment}/receipt',[\App\Http\Controllers\PaymentController::class, 'receipt'])->name('payments.receipt');

    // Razones sociales de facturación (clientes con varias empresas) y reparto de mensualidades
    Route::post('clients/{client}/billing-profiles',        [\App\Http\Controllers\BillingProfileController::class, 'store'])->name('billing-profiles.store');
    Route::put('billing-profiles/{profile}',                [\App\Http\Controllers\BillingProfileController::class, 'update'])->name('billing-profiles.update');
    Route::delete('billing-profiles/{profile}',             [\App\Http\Controllers\BillingProfileController::class, 'destroy'])->name('billing-profiles.destroy');
    Route::post('billing-profiles/{profile}/toggle',        [\App\Http\Controllers\BillingProfileController::class, 'toggle'])->name('billing-profiles.toggle');
    Route::post('clients/{client}/billing-profiles/resplit', [\App\Http\Controllers\BillingProfileController::class, 'resplit'])->name('billing-profiles.resplit');

    // Contactos que reciben facturas y recibos, y envío por correo a varios destinatarios
    Route::post('clients/{client}/contacts',                [\App\Http\Controllers\ClientContactController::class, 'store'])->name('client-contacts.store');
    Route::put('client-contacts/{contact}',                 [\App\Http\Controllers\ClientContactController::class, 'update'])->name('client-contacts.update');
    Route::delete('client-contacts/{contact}',              [\App\Http\Controllers\ClientContactController::class, 'destroy'])->name('client-contacts.destroy');
    Route::post('invoices/{invoice}/send',                  [\App\Http\Controllers\BillingMailController::class, 'sendInvoice'])->name('invoices.send');
    Route::post('complements/{complement}/send',            [\App\Http\Controllers\BillingMailController::class, 'sendComplement'])->name('complements.send');
    Route::post('payments/{payment}/send-receipt',          [\App\Http\Controllers\BillingMailController::class, 'sendReceipt'])->name('payments.send-receipt');
    Route::post('contracts/{contract}/payments/split',      [\App\Http\Controllers\BillingProfileController::class, 'split'])->name('contracts.payments.split');
    Route::post('contracts/{contract}/payments/merge',      [\App\Http\Controllers\BillingProfileController::class, 'merge'])->name('contracts.payments.merge');

    // Renovaciones de contratos
    Route::get('contracts',                                [\App\Http\Controllers\ContractController::class, 'index'])->name('contracts.index');
    Route::get('contracts/renewals',                       [\App\Http\Controllers\ContractRenewalController::class, 'index'])->name('contracts.renewals.index');
    Route::get('contracts/{contract}/admin',               [\App\Http\Controllers\ContractController::class, 'adminShow'])->name('contracts.admin.show');
    Route::get('contracts/{contract}/edit',                [\App\Http\Controllers\ContractController::class, 'edit'])->name('contracts.edit');
    Route::put('contracts/{contract}',                     [\App\Http\Controllers\ContractController::class, 'update'])->name('contracts.update');
    Route::post('contracts/renewals/check',                [\App\Http\Controllers\ContractRenewalController::class, 'runCheck'])->name('contracts.renewals.check');
    Route::post('contracts/{contract}/renew',              [\App\Http\Controllers\ContractRenewalController::class, 'start'])->name('contracts.renewals.start');
    Route::post('contracts/{contract}/renew/decline',      [\App\Http\Controllers\ContractRenewalController::class, 'decline'])->name('contracts.renewals.decline');
    Route::get('contracts/{contract}/renew/receipt',       [\App\Http\Controllers\ContractRenewalController::class, 'receipt'])->name('contracts.renewals.receipt');
    Route::post('contracts/{contract}/renew/send-receipt', [\App\Http\Controllers\ContractRenewalController::class, 'sendReceipt'])->name('contracts.renewals.send-receipt');

    // Facturación (Facturama / CFDI 4.0)
    Route::get('invoices',                                       [\App\Http\Controllers\InvoiceController::class, 'index'])->name('invoices.index');
    Route::post('payments/{payment}/invoice',                    [\App\Http\Controllers\InvoiceController::class, 'issueForPayment'])->name('invoices.issueForPayment');
    Route::post('invoices/{invoice}/cancel',                     [\App\Http\Controllers\InvoiceController::class, 'cancel'])->name('invoices.cancel');
    Route::get('invoices/{invoice}/download/{type}',             [\App\Http\Controllers\InvoiceController::class, 'download'])->whereIn('type', ['pdf', 'xml'])->name('invoices.download');
    Route::post('invoices/{invoice}/complements',                [\App\Http\Controllers\InvoiceController::class, 'issueComplement'])->name('invoices.complements.store');
    Route::post('complements/{complement}/cancel',               [\App\Http\Controllers\InvoiceController::class, 'cancelComplement'])->name('complements.cancel');
    Route::get('complements/{complement}/download/{type}',       [\App\Http\Controllers\InvoiceController::class, 'downloadComplement'])->whereIn('type', ['pdf', 'xml'])->name('complements.download');

    // Bancos: emisores (multiemisor), cuentas, estados de cuenta y conciliación
    // de depósitos contra la cobranza. Solo administradores (gate manage-banking).
    Route::prefix('banking')->name('banking.')->group(function () {
        Route::get('/',                         [\App\Http\Controllers\BankingController::class, 'index'])->name('index');
        Route::post('entities',                 [\App\Http\Controllers\BankingController::class, 'storeEntity'])->name('entities.store');
        Route::put('entities/{entity}',         [\App\Http\Controllers\BankingController::class, 'updateEntity'])->name('entities.update');
        Route::post('entities/{entity}/csd',    [\App\Http\Controllers\BankingController::class, 'uploadCsd'])->name('entities.csd');
        Route::post('entities/csd-sync',        [\App\Http\Controllers\BankingController::class, 'syncCsds'])->name('entities.csd-sync');
        Route::post('entities/{entity}/fiel',   [\App\Http\Controllers\BankingController::class, 'uploadFiel'])->name('entities.fiel');
        Route::delete('entities/{entity}/fiel', [\App\Http\Controllers\BankingController::class, 'removeFiel'])->name('entities.fiel.destroy');
        Route::post('entities/{entity}/sat-auto', [\App\Http\Controllers\BankingController::class, 'toggleSatAuto'])->name('entities.sat-auto');

        // Facturas recibidas (proveedores) y descarga masiva del SAT
        Route::get('received',                            [\App\Http\Controllers\ReceivedInvoiceController::class, 'index'])->name('received.index');
        Route::post('received/upload',                    [\App\Http\Controllers\ReceivedInvoiceController::class, 'upload'])->name('received.upload');
        Route::post('received/sat',                       [\App\Http\Controllers\ReceivedInvoiceController::class, 'requestSat'])->name('received.sat');
        Route::post('received/sat/{satRequest}/check',    [\App\Http\Controllers\ReceivedInvoiceController::class, 'checkSat'])->name('received.sat.check');
        Route::post('received/{invoice}/link',            [\App\Http\Controllers\ReceivedInvoiceController::class, 'link'])->name('received.link');
        Route::delete('received/{invoice}/link/{movement}', [\App\Http\Controllers\ReceivedInvoiceController::class, 'unlink'])->name('received.unlink');
        Route::post('received/{invoice}/status',          [\App\Http\Controllers\ReceivedInvoiceController::class, 'setStatus'])->name('received.status');
        Route::get('received/{invoice}/xml',              [\App\Http\Controllers\ReceivedInvoiceController::class, 'xml'])->name('received.xml');

        // Cuentas por cobrar
        Route::get('receivables',                         [\App\Http\Controllers\ReceivablesController::class, 'index'])->name('receivables');
        Route::post('accounts',                 [\App\Http\Controllers\BankingController::class, 'storeAccount'])->name('accounts.store');
        Route::put('accounts/{account}',        [\App\Http\Controllers\BankingController::class, 'updateAccount'])->name('accounts.update');
        Route::post('imports',                  [\App\Http\Controllers\BankingController::class, 'import'])->name('imports.store');
        Route::post('imports/{import}/undo',    [\App\Http\Controllers\BankingController::class, 'undoImport'])->name('imports.undo');
        Route::get('template.csv',              [\App\Http\Controllers\BankingController::class, 'template'])->name('template');

        Route::get('reconcile',                         [\App\Http\Controllers\BankReconciliationController::class, 'index'])->name('reconcile');
        Route::post('movements/confirm-suggested',      [\App\Http\Controllers\BankReconciliationController::class, 'confirmSuggested'])->name('movements.confirm-suggested');
        Route::post('movements/{movement}/confirm',     [\App\Http\Controllers\BankReconciliationController::class, 'confirm'])->name('movements.confirm');
        Route::post('movements/{movement}/undo',        [\App\Http\Controllers\BankReconciliationController::class, 'undo'])->name('movements.undo');
        Route::post('movements/{movement}/ignore',      [\App\Http\Controllers\BankReconciliationController::class, 'ignore'])->name('movements.ignore');
        Route::post('movements/{movement}/restore',     [\App\Http\Controllers\BankReconciliationController::class, 'restore'])->name('movements.restore');
    });

    Route::resource('quotes', \App\Http\Controllers\QuoteController::class);
    Route::post('quotes/{quote}/status', [\App\Http\Controllers\QuoteController::class, 'updateStatus'])->name('quotes.status');
    Route::post('quotes/{quote}/generate-contract', [\App\Http\Controllers\ContractController::class, 'generate'])->name('quotes.generateContract');
    Route::get('clients/import', [\App\Http\Controllers\ClientController::class, 'importView'])->name('clients.import');
    Route::post('clients/import-bulk', [\App\Http\Controllers\ClientController::class, 'importBulk'])->name('clients.importBulk');
    Route::resource('clients', \App\Http\Controllers\ClientController::class);
    Route::post('clients/{client}/renew', [\App\Http\Controllers\ClientController::class, 'renew'])->name('clients.renew');
    Route::post('clients/{client}/toggle-historical', [\App\Http\Controllers\ClientController::class, 'toggleHistorical'])->name('clients.toggleHistorical');
    
    // Client Costs
    Route::post('clients/{client}/costs', [\App\Http\Controllers\ClientCostController::class, 'store'])->name('clients.costs.store');
    Route::put('clients/{client}/costs/{cost}', [\App\Http\Controllers\ClientCostController::class, 'update'])->name('clients.costs.update');
    Route::delete('clients/{client}/costs/{cost}', [\App\Http\Controllers\ClientCostController::class, 'destroy'])->name('clients.costs.destroy');

    Route::resource('agencies', \App\Http\Controllers\AgencyController::class)->except(['create', 'show', 'edit']);



    // Settings
    Route::get('settings', [\App\Http\Controllers\SettingController::class, 'edit'])->name('settings.edit');
    Route::post('settings', [\App\Http\Controllers\SettingController::class, 'update'])->name('settings.update');

    // Recursos Humanos (RRHH)
    Route::get('employees/settings', [\App\Http\Controllers\EmployeeController::class, 'settings'])->name('employees.settings');
    Route::post('employees/settings', [\App\Http\Controllers\EmployeeController::class, 'updateSettings'])->name('employees.updateSettings');
    Route::resource('employees', \App\Http\Controllers\EmployeeController::class);
    Route::get('employees/{employee}/contract', [\App\Http\Controllers\EmployeeController::class, 'printContract'])->name('employees.printContract');
    Route::post('employees/{employee}/documents', [\App\Http\Controllers\EmployeeController::class, 'storeDocument'])->name('employees.storeDocument');
    Route::delete('employees/documents/{document}', [\App\Http\Controllers\EmployeeController::class, 'destroyDocument'])->name('employees.destroyDocument');
    Route::post('employees/{employee}/salaries', [\App\Http\Controllers\EmployeeController::class, 'updateSalary'])->name('employees.updateSalary');
    Route::post('employees/{employee}/payroll', [\App\Http\Controllers\EmployeeController::class, 'storePayroll'])->name('employees.storePayroll');
    Route::get('payroll/{receipt}/print', [\App\Http\Controllers\EmployeeController::class, 'printPayroll'])->name('payroll.print');
    // Clientes Recurrentes (planes mensuales con créditos / entregables)
    Route::get('recurring', [\App\Http\Controllers\RecurringDashboardController::class, 'index'])->name('recurring.index');
    Route::get('recurring/clients/{client}', [\App\Http\Controllers\RecurringClientController::class, 'show'])->name('recurring.clients.show');
    Route::post('recurring/clients/{client}/open-cycle', [\App\Http\Controllers\RecurringClientController::class, 'openCycle'])->name('recurring.clients.openCycle');
    Route::post('recurring/clients/{client}/deliverables', [\App\Http\Controllers\RecurringClientController::class, 'createDeliverable'])->name('recurring.clients.deliverables.store');
    Route::post('recurring/clients/{client}/sync-analytics', [\App\Http\Controllers\RecurringClientController::class, 'syncAnalytics'])->name('recurring.clients.syncAnalytics');

    // Configuración de entregables recurrentes dentro de un contrato
    Route::post('contracts/{contract}/services',                       [\App\Http\Controllers\ContractServiceController::class, 'store'])->name('contracts.services.store');
    Route::put('contracts/{contract}/services/{service}',              [\App\Http\Controllers\ContractServiceController::class, 'update'])->name('contracts.services.update');
    Route::delete('contracts/{contract}/services/{service}',           [\App\Http\Controllers\ContractServiceController::class, 'destroy'])->name('contracts.services.destroy');
    Route::post('contracts/{contract}/open-cycle',                     [\App\Http\Controllers\ContractServiceController::class, 'openCycle'])->name('contracts.openCycle');

    // Social Publishing (Fase 3)
    Route::get('social',                                               [\App\Http\Controllers\SocialController::class, 'index'])->name('social.index');
    Route::get('social/clients/{client}',                              [\App\Http\Controllers\SocialController::class, 'show'])->name('social.clients.show');
    Route::get('social/clients/{client}/posts/create',                 [\App\Http\Controllers\SocialController::class, 'createPost'])->name('social.posts.create');
    Route::post('social/clients/{client}/posts',                       [\App\Http\Controllers\SocialController::class, 'storePost'])->name('social.posts.store');
    Route::get('social/clients/{client}/posts/{post}/edit',            [\App\Http\Controllers\SocialController::class, 'editPost'])->name('social.posts.edit');
    Route::post('social/clients/{client}/posts/{post}',                [\App\Http\Controllers\SocialController::class, 'updatePost'])->name('social.posts.update');
    Route::delete('social/clients/{client}/posts/{post}',              [\App\Http\Controllers\SocialController::class, 'destroyPost'])->name('social.posts.destroy');
    Route::post('social/clients/{client}/posts/{post}/publish',        [\App\Http\Controllers\SocialController::class, 'publishNow'])->name('social.posts.publishNow');
    Route::post('social/clients/{client}/posts/{post}/duplicate',      [\App\Http\Controllers\SocialController::class, 'duplicatePost'])->name('social.posts.duplicate');

    // OAuth Social — conectar/desconectar cuentas
    Route::get('social/oauth/{provider}/{client}/redirect',            [\App\Http\Controllers\SocialAuthController::class, 'redirect'])->name('social.oauth.redirect');
    Route::get('social/oauth/{provider}/callback',                     [\App\Http\Controllers\SocialAuthController::class, 'callback'])->name('social.oauth.callback');
    // Elegir qué páginas/cuentas conectar cuando el token alcanza varias.
    Route::get('social/clients/{client}/conexiones/elegir',            [\App\Http\Controllers\SocialAuthController::class, 'selectAccounts'])->name('social.oauth.select');
    Route::post('social/clients/{client}/conexiones/elegir',           [\App\Http\Controllers\SocialAuthController::class, 'storeSelection'])->name('social.oauth.select.store');
    Route::delete('social/accounts/{account}',                         [\App\Http\Controllers\SocialAuthController::class, 'disconnect'])->name('social.accounts.disconnect');

    // Onboarding de la WABA de un cliente vía Embedded Signup.
    Route::get('clients/{client}/whatsapp/conectar',  [\App\Http\Controllers\WhatsAppConnectController::class, 'show'])->name('whatsapp.connect.show');
    Route::post('clients/{client}/whatsapp/conectar', [\App\Http\Controllers\WhatsAppConnectController::class, 'store'])->name('whatsapp.connect.store');
    Route::delete('clients/{client}/whatsapp/{account}', [\App\Http\Controllers\WhatsAppConnectController::class, 'destroy'])->name('whatsapp.connect.destroy');

    // Plantillas de mensaje. Viven por WABA y usan whatsapp_business_management.
    Route::get('whatsapp/plantillas',                          [\App\Http\Controllers\WhatsAppTemplateController::class, 'index'])->name('whatsapp.templates.index');
    Route::post('whatsapp/plantillas/{account}',               [\App\Http\Controllers\WhatsAppTemplateController::class, 'store'])->name('whatsapp.templates.store');
    Route::post('whatsapp/plantillas/{account}/sincronizar',   [\App\Http\Controllers\WhatsAppTemplateController::class, 'sync'])->name('whatsapp.templates.sync');
    Route::delete('whatsapp/plantillas/{template}',            [\App\Http\Controllers\WhatsAppTemplateController::class, 'destroy'])->name('whatsapp.templates.destroy');

    // Conversaciones de WhatsApp. Módulo aparte de Tickets a propósito: una
    // conversación no se cierra, un ticket sí. El ticket se crea desde aquí
    // cuando de la conversación sale trabajo que hay que rastrear.
    Route::get('conversaciones',                    [\App\Http\Controllers\ConversationController::class, 'index'])->name('conversations.index');
    Route::get('conversaciones/{conversation}',     [\App\Http\Controllers\ConversationController::class, 'show'])->name('conversations.show');
    Route::post('conversaciones/{conversation}/responder', [\App\Http\Controllers\ConversationController::class, 'reply'])->name('conversations.reply');
    // Con la ventana de 24 h cerrada, la plantilla es la única salida.
    Route::post('conversaciones/{conversation}/plantilla',  [\App\Http\Controllers\ConversationController::class, 'replyTemplate'])->name('conversations.replyTemplate');
    Route::post('conversaciones/{conversation}/asignar',   [\App\Http\Controllers\ConversationController::class, 'assign'])->name('conversations.assign');
    Route::post('conversaciones/{conversation}/estado',    [\App\Http\Controllers\ConversationController::class, 'updateStatus'])->name('conversations.status');
    Route::post('conversaciones/{conversation}/ia',        [\App\Http\Controllers\ConversationController::class, 'toggleAi'])->name('conversations.toggleAi');
    Route::post('conversaciones/{conversation}/ticket',    [\App\Http\Controllers\ConversationController::class, 'createTicket'])->name('conversations.createTicket');

    // Agentes de IA. Permiso propio: cambiar el prompt es decidir qué le dice
    // el negocio a sus clientes en automático, más grave que responder a mano.
    // Integraciones de la API de plataforma. Existe pantalla además del
    // comando `api:consumidor` porque revocar un token no puede depender de
    // que alguien tenga acceso SSH.
    Route::get('integraciones',                        [\App\Http\Controllers\ApiConsumerController::class, 'index'])->name('integraciones.index');
    Route::post('integraciones',                       [\App\Http\Controllers\ApiConsumerController::class, 'store'])->name('integraciones.store');
    Route::put('integraciones/{integracion}',          [\App\Http\Controllers\ApiConsumerController::class, 'update'])->name('integraciones.update');
    Route::post('integraciones/{integracion}/token',   [\App\Http\Controllers\ApiConsumerController::class, 'rotateToken'])->name('integraciones.token');
    Route::post('integraciones/{integracion}/secreto', [\App\Http\Controllers\ApiConsumerController::class, 'rotateSecret'])->name('integraciones.secreto');
    Route::post('integraciones/{integracion}/estado',  [\App\Http\Controllers\ApiConsumerController::class, 'toggle'])->name('integraciones.toggle');
    Route::delete('integraciones/{integracion}',       [\App\Http\Controllers\ApiConsumerController::class, 'destroy'])->name('integraciones.destroy');

    Route::get('agentes-ia',                   [\App\Http\Controllers\AiAgentController::class, 'index'])->name('ai.agents.index');
    Route::post('agentes-ia',                  [\App\Http\Controllers\AiAgentController::class, 'store'])->name('ai.agents.store');
    Route::put('agentes-ia/{agent}',           [\App\Http\Controllers\AiAgentController::class, 'update'])->name('ai.agents.update');
    Route::delete('agentes-ia/{agent}',        [\App\Http\Controllers\AiAgentController::class, 'destroy'])->name('ai.agents.destroy');
    Route::post('agentes-ia/{agent}/preview',  [\App\Http\Controllers\AiAgentController::class, 'preview'])->name('ai.agents.preview');

    // Tickets
    Route::get('tickets/trash', [\App\Http\Controllers\TicketController::class, 'trash'])->name('tickets.trash');
    Route::post('tickets/{id}/restore', [\App\Http\Controllers\TicketController::class, 'restore'])->name('tickets.restore');
    Route::delete('tickets/empty-trash', [\App\Http\Controllers\TicketController::class, 'emptyTrash'])->name('tickets.emptyTrash');
    Route::get('tickets/archive', [\App\Http\Controllers\TicketController::class, 'archiveList'])->name('tickets.archive');
    Route::post('tickets/{ticket}/toggle-archive', [\App\Http\Controllers\TicketController::class, 'toggleArchive'])->name('tickets.toggleArchive');
    Route::post('tickets/{ticket}/toggle-client-visibility', [\App\Http\Controllers\TicketController::class, 'toggleClientVisibility'])->name('tickets.toggleClientVisibility');
    Route::post('tickets/{ticket}/public-link', [\App\Http\Controllers\TicketController::class, 'generatePublicLink'])->name('tickets.generatePublicLink');
    Route::delete('tickets/{ticket}/public-link', [\App\Http\Controllers\TicketController::class, 'revokePublicLink'])->name('tickets.revokePublicLink');
    Route::resource('tickets', \App\Http\Controllers\TicketController::class);
    Route::post('tickets/{ticket}/message', [\App\Http\Controllers\TicketController::class, 'addMessage'])->name('tickets.addMessage');
    Route::post('tickets/{ticket}/status', [\App\Http\Controllers\TicketController::class, 'updateStatus'])->name('tickets.updateStatus');
    Route::post('tickets/{ticket}/assign', [\App\Http\Controllers\TicketController::class, 'assign'])->name('tickets.assign');
    Route::post('tickets/{ticket}/service', [\App\Http\Controllers\TicketController::class, 'updateService'])->name('tickets.updateService');
    Route::post('tickets/{ticket}/cycle', [\App\Http\Controllers\TicketController::class, 'updateCycle'])->name('tickets.updateCycle');
    Route::post('tickets/{ticket}/start-work', [\App\Http\Controllers\TicketController::class, 'startWork'])->name('tickets.startWork');
    Route::post('tickets/send-team-report', [\App\Http\Controllers\TicketController::class, 'sendTeamReport'])->name('tickets.sendTeamReport');
    Route::put('tickets/messages/{message}', [\App\Http\Controllers\TicketController::class, 'updateMessage'])->name('tickets.messages.update');

    // Activos del cliente (documentos, paletas, tipografías, urls)
    Route::post('clients/{client}/assets',        [\App\Http\Controllers\ClientAssetController::class, 'store'])->name('clients.assets.store');
    Route::post('client-assets/{asset}',          [\App\Http\Controllers\ClientAssetController::class, 'update'])->name('clients.assets.update');
    Route::delete('client-assets/{asset}',        [\App\Http\Controllers\ClientAssetController::class, 'destroy'])->name('clients.assets.destroy');

    // Lienzo / Storyboard del ticket
    Route::post('tickets/{ticket}/canvas',                   [\App\Http\Controllers\TicketCanvasController::class, 'store'])->name('tickets.canvas.store');
    Route::post('tickets/{ticket}/canvas/reorder',           [\App\Http\Controllers\TicketCanvasController::class, 'reorder'])->name('tickets.canvas.reorder');
    Route::post('ticket-canvas-items/{item}/stack/reorder',  [\App\Http\Controllers\TicketCanvasController::class, 'reorderStack'])->name('tickets.canvas.stack.reorder');
    Route::post('ticket-canvas-items/{item}',                [\App\Http\Controllers\TicketCanvasController::class, 'update'])->name('tickets.canvas.update');
    Route::delete('ticket-canvas-items/{item}',              [\App\Http\Controllers\TicketCanvasController::class, 'destroy'])->name('tickets.canvas.destroy');
    Route::post('ticket-canvas-items/{item}/pins',           [\App\Http\Controllers\TicketCanvasController::class, 'addPin'])->name('tickets.canvas.pins.store');
    Route::post('ticket-canvas-pins/{pin}/toggle',           [\App\Http\Controllers\TicketCanvasController::class, 'togglePin'])->name('tickets.canvas.pins.toggle');
    Route::delete('ticket-canvas-pins/{pin}',                [\App\Http\Controllers\TicketCanvasController::class, 'destroyPin'])->name('tickets.canvas.pins.destroy');
    // Reportes (admin)
    Route::resource('reports', \App\Http\Controllers\ReportController::class);
    Route::get('clients/{client}/tickets-json', [\App\Http\Controllers\ReportController::class, 'clientTickets'])->name('clients.tickets-json');
    Route::get('reports/{report}/pdf', [\App\Http\Controllers\ReportController::class, 'pdf'])->name('reports.pdf');

    // Reportes (panel de cliente)
    Route::prefix('client/reports')->name('client.reports.')->group(function () {
        Route::get('/',          [\App\Http\Controllers\ClientReportController::class, 'index'])  ->name('index');
        Route::get('/create',    [\App\Http\Controllers\ClientReportController::class, 'create']) ->name('create');
        Route::post('/',         [\App\Http\Controllers\ClientReportController::class, 'store'])  ->name('store');
        Route::get('/{report}',  [\App\Http\Controllers\ClientReportController::class, 'show'])   ->name('show');
        Route::get('/{report}/pdf', [\App\Http\Controllers\ClientReportController::class, 'pdf'])->name('pdf');
    });
    Route::get('client/my-tickets', [\App\Http\Controllers\ClientReportController::class, 'myTickets'])->name('client.my-tickets');
    Route::get('client/receipt/{clientService}', [\App\Http\Controllers\ClientReportController::class, 'downloadReceipt'])->name('client.receipt.download');

    Route::post('notifications/mark-as-read', [\App\Http\Controllers\DashboardController::class, 'markNotificationsAsRead'])->name('notifications.markAsRead');
    Route::post('notifications/{id}/mark-one-read', [\App\Http\Controllers\DashboardController::class, 'markOneNotificationAsRead'])->name('notifications.markOneRead');

    // Finanzas
    Route::get('finances', [\App\Http\Controllers\FinanceController::class, 'index'])->name('finances.index');
    Route::get('finances/{client}/receipt', [\App\Http\Controllers\FinanceController::class, 'receipt'])->name('finances.receipt');
    Route::post('finances/{client}/send-receipt', [\App\Http\Controllers\FinanceController::class, 'sendReceipt'])->name('finances.send-receipt');

    // Signature Generator
    Route::resource('signature-templates', \App\Http\Controllers\SignatureTemplateController::class);
    Route::get('signature-media', [\App\Http\Controllers\SignatureMediaController::class, 'index'])->name('signature-media.index');
    Route::post('signature-media', [\App\Http\Controllers\SignatureMediaController::class, 'store'])->name('signature-media.store');
    Route::post('signature-media/{signatureMedia}/replace', [\App\Http\Controllers\SignatureMediaController::class, 'replace'])->name('signature-media.replace');
    Route::delete('signature-media/{signatureMedia}', [\App\Http\Controllers\SignatureMediaController::class, 'destroy'])->name('signature-media.destroy');
    Route::get('/client/signatures', [\App\Http\Controllers\SignatureGeneratorController::class, 'index'])->name('client.signatures');

    // Firmas por empleado
    Route::resource('email-signatures', \App\Http\Controllers\EmailSignatureController::class)->except(['show']);
    Route::post('signature-assets', [\App\Http\Controllers\SignatureAssetController::class, 'store'])->name('signature-assets.store');
    Route::put('signature-assets/{signatureAsset}', [\App\Http\Controllers\SignatureAssetController::class, 'update'])->name('signature-assets.update');
    Route::delete('signature-assets/{signatureAsset}', [\App\Http\Controllers\SignatureAssetController::class, 'destroy'])->name('signature-assets.destroy');
});

// Firma pública del empleado — sin auth. Las imágenes se cargan desde los correos.
$firmaRoutes = function (bool $named) {
    $name = fn (\Illuminate\Routing\Route $route, string $as) => $named ? $route->name($as) : $route;

    // Imágenes y link del banner: los piden los correos en cada apertura. Sin
    // sesión ni cookies: con cookie Cloudflare no las cachea, y cada apertura
    // crearía una fila en `sessions`.
    $stateless = [
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \App\Http\Middleware\ApplyRolePreview::class,
        \App\Http\Middleware\HandleInertiaRequests::class,
        \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
        \App\Http\Middleware\EnforceTwoFactorActivation::class,
    ];

    $name(Route::get('firma/{token}', [\App\Http\Controllers\PublicEmailSignatureController::class, 'show'])
        ->middleware('throttle:signature-page'), 'email-signatures.public');
    $name(Route::get('firma/{token}/img/{slot}', [\App\Http\Controllers\PublicEmailSignatureController::class, 'image'])
        ->whereIn('slot', ['logo', 'photo', 'banner'])
        ->middleware('throttle:signature-images')->withoutMiddleware($stateless), 'email-signatures.image');
    $name(Route::get('firma/{token}/link', [\App\Http\Controllers\PublicEmailSignatureController::class, 'bannerLink'])
        ->middleware('throttle:signature-page')->withoutMiddleware($stateless), 'email-signatures.banner-link');
};

if ($signatureHost = \App\Support\SignatureUrls::host()) {
    // Con subdominio, los links nuevos salen con él (las rutas con nombre)…
    Route::domain($signatureHost)->middleware(\App\Http\Middleware\NoIndex::class)
        ->group(fn () => $firmaRoutes(true));
    // …y los ya pegados en correos con el dominio del admin siguen funcionando.
    Route::middleware(\App\Http\Middleware\NoIndex::class)->group(fn () => $firmaRoutes(false));
} else {
    Route::middleware(\App\Http\Middleware\NoIndex::class)->group(fn () => $firmaRoutes(true));
}

// Public ticket preview — no auth required
Route::get('tickets/p/{token}', [\App\Http\Controllers\TicketController::class, 'publicShow'])->name('tickets.public');

require __DIR__ . '/auth.php';

// Public Contract Routes - Test Webhook Deploy
Route::get('contratodeservicio/{token}', [\App\Http\Controllers\ContractController::class, 'show'])->name('contracts.show');
Route::post('contratodeservicio/{token}/sign', [\App\Http\Controllers\ContractController::class, 'sign'])->name('contracts.sign');
Route::get('contratodeservicio/{token}/pdf', [\App\Http\Controllers\ContractController::class, 'downloadPdf'])->name('contracts.download.pdf');

// WhatsApp — Meta llama aquí directo (sin sesión/CSRF).
// GET  = handshake de suscripción, autenticado por el verify_token.
// POST = eventos, autenticados por la firma HMAC del App Secret.
Route::get('whatsapp/webhook', [\App\Http\Controllers\WhatsAppWebhookController::class, 'verify'])
    ->name('whatsapp.webhook.verify');

Route::post('whatsapp/webhook', [\App\Http\Controllers\WhatsAppWebhookController::class, 'receive'])
    ->middleware(\App\Http\Middleware\VerifyMetaSignature::class)
    ->name('whatsapp.webhook.receive');
