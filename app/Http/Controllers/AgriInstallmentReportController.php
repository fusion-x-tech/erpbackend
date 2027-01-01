<?php

namespace App\Http\Controllers;

use App\Services\AgriInstallmentReportService;
use App\Support\AgriPayment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AgriInstallmentReportController extends Controller
{
    public function index(Request $request, AgriInstallmentReportService $reports)
    {
        $filters = $request->validate([
            'side' => ['nullable', Rule::in(AgriInstallmentReportService::SIDES)],
            'status' => ['nullable', Rule::in(AgriInstallmentReportService::STATUSES)],
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d' . ($request->filled('from') ? '|after_or_equal:from' : ''),
            'aging' => ['nullable', Rule::in(array_keys(AgriInstallmentReportService::AGING))],
            'method' => ['nullable', Rule::in(AgriPayment::METHODS)],
            'type' => ['nullable', Rule::in(['crops', 'services'])],
            'location_id' => 'nullable|integer',
            'search' => 'nullable|string|max:100',
            'sort' => ['nullable', Rule::in(['date', 'amount'])],
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:500',
        ]);

        return response()->json(['data' => $reports->report($filters)]);
    }
}