<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->json('permissions');
            $table->timestamps();
        });

        // An employee whose role is deleted can see nothing until they get a new one.
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('role_id')->nullable()->after('role')->constrained()->nullOnDelete();
        });

        $roleId = DB::table('roles')->insertGetId([
            'name' => 'Client Communication',
            'permissions' => json_encode([
                'leads' => ['view', 'create', 'edit'],
                'clients' => ['view', 'edit'],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Staff could see everything until now; they start with the limited role.
        DB::table('users')->where('role', 'staff')->update(['role_id' => $roleId]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('role_id'));
        Schema::dropIfExists('roles');
    }
};
