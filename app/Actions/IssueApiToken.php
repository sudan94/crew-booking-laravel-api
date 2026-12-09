<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class IssueApiToken
{
    /**
     * Check the credentials and create a Sanctum token.
     *
     * @return array{token: string, user: User}
     *
     * @throws ValidationException on wrong email or password (same message for both)
     */
    public function handle(string $email, string $password): array
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null || ! Hash::check($password, $user->password)) {
            // One message for "no such user" and "wrong password", so the API
            // doesn't reveal which emails exist.
            throw ValidationException::withMessages(['email' => [__('auth.failed')]]);
        }

        // Only a SHA-256 hash of the token is stored; the plain text is returned once.
        return [
            'token' => $user->createToken('graphql')->plainTextToken,
            'user' => $user,
        ];
    }
}
