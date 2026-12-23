<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trinks_webhook_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_empresa')->nullable();
            $table->string('id_estabelecimento_trinks')->nullable();
            $table->string('sns_type')->nullable();
            $table->string('message_id')->nullable();
            $table->unsignedSmallInteger('tipo_evento')->nullable();
            $table->unsignedBigInteger('id_agendamento_trinks')->nullable();
            $table->string('status', 20);
            $table->string('motivo')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('erro')->nullable();
            $table->longText('payload')->nullable();
            $table->json('headers')->nullable();
            $table->string('ip', 45)->nullable();
            $table->unsignedInteger('duracao_ms')->nullable();
            $table->timestamps();

            $table->index(['id_empresa', 'created_at']);
            $table->index('id_estabelecimento_trinks');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trinks_webhook_logs');
    }
};
