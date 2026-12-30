<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Razones sociales de facturación de un cliente.
 *
 * Un cliente (p. ej. Macadam) tiene un contrato, pero factura y paga desde
 * varias empresas: cada una con su RFC y su parte de la mensualidad. Cada
 * pago programado se reparte en uno por razón social, para que cada uno lleve
 * su propio CFDI, empate 1 a 1 con su depósito y se vea quién no ha pagado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_billing_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('name');                       // alias corto: "Kandado Operativo"
            $table->string('legal_name');                 // como en la constancia
            $table->string('rfc', 13);
            $table->string('tax_regime', 5);
            $table->string('cfdi_use', 5)->default('G03');
            $table->string('tax_zip_code', 10);
            $table->string('email')->nullable();          // a dónde mandar su factura
            // Su parte de cada pago (antes de IVA). Al repartir, deben sumar el pago.
            $table->decimal('share_amount', 14, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['client_id', 'rfc']);
            $table->index('rfc');
        });

        Schema::table('client_payments', function (Blueprint $table) {
            $table->foreignId('billing_profile_id')->nullable()->after('client_id')
                ->constrained('client_billing_profiles')->nullOnDelete();
        });

        Schema::table('client_bank_identifiers', function (Blueprint $table) {
            $table->foreignId('billing_profile_id')->nullable()->after('client_id')
                ->constrained('client_billing_profiles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('client_bank_identifiers', fn (Blueprint $t) => $t->dropConstrainedForeignId('billing_profile_id'));
        Schema::table('client_payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('billing_profile_id'));
        Schema::dropIfExists('client_billing_profiles');
    }
};
