<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

trait BuildsPaginationWindow
{
    /**
     * The page links either side of the current page for the admin list
     * tables: up to two before and two after.
     *
     * The window is centred on the current page clamped to the last page. A
     * stale or hand-typed ?page= past the end used to open the window at that
     * page and close it at the last one, and getUrlRange counts down when the
     * start is higher than the end, so ?page=3000000 built millions of links
     * and ran the PHP worker out of memory.
     *
     * @return list<array{page: int, url: string, current: bool}>
     */
    private function paginationWindow(LengthAwarePaginator $paginator): array
    {
        $lastPage = max(1, (int) $paginator->lastPage());
        $currentPage = (int) $paginator->currentPage();
        $anchor = min(max(1, $currentPage), $lastPage);

        return collect($paginator->getUrlRange(max(1, $anchor - 2), min($lastPage, $anchor + 2)))
            ->map(fn (string $url, int $page): array => [
                'page' => $page,
                'url' => $url,
                'current' => $page === $currentPage,
            ])
            ->values()
            ->all();
    }
}
