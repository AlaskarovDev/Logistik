<?php

namespace App\Services\Routing;

interface RoutingEngine
{
    public function solve(RoutingProblem $problem): RoutingSolution;
}
