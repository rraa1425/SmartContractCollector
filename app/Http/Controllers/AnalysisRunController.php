<?php

namespace App\Http\Controllers;

use App\Models\AnalysisContractRun;
use Illuminate\Http\Response;

/**
 * Downloading one contract-run's raw tool output — same access level as
 * /export and /verify (no auth required). This is the tool's own JSON
 * output only (env whitelist is always empty — see
 * App\Services\Analysis\AnalysisCommandRunner — so nothing here can ever
 * contain this application's secrets), never the command that produced it.
 */
class AnalysisRunController extends Controller
{
    public function downloadRawOutput(AnalysisContractRun $contractRun): Response
    {
        abort_if($contractRun->raw_output_path === null, 404);

        $path = storage_path('app/'.$contractRun->raw_output_path);

        abort_if(! is_file($path), 404);

        return response(
            (string) file_get_contents($path),
            200,
            [
                'Content-Type' => 'application/json',
                'Content-Disposition' => 'attachment; filename="analysis_contract_run_'.$contractRun->id.'_raw.json"',
            ]
        );
    }
}
