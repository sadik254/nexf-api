<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $categories = [
            'women.png' => '1',
            'men.png' => '2',
            'kids.png' => '3',
            'boy.png' => '4',
        ];

        foreach ($categories as $legacy => $asset) {
            DB::table('homepage_category_cards')
                ->where('image', '/assets/category/'.$legacy)
                ->update([
                    'image' => '/assets/category/'.$asset.'.png',
                    'mobile_image' => '/assets/category/'.$asset.'m.png',
                    'updated_at' => now(),
                ]);
        }

        foreach (range(1, 7) as $asset) {
            DB::table('homepage_offer_blocks')
                ->where('image', '/assets/offer/'.$asset.'.png')
                ->whereNull('mobile_image')
                ->update([
                    'mobile_image' => '/assets/offer/'.$asset.'m.png',
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // This data upgrade intentionally keeps the newer asset paths on rollback.
    }
};
