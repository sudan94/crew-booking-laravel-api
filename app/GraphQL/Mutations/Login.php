<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Actions\IssueApiToken;
use App\Models\User;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class Login
{
    public function __construct(private readonly IssueApiToken $issueApiToken) {}

    /**
     * @param  array{email: string, password: string}  $args
     * @return array{token: string, user: User}
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): array
    {
        $result = $this->issueApiToken->handle($args['email'], $args['password']);

        // The request carried no token, so the context has no user yet. Set it,
        // so field policies (e.g. User.email) treat the caller as who they just proved to be.
        $context->setUser($result['user']);

        return $result;
    }
}
