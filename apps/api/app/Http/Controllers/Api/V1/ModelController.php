<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Services\AI\ModelCatalog;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/analysis/models — the merged model catalog the app's picker
 * renders: `auto` first, live Ollama vision models, the active hosted driver's curated models.
 */
class ModelController extends Controller
{
    public function __construct(private readonly ModelCatalog $catalog) {}

    public function index(): JsonResponse
    {
        return ApiResponse::item(['models' => $this->catalog->all()]);
    }
}
