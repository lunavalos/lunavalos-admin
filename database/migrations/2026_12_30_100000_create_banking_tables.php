<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bancos y conciliación de cobranza.
 *
 *  - fiscal_entities: las razones sociales que emiten (multiemisor). Cada una
 *    con su RFC y régimen: RESICO (626), persona física con actividad
 *    empresarial (612) o persona moral (601).
 *  - bank_accounts: cuentas bancarias de cada emisor.
 *  - bank_statement_imports: cada archivo de estado de cuenta que se subió.
 *  - bank_movements: los movimientos leídos del banco.
 *  - bank_movement_client_payment: qué pagos de cobranza liquidó cada
 *    depósito (un depósito puede cubrir varias mensualidades).
 *  - client_bank_identifiers: lo que el sistema aprende al confirmar —la
 *    CLABE y el nombre con que paga cada cliente— para reconocerlo solo la
 *    próxima vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_entities', function (Blueprint $table) {
            $table->id();
            $table->string('name');                       // alias corto para la interfaz
            $table->string('legal_name');                 // razón social / nombre como en el CFDI
            $table->string('rfc', 13)->unique();
            $table->string('person_type', 10);            // fisica | moral
            $table->string('tax_regime', 5);              // c_RegimenFiscal: 626, 612, 601…
            $table->string('tax_zip_code', 10)->nullable();
            $table->string('invoice_series', 10)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_entity_id')->constrained()->cascadeOnDelete();
            $table->string('bank');                       // "Banamex"
            $table->string('alias');
            $table->string('account_number', 30)->nullable();
            $table->string('clabe', 18)->nullable();
            $table->string('currency', 3)->default('MXN');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('bank_statement_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('file_name');
            $table->string('format', 40);
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->decimal('opening_balance', 14, 2)->nullable();
            $table->decimal('closing_balance', 14, 2)->nullable();
            $table->unsignedInteger('rows_read')->default(0);
            $table->unsignedInteger('rows_imported')->default(0);
            $table->unsignedInteger('rows_duplicated')->default(0);
            $table->json('warnings')->nullable();
            // Al deshacer se borran los movimientos pero el renglón se queda:
            // que se subió un archivo y luego se retiró es parte de la historia.
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bank_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_statement_import_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->string('reference', 60)->nullable();
            $table->text('description');
            $table->string('flow', 10);                   // ingreso | egreso
            $table->decimal('amount', 14, 2);             // siempre positivo
            $table->decimal('balance', 14, 2)->nullable();
            // Huella anti-duplicado: solo con lo que dice el banco.
            $table->string('fingerprint', 64);

            $table->string('counterparty_name')->nullable();
            $table->string('counterparty_account', 20)->nullable();
            $table->string('counterparty_rfc', 13)->nullable();

            // Conciliación
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('suggested_client_payment_id')->nullable()->constrained('client_payments')->nullOnDelete();
            $table->string('suggestion_reason')->nullable();
            $table->string('reconciliation_status', 20)->default('pendiente'); // pendiente | conciliado | ignorado
            $table->foreignId('reconciled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reconciled_at')->nullable();

            $table->json('raw')->nullable();
            $table->timestamps();

            $table->unique(['bank_account_id', 'fingerprint']);
            $table->index(['flow', 'reconciliation_status']);
            $table->index('date');
        });

        Schema::create('bank_movement_client_payment', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_movement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_payment_id')->constrained()->cascadeOnDelete();
            // Cómo estaba el pago antes de conciliarlo, para poder deshacer.
            $table->json('previous_state')->nullable();
            $table->timestamps();

            $table->unique('client_payment_id');
        });

        Schema::create('client_bank_identifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);                   // account | name | rfc
            $table->string('value');
            $table->timestamps();

            $table->unique(['kind', 'value']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_bank_identifiers');
        Schema::dropIfExists('bank_movement_client_payment');
        Schema::dropIfExists('bank_movements');
        Schema::dropIfExists('bank_statement_imports');
        Schema::dropIfExists('bank_accounts');
        Schema::dropIfExists('fiscal_entities');
    }
};
