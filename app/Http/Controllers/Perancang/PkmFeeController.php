<?php

declare(strict_types=1);

namespace App\Http\Controllers\Perancang;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Services\Perancang\PkmFeeSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class PkmFeeController extends Controller
{
    public function __construct(private readonly PkmFeeSchedule $fees) {}

    public function update(Request $request, Application $application): RedirectResponse
    {
        abort_unless($application->application_type_id === 'PKM', 404);
        abort_unless(
            $request->user()->canAccessApplication($application)
            && ($request->user()->canPerformPkm('perancang.pkm.review') || $request->user()->canPerformPkm('perancang.pkm.register')),
            403,
        );

        $input = $request->only(['plan_fee_amount', 'plan_fee_paid_at', 'basis']);

        if ($request->boolean('use_schedule_calculation')) {
            $calculated = $this->fees->calculatePlanFee([
                'basis' => $request->string('basis')->toString(),
                'units' => $request->integer('calc_units'),
                'floor_area_sqft' => (float) $request->input('calc_floor_area_sqft', 0),
                'subdivision_plots' => $request->integer('calc_plots'),
                'include_phasing' => $request->boolean('include_phasing'),
                'park_naming' => $request->string('park_naming', 'tiada')->toString(),
                'penalty_mode' => $request->string('penalty_mode', 'tiada')->toString(),
            ]);
            $input['plan_fee_amount'] = number_format($calculated['amount'], 2, '.', '');
        }

        $this->fees->recordPlanFee($request->user(), $application, $input);

        return back()->with('success', 'Penilaian fi pelan PKM direkodkan.')->withFragment('fi-pelan');
    }
}
