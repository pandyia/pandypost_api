<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            // Todo workspace nasce bloqueado, sem limites, até ganhar uma assinatura
            $table->string('access_level')->default('blocked')->index();
            $table->timestamp('past_due_since')->nullable();
            $table->json('access_limits')->nullable();
            $table->json('access_modules')->nullable();
            // Quem iniciou o checkout: destinatário dos e-mails de cobrança.
            $table->foreignId('billing_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropConstrainedForeignId('billing_user_id');
            $table->dropColumn(['access_level', 'past_due_since', 'access_limits', 'access_modules']);
        });
    }
};
