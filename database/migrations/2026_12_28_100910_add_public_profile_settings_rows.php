<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const KEYS = [
        'hospital_about',
        'hospital_whatsapp',
        'hospital_map_url',
        'hospital_working_hours',
    ];

    public function up(): void
    {
        foreach (self::KEYS as $key) {
            DB::table('settings')->insertOrIgnore([
                'key' => $key,
                'value' => '',
                'group' => 'hospital',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', self::KEYS)->delete();
    }
};
