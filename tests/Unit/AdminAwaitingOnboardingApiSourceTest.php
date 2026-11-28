<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class AdminAwaitingOnboardingApiSourceTest extends TestCase
{
    public function test_awaiting_onboarding_api_routes_and_controller_contract_exist(): void
    {
        $root = dirname(__DIR__, 2);
        $routes = file_get_contents($root . '/routes/web.php');
        $controller = file_get_contents($root . '/app/Http/Controllers/Admin/AdminGymController.php');

        $this->assertIsString($routes);
        $this->assertIsString($controller);

        foreach ([
            "Route::get('/gyms/awaiting-onboarding', [AdminGymController::class, 'apiAwaitingOnboarding'])",
            "Route::get('/gyms/awaiting-onboarding/export', [AdminGymController::class, 'apiExportAwaitingOnboarding'])",
            "Route::post('/gyms/onboarding/send-reminder', [AdminGymController::class, 'apiBulkSendOnboardingReminder'])",
            "Route::post('/gyms/onboarding/resend-domain-instructions', [AdminGymController::class, 'apiBulkResendDomainInstructions'])",
            "Route::post('/gyms/onboarding/review-billing', [AdminGymController::class, 'apiBulkReviewBilling'])",
            "Route::post('/gyms/{gym}/onboarding/send-reminder', [AdminGymController::class, 'apiSendOnboardingReminder'])",
            "Route::post('/gyms/{gym}/onboarding/mark-reviewed', [AdminGymController::class, 'apiMarkOnboardingReviewed'])",
            "Route::post('/gyms/{gym}/onboarding/go-live', [AdminGymController::class, 'apiGoLiveOnboarding'])",
        ] as $routeSnippet) {
            $this->assertStringContainsString($routeSnippet, $routes);
        }

        foreach ([
            'public function apiAwaitingOnboarding(Request $request): JsonResponse',
            'public function apiExportAwaitingOnboarding(Request $request): StreamedResponse',
            'public function apiBulkSendOnboardingReminder(Request $request): JsonResponse',
            'public function apiBulkResendDomainInstructions(Request $request): JsonResponse',
            'public function apiBulkReviewBilling(Request $request): JsonResponse',
            'public function apiSendOnboardingReminder(Request $request, Gym $gym): JsonResponse',
            'public function apiMarkOnboardingReviewed(Request $request, Gym $gym): JsonResponse',
            'public function apiGoLiveOnboarding(Request $request, Gym $gym): JsonResponse',
            "'stats' => [",
            "'checklist_health' =>",
            "'needs_attention' =>",
            "'common_blockers' =>",
        ] as $controllerSnippet) {
            $this->assertStringContainsString($controllerSnippet, $controller);
        }
    }
}
