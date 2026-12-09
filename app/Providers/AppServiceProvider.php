<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\BookingStatus;
use App\Enums\ResourceType;
use App\Enums\UserRole;
use GraphQL\Type\Definition\PhpEnumType;
use Illuminate\Support\ServiceProvider;
use Nuwave\Lighthouse\Schema\TypeRegistry;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(TypeRegistry $typeRegistry): void
    {
        // The PHP enums are the GraphQL enums: case names become the GraphQL
        // values (TENTATIVE), and resolvers receive and return enum instances.
        foreach ([BookingStatus::class, ResourceType::class, UserRole::class] as $enum) {
            $typeRegistry->registerLazy(
                class_basename($enum),
                static fn (): PhpEnumType => new PhpEnumType($enum),
            );
        }
    }
}
