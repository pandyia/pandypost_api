<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Trava de reenvio: um e-mail de cobrança por workspace, tipo e dia.
        Schema::create('billing_mail_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->date('sent_on');
            $table->timestamps();

            $table->unique(['workspace_id', 'type', 'sent_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_mail_logs');
    }
};
