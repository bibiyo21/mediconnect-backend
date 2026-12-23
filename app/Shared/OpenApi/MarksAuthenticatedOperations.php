<?php

namespace App\Shared\OpenApi;

use App\Shared\Http\Middleware\EnsureExpectedAccount;
use Dedoc\Scramble\Contracts\OperationTransformer;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityRequirement;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;

/**
 * Marks every operation behind auth:sanctum as requiring the bearer token
 * (native) or the session cookie (web), so the contract and the generated
 * client know which endpoints need a signed-in user.
 */
final class MarksAuthenticatedOperations implements OperationTransformer
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $middleware = $routeInfo->route->gatherMiddleware();

        $authenticated = collect($middleware)->contains(
            fn (mixed $m) => is_string($m) && ($m === 'auth:sanctum' || str_starts_with($m, 'auth:sanctum,')),
        );

        if ($authenticated) {
            $operation->addSecurity(new SecurityRequirement(['bearer' => []]));
            $operation->addSecurity(new SecurityRequirement(['session' => []]));
            $operation->addParameters([
                (new Parameter(EnsureExpectedAccount::HEADER, 'header'))->setSchema(Schema::fromType((new StringType)->format('uuid')))
                    ->description('Optional safety check, never a credential: the id of the account the client believes is signed in. A different one is refused with 409 ACCOUNT_CHANGED and nothing is read or written.'),
            ]);
        }
    }
}
