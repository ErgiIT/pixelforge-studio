<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Reports\BuildAdminReport;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminReportRequest;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    public function __invoke(AdminReportRequest $request, BuildAdminReport $buildReport): Response
    {
        $report = $buildReport->execute($request->startDate(), $request->endDate());

        return Inertia::render('admin/Report', $report->toArray());
    }
}
