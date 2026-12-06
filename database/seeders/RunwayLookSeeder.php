<?php

namespace Database\Seeders;

use App\Models\Look;
use Illuminate\Database\Seeder;

class RunwayLookSeeder extends Seeder
{
    public function run(): void
    {
        $titles = [
            'Plum track pants', 'Olive track pants', 'Cocoa track pants', 'Espresso track pants',
            'Pink sweat shorts', 'Sky-blue sweat shorts', 'Rose wide-leg pants', 'Black track pants',
            'Plum sweat shorts', 'Sky-blue sweat shorts', 'Pink sweat shorts', 'Black sweat shorts',
            'Plum track pants', 'Olive track pants', 'Mocha track pants', 'Rose track pants',
            'Cocoa track pants', 'Black track pants', 'Grey track pants', 'Sky-blue track pants',
            'Navy track pants', 'Cocoa sweat shorts', 'Black sweat shorts', 'Grey wide-leg pants',
            'Rose track pants', 'Sky-blue track pants',
        ];

        foreach ($titles as $index => $title) {
            $position = $index + 1;
            Look::firstOrCreate(
                ['slug' => "roundneck-look-$position"],
                [
                    'title' => $title,
                    'image_url' => '/models/pose-'.str_pad((string) $position, 2, '0', STR_PAD_LEFT).'.png',
                    'position' => $position,
                    'is_active' => true,
                ],
            );
        }
    }
}
