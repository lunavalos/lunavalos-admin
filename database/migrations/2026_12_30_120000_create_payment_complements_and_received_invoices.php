<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Complemento de pago, facturas recibidas y descarga del SAT.
 *
 *  - payment_complements: los CFDI de pago (REP) que liquidan, total o en
 *    parcialidades, una factura a crédito (PPD).
 *  - fiscal_entities.fiel_*: la e.firma de cada emisor para pedir al SAT sus
 *    facturas recibidas. La llave y su contraseña van cifradas con APP_KEY.
 *  - sat_download_requests: cada solicitud de descarga masiva. El SAT no
 *    contesta en el momento: se solicita, se verifica y luego se descarga.
 *  - received_invoices: las facturas de proveedores de cada emisor.
 *  - bank_movement_received_invoice: qué retiro del banco pagó cada factura.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_complements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fiscal_entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('issued_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('facturama_id')->nullable();
            $table->string('uuid', 40)->nullable();
            $table->string('series', 10)->nullable();
            $table->string('folio', 20)->nullable();
            $table->date('payment_date');
            $table->string('payment_form', 2);
            $table->decimal('amount', 14, 2);
            $table->unsignedInteger('partiality');
            $table->decimal('previous_balance', 14, 2);
            $table->decimal('remaining_balance', 14, 2);
            $table->string('status', 12);                 // issued | canceled | error
            $table->string('xml_path')->nullable();
            $table->string('pdf_path')->nullable();
            $table->json('request_snapshot')->nullable();
            $table->json('response_snapshot')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('canceled_at')->nullable();
            $table->timestamps();

            $table->index(['invoice_id', 'status']);
        });

        Schema::table('fiscal_entities', function (Blueprint $table) {
            $table->text('fiel_certificate')->nullable();   // .cer en base64 (es público)
            $table->text('fiel_private_key')->nullable();   // .key, cifrado
            $table->text('fiel_password')->nullable();      // cifrado
            $table->timestamp('fiel_valid_until')->nullable();
            $table->boolean('sat_auto_download')->default(false);
        });

        Schema::create('sat_download_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('request_id')->nullable();       // el del SAT
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->string('status', 12)->default('pendiente'); // pendiente | terminada | vacia | fallida
            $table->json('packages')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('cfdis')->default(0);
            $table->unsignedInteger('imported')->default(0);
            $table->unsignedInteger('repeated')->default(0);
            $table->text('message')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('received_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sat_download_request_id')->nullable()->constrained()->nullOnDelete();
            $table->string('uuid', 40)->unique();
            $table->string('cfdi_type', 1);                 // I | E | P
            $table->string('series', 25)->nullable();
            $table->string('folio', 40)->nullable();
            $table->dateTime('issued_at');
            $table->string('issuer_rfc', 13);
            $table->string('issuer_name')->nullable();
            $table->string('issuer_regime', 5)->nullable();
            $table->string('receiver_rfc', 13);
            $table->string('cfdi_use', 5)->nullable();
            $table->string('payment_method', 3)->nullable(); // PUE | PPD
            $table->string('payment_form', 2)->nullable();
            $table->string('currency', 3)->default('MXN');
            $table->decimal('exchange_rate', 14, 6)->default(1);
            $table->decimal('subtotal', 14, 2);
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('taxes', 14, 2)->default(0);      // trasladados
            $table->decimal('retentions', 14, 2)->default(0);
            $table->decimal('total', 14, 2);
            $table->string('concept')->nullable();           // primer concepto, para la lista
            $table->string('source', 4);                     // sat | xml
            $table->string('xml_path');
            $table->string('match_status', 12)->default('pendiente'); // pendiente | ligada | sin_pago
            $table->timestamps();

            $table->index(['fiscal_entity_id', 'issued_at']);
            $table->index('issuer_rfc');
        });

        Schema::create('bank_movement_received_invoice', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_movement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('received_invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['bank_movement_id', 'received_invoice_id'], 'bm_ri_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_movement_received_invoice');
        Schema::dropIfExists('received_invoices');
        Schema::dropIfExists('sat_download_requests');
        Schema::table('fiscal_entities', fn (Blueprint $t) => $t->dropColumn(['fiel_certificate', 'fiel_private_key', 'fiel_password', 'fiel_valid_until', 'sat_auto_download']));
        Schema::dropIfExists('payment_complements');
    }
};
