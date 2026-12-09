<?php

declare(strict_types=1);

namespace App\GraphQL\Directives;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Nuwave\Lighthouse\Auth\AuthServiceProvider;
use Nuwave\Lighthouse\Execution\Arguments\ArgumentSet;
use Nuwave\Lighthouse\Exceptions\AuthenticationException;
use Nuwave\Lighthouse\Schema\AST\ASTHelper;
use Nuwave\Lighthouse\Schema\Directives\BaseDirective;
use Nuwave\Lighthouse\Schema\Values\FieldValue;
use Nuwave\Lighthouse\Support\Contracts\FieldMiddleware;

/**
 * Makes @guard run BEFORE argument validation.
 *
 * @rules validation is an argument-set transformer, and Lighthouse runs all
 * transformers before any resolver wrapper such as @guard. So a caller
 * without a token got validation errors first, and `exists:` rules told them
 * which project, resource and booking IDs exist.
 *
 * Registered first in lighthouse.field_middleware. On fields that carry @guard
 * (type-level @guard is copied onto each field), it rejects unauthenticated
 * requests before validation runs. @guard itself still runs afterwards and
 * sets the user on the GraphQL context.
 *
 * Limitation: uses the default guards from lighthouse.guards and ignores the
 * "with" argument of the guard directive, which this schema doesn't use.
 */
final class AuthenticateFirstDirective extends BaseDirective implements FieldMiddleware
{
    public function __construct(private readonly AuthFactory $auth) {}

    public static function definition(): string
    {
        return /** @lang GraphQL */ <<<'GRAPHQL'
"""
Internal: registered as global field middleware, not meant for use in the schema.
"""
directive @authenticateFirst on FIELD_DEFINITION
GRAPHQL;
    }

    public function handleField(FieldValue $fieldValue): void
    {
        if (! ASTHelper::hasDirective($this->definitionNode, 'guard')) {
            return;
        }

        // Validation is an argument-set transformer, and Lighthouse runs every
        // transformer before any resolver wrapper (FieldValue::finishResolver).
        // So this check must be a transformer too. Being first in the config,
        // it's added first and runs before validation.
        $fieldValue->addArgumentSetTransformer(function (ArgumentSet $argumentSet): ArgumentSet {
            $guards = AuthServiceProvider::guards();

            foreach ($guards as $guard) {
                if ($this->auth->guard($guard)->check()) {
                    return $argumentSet;
                }
            }

            throw new AuthenticationException(AuthenticationException::MESSAGE, $guards);
        });
    }
}
