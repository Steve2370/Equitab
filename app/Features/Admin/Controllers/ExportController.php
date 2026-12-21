<?php

namespace App\Features\Admin\Controllers;

use App\Features\Admin\Services\ActivityLog;
use App\Features\Admin\Services\SpreadsheetExport;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Export Excel des données du tableau de bord, pour l'analyse hors ligne.
 */
class ExportController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('Admin/Export', [
            'periods' => collect(SpreadsheetExport::PERIODS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
        ]);
    }

    public function download(Request $request): BinaryFileResponse
    {
        $period = SpreadsheetExport::normalizePeriod($request->query('periode'));
        $identities = $request->query('identites') === '1';
        $export = new SpreadsheetExport($period, $identities);

        // Tout l'historique peut prendre un moment sur une grosse base.
        @set_time_limit(300);
        $path = tempnam(sys_get_temp_dir(), 'equitab-export-');
        $rows = $export->write($path);

        // Qui a sorti quoi : un fichier avec identités quitte la plateforme.
        ActivityLog::record('admin.export_excel', $request->user()?->id, [
            'periode' => $period,
            'identites' => $identities,
            'lignes' => array_sum($rows),
        ], $request);

        return response()->download($path, $export->filename(), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
        ])->deleteFileAfterSend();
    }
}
