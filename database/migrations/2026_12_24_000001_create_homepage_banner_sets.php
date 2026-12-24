<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('homepage_banner_sets', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->string('name', 120);
            $table->timestamps();
        });
        Schema::table('homepage_banners', function (Blueprint $table) {
            $table->foreignId('banner_set_id')->nullable()->constrained('homepage_banner_sets')->cascadeOnDelete();
            $table->string('wide_image', 1000)->nullable();
            $table->boolean('eyebrow_pill')->default(false);
            $table->string('line_alignment', 16)->nullable();
            $table->json('text_sizes')->nullable();
            $table->json('text_styles')->nullable();
            $table->json('text_offsets')->nullable();
            $table->json('custom_text')->nullable();
        });
        $id = DB::table('homepage_banner_sets')->insertGetId(['type' => 'three', 'name' => 'Homepage banners', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('homepage_banners')->whereNull('banner_set_id')->update(['banner_set_id' => $id]);
    }

    public function down(): void
    {
        Schema::table('homepage_banners', function (Blueprint $table) {
            $table->dropConstrainedForeignId('banner_set_id');
            $table->dropColumn(['wide_image', 'eyebrow_pill', 'line_alignment', 'text_sizes', 'text_styles', 'text_offsets', 'custom_text']);
        });
        Schema::dropIfExists('homepage_banner_sets');
    }
};
