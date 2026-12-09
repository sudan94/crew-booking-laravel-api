<?php

declare(strict_types=1);

namespace App\GraphQL\Resolvers;

use App\GraphQL\BatchLoaders\IsAvailableLoader;
use App\Models\Resource;
use GraphQL\Deferred;
use GraphQL\Type\Definition\ResolveInfo;
use Nuwave\Lighthouse\Execution\BatchLoader\BatchLoaderRegistry;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class ResourceIsAvailable
{
    /**
     * @param  array{from: \Illuminate\Support\Carbon, to: \Illuminate\Support\Carbon}  $args
     */
    public function __invoke(Resource $resource, array $args, GraphQLContext $context, ResolveInfo $resolveInfo): Deferred
    {
        // One loader per field path (list indices ignored), so all 50 resources share it.
        $loader = BatchLoaderRegistry::instance(
            $resolveInfo->path,
            static fn (): IsAvailableLoader => new IsAvailableLoader($args['from'], $args['to']),
        );

        return $loader->load($resource->id);
    }
}
