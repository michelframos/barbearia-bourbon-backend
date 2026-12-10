<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('barbeiros', function (Blueprint $table) {
            $table->string('codigo_ponto', 6)->nullable()->after('telefone');
            $table->unique(['id_empresa', 'codigo_ponto'], 'barbeiros_empresa_codigo_ponto_unique');
        });

        Schema::table('assistentes', function (Blueprint $table) {
            $table->string('codigo_ponto', 6)->nullable()->after('telefone');
            $table->unique(['id_empresa', 'codigo_ponto'], 'assistentes_empresa_codigo_ponto_unique');
        });
    }

    public function down(): void
    {
        Schema::table('barbeiros', function (Blueprint $table) {
            $table->dropUnique('barbeiros_empresa_codigo_ponto_unique');
            $table->dropColumn('codigo_ponto');
        });

        Schema::table('assistentes', function (Blueprint $table) {
            $table->dropUnique('assistentes_empresa_codigo_ponto_unique');
            $table->dropColumn('codigo_ponto');
        });
    }
};
