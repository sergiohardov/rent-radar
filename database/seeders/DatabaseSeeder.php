<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([CitySeeder::class, DistrictSeeder::class, LandmarkSeeder::class, CriterionSeeder::class, SearchSeeder::class]);
    }
}
