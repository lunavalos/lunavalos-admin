<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facturama Multiemisor: cada cliente tiene su emisor predeterminado, cada
 * factura recuerda con qué emisor se timbró, y cada emisor sabe si ya subió
 * su CSD (sello digital) a Facturama.
 *
 * Del CSD no se guarda nada aquí: el .cer, el .key y su contraseña se mandan
 * a Facturama, que es quien sella. Solo se apunta cuándo se subió.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fiscal_entities', function (Blueprint $table) {
            $table->timestamp('csd_uploaded_at')->nullable()->after('invoice_series');
        });

        Schema::table('clients', function (Blueprint $table) {
            $table->foreignId('fiscal_entity_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('fiscal_entity_id')->nullable()->after('contract_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $t) => $t->dropConstrainedForeignId('fiscal_entity_id'));
        Schema::table('clients', fn (Blueprint $t) => $t->dropConstrainedForeignId('fiscal_entity_id'));
        Schema::table('fiscal_entities', fn (Blueprint $t) => $t->dropColumn('csd_uploaded_at'));
    }
};
