<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('console_notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->string('actor_type', 20); // admin, seller, seller_staff
            $table->unsignedBigInteger('actor_id');
            $table->string('kind', 40);
            $table->boolean('email')->default(false);
            $table->boolean('bell')->default(true);
            $table->timestamps();
            $table->unique(['actor_type', 'actor_id', 'kind'], 'console_notification_preference_unique');
            $table->index(['actor_type', 'actor_id'], 'console_notification_preference_actor_idx');
        });
    }

    public function down(): void { Schema::dropIfExists('console_notification_preferences'); }
};
