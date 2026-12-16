<?php

namespace App\Manufacturing\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A business-rule rejection: returned to the client as 422 with its message. */
class ManufacturingException extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}