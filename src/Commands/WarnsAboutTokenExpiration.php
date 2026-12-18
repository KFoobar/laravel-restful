<?php

namespace KFoobar\Restful\Commands;

use App\Models\User;
use Laravel\Sanctum\HasApiTokens;
use ReflectionMethod;

trait WarnsAboutTokenExpiration
{
    private function warnAboutTokenExpiration(User $user, ?int $days): void
    {
        if ($days === null || !method_exists($user, 'createToken')) {
            return;
        }

        $standard = new ReflectionMethod(HasApiTokens::class, 'createToken');
        $method = new ReflectionMethod($user, 'createToken');
        if ($standard->getNumberOfParameters() >= 3 || $method->getFileName() !== $standard->getFileName()
            || $method->getStartLine() !== $standard->getStartLine()) {
            return;
        }

        $minutes = config('sanctum.expiration');
        $issued = now();
        if ($minutes && $issued->copy()->addDays($days)->subMinutes($minutes)->gte($issued)) {
            return;
        }

        $this->warn('Sanctum 2 ignores --days. This token may remain valid past the requested date.');
    }
}
