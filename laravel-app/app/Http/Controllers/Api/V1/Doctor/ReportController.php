<?php

namespace App\Http\Controllers\Api\V1\Doctor;

use App\Currency\Currency;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Payment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    /**
     * Appointment breakdown by status and reason over the last N days.
     */
    public function summary(Request $request): JsonResponse
    {
        $days = max(1, min($request->integer('days', 30), 365));
        $from = now(user_timezone())->subDays($days - 1)->startOfDay()->utc();

        $base = Appointment::query()->where('scheduled_at', '>=', $from);

        $breakdown = fn (string $column) => (clone $base)
            ->selectRaw("{$column} as label, count(*) as total")
            ->groupBy($column)
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => ['label' => $row->label, 'total' => (int) $row->total]);

        $byStatus = $breakdown('status');

        return response()->json([
            'data' => [
                'days' => $days,
                // Every visit has exactly one status: no separate COUNT(*) needed
                'total' => $byStatus->sum('total'),
                'by_status' => $byStatus,
                'by_reason' => $breakdown('reason'),
                // Visit fees collected online over the period, in the base currency
                'revenue_cents' => (int) Payment::query()
                    ->where('status', PaymentStatus::Succeeded)
                    ->where('payable_type', 'appointment')
                    ->where('paid_at', '>=', $from)
                    ->sum('base_amount_cents'),
                'revenue_currency' => Currency::base()->code,
            ],
        ]);
    }
}
