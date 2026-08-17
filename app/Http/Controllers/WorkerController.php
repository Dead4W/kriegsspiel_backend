<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\WorkerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WorkerController extends Controller
{
    public function available(WorkerService $workerService): JsonResponse
    {
        return response()->json($workerService->capacity());
    }

    public function heartbeat(Request $request, WorkerService $workerService): JsonResponse
    {
        /** @var User $user */
        $user = auth()->user();
        if (!$user->is_bot) {
            return response()->json([
                'message' => 'forbidden',
            ], 403);
        }

        $data = $request->validate([
            'instance_id' => ['required', 'string', 'max:128'],
        ]);

        $worker = DB::transaction(function () use ($workerService, $data, $user) {
            return $workerService->heartbeat($data['instance_id'], $user);
        });

        $worker->load('room');

        return response()->json([
            'id' => $worker->id,
            'instance_id' => $worker->instance_id,
            'status' => $worker->status,
            'room' => $workerService->roomPayload($worker->room),
        ]);
    }

    public function release(Request $request, WorkerService $workerService): JsonResponse
    {
        /** @var User $user */
        $user = auth()->user();
        if (!$user->is_bot) {
            return response()->json([
                'message' => 'forbidden',
            ], 403);
        }

        $data = $request->validate([
            'instance_id' => ['required', 'string', 'max:128'],
        ]);

        $worker = DB::transaction(function () use ($workerService, $data) {
            return $workerService->releaseByInstance($data['instance_id']);
        });

        if (!$worker) {
            return response()->json([
                'message' => 'not_found',
            ], 404);
        }

        return response()->json([
            'id' => $worker->id,
            'instance_id' => $worker->instance_id,
            'status' => $worker->status,
            'room' => null,
        ]);
    }
}
