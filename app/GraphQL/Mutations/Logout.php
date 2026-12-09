<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class Logout
{
    /**
     * Revoke only the token used for this request; other devices stay logged in.
     *
     * @param  array<string, mixed>  $args
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): bool
    {
        /** @var User $user */
        $user = $context->user();
        $token = $user->currentAccessToken();

        // Typed as PersonalAccessToken, but a user authenticated by session
        // cookie (Sanctum's SPA mode) carries a TransientToken with no delete().
        // @phpstan-ignore instanceof.alwaysTrue
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return true;
    }
}
