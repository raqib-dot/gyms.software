<?php

namespace App\Http\Controllers;

use App\Models\Gym;
use App\Services\LocaleResolver;
use App\Support\TenantHostContext;
use App\Support\Website\WebsiteFullPageOverrideRenderer;
use App\Support\Website\WebsiteTemplateRegistry;
use App\Support\Website\WebsiteViewModelBuilder;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TenantWebsiteController extends Controller
{
    public function root(Request $request): View|Response|RedirectResponse
    {
        $hostContext = app(TenantHostContext::class);

        if ($hostContext->isMasterHost()) {
            $localizedRouteLocale = app(LocaleResolver::class)->normalizeToSupported(
                $request->route('locale')
            );

            if ($localizedRouteLocale === null) {
                return redirect()->route('home.localized', [
                    'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
                ]);
            }

            return view('welcome');
        }

        if ($hostContext->isUnknownHost() || ! $hostContext->gym instanceof Gym) {
            abort(404);
        }

        $gym = $hostContext->gym;
        if ($this->websiteIsPublished($gym)) {
            return $this->renderTemplatePage($gym, 'home');
        }

        return view('tenant.holding', [
            'gym' => $gym,
            'brandingInitials' => $this->brandingInitials($gym->name),
        ]);
    }

    public function classes(): View|Response
    {
        return $this->renderPublishedPage('classes');
    }

    public function facilities(): View|Response
    {
        return $this->renderPublishedPage('facilities');
    }

    public function memberships(): View|Response
    {
        return $this->renderPublishedPage('memberships');
    }

    public function contact(Request $request): View|Response|RedirectResponse
    {
        $hostContext = app(TenantHostContext::class);

        if ($hostContext->isMasterHost()) {
            $localizedRouteLocale = app(LocaleResolver::class)->normalizeToSupported(
                $request->route('locale')
            );

            if ($localizedRouteLocale === null) {
                return redirect()->route('contact.localized', [
                    'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
                ]);
            }

            return app(ContactController::class)->show($request);
        }

        return $this->renderPublishedPage('contact');
    }

    private function renderPublishedPage(string $page): View|Response
    {
        $hostContext = app(TenantHostContext::class);

        if ($hostContext->isUnknownHost() || ! $hostContext->gym instanceof Gym) {
            abort(404);
        }

        $gym = $hostContext->gym;

        if (! $this->websiteIsPublished($gym)) {
            abort(404);
        }

        return $this->renderTemplatePage($gym, $page);
    }

    private function renderTemplatePage(Gym $gym, string $page): Response
    {
        $registry = app(WebsiteTemplateRegistry::class);
        $template = $registry->resolve((string) data_get($gym->settings, 'website.template_key'));
        $website = app(WebsiteViewModelBuilder::class)->build($gym, $template);

        if ($page !== 'home' && ! (bool) data_get($website, "pages.{$page}.visible", false)) {
            abort(404);
        }

        $overrideResponse = app(WebsiteFullPageOverrideRenderer::class)->responseFor($gym, $page);

        if ($overrideResponse instanceof Response) {
            return $overrideResponse;
        }

        return response()->view((string) data_get($template, "views.{$page}", 'tenant.templates.home'), [
            'gym' => $gym,
            'template' => $template,
            'website' => $website,
            'currentPage' => $page,
        ]);
    }

    private function websiteIsPublished(Gym $gym): bool
    {
        return $gym->hasFeature('website')
            && strtolower((string) data_get($gym->settings, 'website.status', 'draft')) === 'published';
    }

    private function brandingInitials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = collect($parts)
            ->filter()
            ->take(2)
            ->map(fn (string $part) => strtoupper(substr($part, 0, 1)))
            ->implode('');

        return $initials !== '' ? $initials : 'GS';
    }
}
