<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class BaseApiController extends Controller
{
    /**
     * Get the authenticated user.
     */
    protected function getUser(Request $request): mixed
    {
        return $request->user();
    }

    /**
     * Authorize user role.
     */
    protected function authorizeRole(Request $request, array $roles): bool
    {
        $user = $this->getUser($request);

        return in_array($user->role, $roles);
    }

    /**
     * Verify that a model belongs to the user's gym.
     */
    protected function verifyGymOwnership(Request $request, Model $model): bool
    {
        $user = $this->getUser($request);

        return $model->gym_id === $user->gym_id;
    }

    /**
     * Return a standardized success response.
     */
    protected function successResponse($data = null, string $message = null, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }

    /**
     * Return a standardized error response.
     */
    protected function errorResponse(string $message, int $status = 400): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
        ], $status);
    }

    /**
     * Return a not found response for unauthorized access.
     */
    protected function notFoundResponse(string $resource = 'Resource'): JsonResponse
    {
        return $this->errorResponse("{$resource} not found.", 404);
    }

    /**
     * Return an unauthorized response.
     */
    protected function unauthorizedResponse(string $message = 'Unauthorized.'): JsonResponse
    {
        return $this->errorResponse($message, 403);
    }
}