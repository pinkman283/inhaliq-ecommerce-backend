<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminDocumentSearchRequest;
use App\Services\GlobalDocumentSearchService;
use Illuminate\Http\JsonResponse;

class AdminDocumentSearchController extends Controller
{
    public function index(
        AdminDocumentSearchRequest $request,
        GlobalDocumentSearchService $searchService
    ): JsonResponse {
        $result = $searchService->search($request->user(), $request->validated());

        return response()->json($result);
    }
}
