<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Services\Analysis\ContractAnalysisStateResolver;
use App\Services\ContractFileService;
use App\Support\ContractMetadataFields;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The real contract-details page every "View" button across the app
 * (results table, verification report) links to — resolved by Contract id
 * via Route Model Binding, never by an address taken from user input.
 *
 * The Solidity/ABI/bytecode panels never read a file directly here: every
 * lookup goes through App\Services\ContractFileService, the single place
 * that validates a requested file actually belongs to this contract and
 * resolves safely inside its own on-disk folder.
 */
class ContractController extends Controller
{
    public function __construct(
        private readonly ContractFileService $files,
        private readonly ContractAnalysisStateResolver $analysisState,
    ) {
    }

    public function show(Contract $contract, Request $request): View
    {
        $contract->loadMissing('dataset');

        $sourceFiles = $contract->source_files ?? [];
        $selectedIndex = $this->resolveSelectedIndex($request, $sourceFiles);

        $selectedSource = $selectedIndex === null
            ? ['content' => null, 'error' => null]
            : $this->files->readSourceFile($contract, $selectedIndex);

        $verificationKey = match ($contract->verification_status) {
            'Ready' => 'ready',
            'Needs Review' => 'needs_review',
            default => 'report_missing',
        };

        $isActiveAdminForAnalysis = auth()->check() && auth()->user()->isActiveAdmin();

        return view('contracts.show', [
            'contract' => $contract,
            'dataset' => $contract->dataset,
            'sourceFiles' => $sourceFiles,
            'selectedIndex' => $selectedIndex,
            'selectedSource' => $selectedSource,
            'abi' => $this->files->readAbi($contract),
            'bytecode' => $this->files->bytecodePreview($contract),
            'verificationKey' => $verificationKey,
            'balanceEth' => $contract->balance_wei !== null ? ContractMetadataFields::weiToEth($contract->balance_wei) : null,
            'isActiveAdminForAnalysis' => $isActiveAdminForAnalysis,
            'analysisState' => $isActiveAdminForAnalysis ? $this->analysisState->resolveOne($contract) : null,
        ]);
    }

    public function downloadSource(Contract $contract, int $index): BinaryFileResponse
    {
        $path = $this->files->resolveSourceFile($contract, $index);

        abort_if($path === null, 404);

        return response()->download($path, basename($path));
    }

    public function downloadAbi(Contract $contract): BinaryFileResponse
    {
        $path = $this->files->resolveAbiFile($contract);

        abort_if($path === null, 404);

        return response()->download($path, 'abi.json');
    }

    public function downloadBytecode(Contract $contract): BinaryFileResponse
    {
        $path = $this->files->resolveBytecodeFile($contract);

        abort_if($path === null, 404);

        return response()->download($path, 'bytecode.hex');
    }

    /**
     * Which source file (if any) to show inline: the ?file= query index
     * when it points at a real entry in this contract's own source_files
     * list, otherwise the first file, otherwise none (no files at all).
     *
     * @param  array<int, string>  $sourceFiles
     */
    private function resolveSelectedIndex(Request $request, array $sourceFiles): ?int
    {
        if (empty($sourceFiles)) {
            return null;
        }

        $requested = $request->query('file');

        if (is_string($requested) && ctype_digit($requested) && array_key_exists((int) $requested, $sourceFiles)) {
            return (int) $requested;
        }

        return 0;
    }
}
