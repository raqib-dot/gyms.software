<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Reports\UserReportBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * User Reports (/admin/reports/users).
 *
 * Serves the React page shell with an embedded payload, a JSON endpoint the page
 * re-fetches on filter changes / auto-refresh, and a CSV export. The figures are
 * built by UserReportBuilder so every surface shows the same numbers.
 */
class AdminUserReportsController extends Controller
{
    public function __construct(private readonly UserReportBuilder $builder)
    {
    }

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.reports.users', [
            'userReportsPayload' => $this->payload($request),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->payload($request));
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $filters = $this->builder->normaliseFilters($request->query());
        $csv = $this->builder->toCsv($this->builder->build($filters, exportAll: true));
        $filename = sprintf('user-reports-%s-to-%s.csv', $filters['from'], $filters['to']);

        return Response::streamDownload(
            function () use ($csv): void {
                echo $csv;
            },
            $filename,
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        $filters = $this->builder->normaliseFilters($request->query());

        return array_merge($this->builder->build($filters), [
            'filterSummary' => $this->builder->describeFilters($filters),
            'urls' => [
                'data' => route('admin.reports.users.data'),
                'export' => route('admin.reports.users.export'),
                'reports' => route('admin.reports.index'),
                'users' => url('/admin/users'),
                'gyms' => url('/admin/gyms'),
            ],
        ]);
    }

    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }
}
