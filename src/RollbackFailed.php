<?php

namespace Audit;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class RollbackFailed extends RuntimeException
{
    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage()], 409);
    }
}
