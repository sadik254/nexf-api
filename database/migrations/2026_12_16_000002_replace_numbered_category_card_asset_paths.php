<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $assets = [
            '1' => 'women',
            '2' => 'men',
            '3' => 'kids',
            '4' => 'boy',
        ];

        foreach ($assets as $number => $name) {
            DB::table('homepage_category_cards')
                ->where('image', '/assets/category/'.$number.'.png')
                ->update([
                    'image' => '/assets/category/'.$name.'.png',
                    'updated_at' => now(),
                ]);

            DB::table('homepage_category_cards')
                ->where('mobile_image', '/assets/category/'.$number.'m.png')
                ->update([
                    'mobile_image' => '/assets/category/'.$name.'-m.png',
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // Keep the current named asset paths if this data migration is rolled back.
    }
};
