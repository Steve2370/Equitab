<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tableau de bord admin : ce qui manquait pour suivre la plateforme.
 *
 * - site_visits : pages vues, ANONYMES (Loi 25) : ni IP, ni cookie, ni compte.
 *   Le visiteur est une empreinte qui change chaque jour (sel quotidien jamais
 *   enregistré en base) : impossible de suivre une personne d'un jour à l'autre.
 * - audit_logs (table existante, jamais alimentée) : journal des connexions et
 *   des actions. Les colonnes « auditable » deviennent facultatives (une
 *   connexion ne vise aucun modèle) et « metadata » garde quelques détails choisis.
 * - member_presence : dernière connexion et dernier passage de chaque membre
 *   (qui est en ligne, qui n'est jamais revenu). Table à part pour ne jamais
 *   réécrire la ligne users à chaque page vue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_visits', function (Blueprint $table) {
            $table->id();
            $table->char('visitor', 16);
            $table->char('session', 16);
            $table->string('path', 255);
            $table->string('referrer', 120)->nullable();
            $table->string('source', 40)->default('direct');
            $table->char('country', 2)->nullable();
            $table->string('device', 12)->default('ordinateur');
            $table->string('browser', 20)->nullable();
            $table->string('os', 20)->nullable();
            $table->boolean('is_member')->default(false);
            $table->timestamp('created_at')->useCurrent();
            $table->index('created_at');
            $table->index(['visitor', 'created_at']);
            $table->index('session');
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('auditable_type')->nullable()->change();
            $table->unsignedBigInteger('auditable_id')->nullable()->change();
            $table->json('metadata')->nullable();
            $table->index('created_at');
            $table->index(['action', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index('ip_address');
        });

        Schema::create('member_presence', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_visits');

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropIndex(['action', 'created_at']);
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropIndex(['ip_address']);
            $table->dropColumn('metadata');
        });

        Schema::dropIfExists('member_presence');
    }
};
