<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A quién se le mandan facturas y recibos.
 *
 *  - client_contacts: las personas de un cliente que reciben documentos (el
 *    dueño, la contadora, quien paga…), opcionalmente de una de sus razones
 *    sociales, y qué recibe cada una.
 *  - email_deliveries: cada envío de una factura, complemento o recibo: a
 *    quién, con qué asunto y quién lo mandó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('billing_profile_id')->nullable()->constrained('client_billing_profiles')->nullOnDelete();
            $table->string('name')->nullable();
            $table->string('email');
            $table->string('role', 60)->nullable();         // "Contadora", "Pagos", "Dueño"…
            $table->boolean('receives_invoices')->default(true);
            $table->boolean('receives_receipts')->default(true);
            $table->timestamps();

            $table->unique(['client_id', 'email']);
        });

        Schema::create('email_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->string('document_type', 12);            // invoice | complement | receipt
            $table->unsignedBigInteger('document_id');
            $table->json('recipients');
            $table->string('subject');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 8)->default('sent');   // sent | partial | failed
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['document_type', 'document_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_deliveries');
        Schema::dropIfExists('client_contacts');
    }
};
