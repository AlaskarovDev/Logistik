<?php

namespace App\Services\Routing;

use Throwable;

/** Solves with VROOM when configured, falling back to the heuristic. */
class EngineResolver
{
    public function solve(RoutingProblem $problem): RoutingSolution
    {
        $url = config('integrations.routing.vroom_url');

        if (filled($url)) {
            try {
                return (new VroomEngine($url))->solve($problem);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return (new HeuristicEngine)->solve($problem);
    }
}
