<?php

namespace App\Http\Controllers\Concerns;

use App\Models\HostedApp;

/** Counts for the "Aplikasi Web" admin sidebar (hosted-apps.admin.layout). */
trait HostedAppSidebar
{
    private function withSidebar(array $data): array
    {
        $counts = fn (string $column) => HostedApp::query()
            ->selectRaw($column . ', COUNT(*) AS total')
            ->groupBy($column)
            ->orderBy($column, $column === 'year' ? 'desc' : 'asc')
            ->pluck('total', $column);

        return $data + [
            'sidebar' => [
                'total' => HostedApp::count(),
                'active' => HostedApp::where('is_active', true)->count(),
                'inactive' => HostedApp::where('is_active', false)->count(),
                'categories' => $counts('category'),
                'years' => $counts('year'),
            ],
        ];
    }
}
