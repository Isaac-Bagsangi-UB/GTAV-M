<?php

namespace Database\Seeders;

use App\Models\Event;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Venue photos for the demo events, one per city. The photos ship with the project in
 * database/seeders/covers, so seeding needs no internet. Run it on its own to add the photos to a
 * database that was seeded without them:
 *
 *     php artisan db:seed --class=CoverPhotoSeeder
 *
 * Covers that a chapter manager uploaded are never replaced.
 */
class CoverPhotoSeeder extends Seeder
{
    /**
     * One freely licensed Wikimedia Commons photo per city: the Commons file name and its author.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const PHOTOS = [
        'Singapore' => ['1 Singapore skyline.jpg', 'chensiyuan'],
        'Rotterdam' => ['Rotterdam-Skyline (cropped).jpg', 'acediscovery'],
        'Houston' => ['George R. Brown Convention Center - Houston, Texas - DSC01321.JPG', 'Daderot'],
        'Sao Paulo' => ['São Paulo Expo após a inauguração - 2016.jpg', 'GL Events Exhibitions Ltda., PANROTAS Editora'],
        'Novosibirsk' => ['Expocentre Novosibirsk.jpg', 'Татьяна Чесных'],
        'Dubai' => ['Dubai World Trade Centre and skyline.jpg', 'Hawkeye7'],
        'Tokyo' => ['Tokyo Big Sight exterior 2024-02-12.jpg', 'Masahiko OHKUBO'],
        'Mumbai' => ['Jio world convention centre.jpg', 'Adeenshahir'],
        'Manila' => ['Manila Bay, Sunset, Philippines.jpg', 'Vyacheslav Argenberg'],
        'Cebu City' => ['Cebu City skyline, CCLEX Bridge west pylon drone view (Cebu City; 01-21-2025).jpg', 'Patrickroque01'],
        'Davao City' => ['Davao City skyline 02.jpg', 'Teemu Väisänen'],
        'Baguio City' => ['Baguio Convention Center, July 2025 (1).jpg', 'Ralff Nestor Nacor'],
    ];

    public function run(): void
    {
        foreach (self::PHOTOS as $city => [$fileName, $photographer]) {
            $slug = Str::slug($city);
            $bundled = database_path("seeders/covers/{$slug}.jpg");
            $path = "event-covers/demo/{$slug}.jpg";

            if (! is_file($bundled)) {
                continue;
            }
            if (! Storage::disk('local')->exists($path)) {
                Storage::disk('local')->put($path, file_get_contents($bundled));
            }

            Event::where('city', $city)
                ->where(fn ($query) => $query->whereNull('cover_path')->orWhere('cover_path', 'like', 'event-covers/demo/%'))
                ->update([
                    'cover_path' => $path,
                    'cover_credit' => 'Photo: '.$photographer.' / Wikimedia Commons ('.$fileName.')',
                ]);
        }
    }
}
