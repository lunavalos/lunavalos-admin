<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una razón social eliminada se borra de forma lógica: sus pagos ya
 * facturados o cobrados siguen diciendo a qué empresa fueron.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_billing_profiles', fn (Blueprint $t) => $t->softDeletes());
    }

    public function down(): void
    {
        Schema::table('client_billing_profiles', fn (Blueprint $t) => $t->dropSoftDeletes());
    }
};
