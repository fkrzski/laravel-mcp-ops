<?php

declare(strict_types=1);

use Fkrzski\LaravelMcpOps\Support\Locations;

mutates(Locations::class);

it('takes the first place in the application, relative to it', function (): void {
    expect(new Locations('/app')->first(['/app/vendor/laravel/framework/src/Illuminate/Database/Connection.php:406', '/app/app/Services/OrderService.php:88', '/app/routes/web.php:12']))
        ->toBe('app/Services/OrderService.php:88');
});

it('passes over the entry files', function (): void {
    expect(new Locations('/app')->first(['/app/artisan:16', '/app/public/index.php:17', '/app/public/frankenphp-worker.php:3', '/app/app/Jobs/SyncOrders.php:31']))
        ->toBe('app/Jobs/SyncOrders.php:31');
});

it('keeps a file named like an entry file elsewhere in the application', function (): void {
    expect(new Locations('/app')->first(['/app/app/Console/artisan:4']))->toBe('app/Console/artisan:4');
});

it('has no location for places in vendor and the entry files alone', function (): void {
    expect(new Locations('/app')->first(['/app/vendor/laravel/framework/src/Illuminate/Queue/Worker.php:812', '/app/artisan:16']))->toBeNull()
        ->and(new Locations('/app')->first([]))->toBeNull();
});

it('keeps a place outside the application absolute', function (): void {
    expect(new Locations('/app')->first(['/app-old/Foo.php:3']))->toBe('/app-old/Foo.php:3');
});

it('reads the places of Windows as paths with slashes', function (): void {
    expect(new Locations('C:\app')->first(['C:\app\vendor\guzzlehttp\promises\src\Promise.php:251', 'C:\app\public\index.php:17', 'C:\app\app\Services\ReportBuilder.php:462']))
        ->toBe('app/Services/ReportBuilder.php:462');
});
