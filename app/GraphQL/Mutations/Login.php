<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Actions\IssueApiToken;
use App\Models\User;

final class Login
{
    public function __construct(private readonly IssueApiToken $issueApiToken) {}

    /**
     * @param  array{email: string, password: string}  $args
     * @return array{token: string, user: User}
     */
    public function __invoke(mixed $root, array $args): array
    {
        return $this->issueApiToken->handle($args['email'], $args['password']);
    }
}
