<?php

namespace App\Http\Controllers;

use App\Http\Requests\ApplicantSyncRequest;
use App\Services\ApplicantWorkerSyncService;
use Illuminate\Http\JsonResponse;

class ApplicantSyncController extends Controller
{
    public function __invoke(ApplicantSyncRequest $request, ApplicantWorkerSyncService $sync): JsonResponse
    {
        return response()->json($sync->sync($request->applicants()));
    }
}
