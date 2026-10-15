<?php
namespace Database\Seeders;
use App\Models\EnvironmentalSanitationType;
use App\Models\Role;
use Illuminate\Database\Seeder;

class ReferenceSeeder extends Seeder {
    public function run(): void {
        $roles = [
            ['slug' => 'admin', 'name' => 'Admin'],
            ['slug' => 'bhw-head', 'name' => 'BHW Head'],
            ['slug' => 'bhw', 'name' => 'BHW'],
            ['slug' => 'rhm', 'name' => 'RHM'],
            ['slug' => 'rhm-head', 'name' => 'RHM Head'],
            ['slug' => 'phn', 'name' => 'PHN'],
        ];
        foreach ($roles as $r) Role::firstOrCreate(['slug' => $r['slug']], $r);

        $types = [
            ['slug' => 'vegetable-garden', 'name' => 'Vegetable Garden'],
            ['slug' => 'flower-garden', 'name' => 'Flower Garden'],
            ['slug' => 'herbal-garden', 'name' => 'Herbal Garden'],
            ['slug' => 'sanitary-toilet', 'name' => 'Sanitary Toilet'],
            ['slug' => 'compost', 'name' => 'Compost'],
            ['slug' => 'blind-drainage', 'name' => 'Blind Drainage'],
            ['slug' => 'trash-can', 'name' => 'Trash Can'],
            ['slug' => 'iodized-salt', 'name' => 'Iodized Salt'],
        ];
        foreach ($types as $t) EnvironmentalSanitationType::firstOrCreate(['slug' => $t['slug']], $t);
    }
}
