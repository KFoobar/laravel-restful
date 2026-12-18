<?php

namespace KFoobar\Restful\Actions\Token;

use App\Models\Sanctum\PersonalAccessToken;
use InvalidArgumentException;

class ExtendTokenAction
{
    /**
     * Executes the action.
     *
     * @param \App\Models\Sanctum\PersonalAccessToken $token
     * @param int                                  $days
     *
     * @return bool
     */
    public function execute(PersonalAccessToken $token, int $days): bool
    {
        if ($days < 1) {
            throw new InvalidArgumentException('Days must be a positive integer.');
        }

        if (!$token->exists) {
            return false;
        }

        return $token->getConnection()->transaction(function () use ($token, $days): bool {
            $current = $token->newQuery()->lockForUpdate()->findOrFail($token->getKey());
            if (!array_key_exists('expires_at', $current->getAttributes())) {
                return true;
            }

            $expires = $current->expires_at;
            $token->expires_at = $expires;
            $token->syncOriginalAttribute('expires_at');

            if ($expires === null) {
                return true;
            }

            $now = now();
            $start = $expires->greaterThan($now) ? $expires->copy() : $now;

            return $token->update(['expires_at' => $start->addDays($days)]);
        });
    }
}
