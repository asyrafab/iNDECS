<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kejuruteraan;

use App\Http\Controllers\Controller;
use App\Services\Kejuruteraan\LjupDecisionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** KEJ-001: approver decisions and owner/lot corrections on an LJUP record. */
final class LjupDecisionController extends Controller
{
    public function __construct(private readonly LjupDecisionService $decisions) {}

    public function confirm(Request $request, string $application): RedirectResponse
    {
        $this->decisions->confirm($request->user(), $application, (string) $request->input('recommendation_id'),
            (int) $request->input('expected_revision'), $request->filled('note') ? (string) $request->input('note') : null);

        return $this->back($application, 'Keputusan disahkan. Surat belum dikeluarkan.');
    }

    public function return(Request $request, string $application): RedirectResponse
    {
        $this->decisions->return($request->user(), $application, (string) $request->input('recommendation_id'),
            (int) $request->input('expected_revision'), (string) $request->input('note', ''));

        return $this->back($application, 'Syor dikembalikan kepada pegawai.');
    }

    public function particulars(Request $request, string $application): RedirectResponse
    {
        $this->decisions->correctParticulars($request->user(), $application, (string) $request->input('owner_name', ''),
            is_array($request->input('lots')) ? $request->input('lots') : []);

        return $this->back($application, 'Butiran pemilik dan lot dikemas kini.');
    }

    private function back(string $application, string $status): RedirectResponse
    {
        return redirect()->to(route('kejuruteraan.show', $application).'#keputusan-surat')->with('status', $status);
    }
}
