<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('messenger_url')->nullable()->after('whatsapp');
        });

        // Colleagues who may open a lead that is assigned to someone else.
        Schema::create('lead_user', function (Blueprint $table) {
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['lead_id', 'user_id']);
        });
    }

    /** Loses the Messenger links and who the leads were shared with. */
    public function down(): void
    {
        Schema::dropIfExists('lead_user');
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('messenger_url'));
    }
};
