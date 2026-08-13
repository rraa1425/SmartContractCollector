<?php

namespace App\Services\Analysis;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\NormalizedFinding;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only projections for the public Analysis Results page.
 *
 * Both the contract overview and normalized-findings tab use only the latest
 * execution for each (contract, tool) against the contract's current source
 * fingerprint. Historical retries remain available on the per-contract
 * report, but cannot duplicate or stale the main results page.
 */
class AnalysisResultsService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{contracts: LengthAwarePaginator, summary: array<string, int>, tools: Collection<int, AnalysisTool>}
     */
    public function contractOverview(array $filters): array
    {
        $tools = $this->overviewTools();
        $toolKeys = $tools->pluck('key')->all();
        $toolsTotal = $tools->count();
        $latestIds = $this->latestCurrentRunIds($toolKeys);
        $metrics = $this->contractMetrics(clone $latestIds);
        $findingMetrics = $this->findingMetrics(clone $latestIds);
        $history = $this->analysisHistory($toolKeys);

        $query = Contract::query()
            ->with('dataset:id,name')
            ->leftJoinSub(clone $metrics, 'analysis_metrics', function ($join) {
                $join->on('analysis_metrics.contract_id', '=', 'contracts.id');
            })
            ->leftJoinSub(clone $findingMetrics, 'finding_metrics', function ($join) {
                $join->on('finding_metrics.contract_id', '=', 'contracts.id');
            })
            ->leftJoinSub($history, 'analysis_history', function ($join) {
                $join->on('analysis_history.contract_id', '=', 'contracts.id');
            })
            ->select('contracts.*')
            ->selectRaw('COALESCE(analysis_metrics.tools_started, 0) AS analysis_tools_started')
            ->selectRaw('COALESCE(analysis_metrics.tools_completed, 0) AS analysis_tools_completed')
            ->selectRaw('COALESCE(analysis_metrics.tools_failed, 0) AS analysis_tools_failed')
            ->selectRaw('COALESCE(analysis_metrics.tools_active, 0) AS analysis_tools_active')
            ->selectRaw('COALESCE(analysis_metrics.tool_findings_count, 0) AS analysis_tool_findings_count')
            ->selectRaw('analysis_metrics.latest_completed_at AS analysis_latest_completed_at')
            ->selectRaw('COALESCE(finding_metrics.normalized_findings_count, 0) AS analysis_normalized_findings_count')
            ->selectRaw('finding_metrics.highest_severity_rank AS analysis_highest_severity_rank')
            ->selectRaw('CASE WHEN analysis_history.contract_id IS NULL THEN 0 ELSE 1 END AS analysis_has_history');

        $this->applyContractFilters($query, $filters, $toolKeys, $toolsTotal);

        $contracts = $query
            ->orderByDesc('analysis_latest_completed_at')
            ->orderByDesc('contracts.id')
            ->paginate(25, ['*'], 'contracts_page')
            ->withQueryString();

        $contractIds = $contracts->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $currentRows = $this->currentRowsForContracts($contractIds, $toolKeys, clone $latestIds);

        $contracts->setCollection($contracts->getCollection()->map(function (Contract $contract) use ($currentRows, $tools, $toolsTotal) {
            $rowsByTool = $currentRows->get($contract->id, collect())
                ->keyBy(fn (AnalysisContractRun $row) => $row->run->analysis_tool_id);

            $toolRows = $tools->map(function (AnalysisTool $tool) use ($rowsByTool) {
                $run = $rowsByTool->get($tool->id);

                return [
                    'tool' => $tool,
                    'status' => $run?->status ?? 'not_started',
                    'run_id' => $run?->analysis_run_id,
                ];
            })->values();

            return [
                'contract' => $contract,
                'tools' => $toolRows,
                'tools_total' => $toolsTotal,
                'tools_completed' => (int) $contract->analysis_tools_completed,
                'findings_count' => (int) $contract->analysis_tool_findings_count,
                'normalized_findings_count' => (int) $contract->analysis_normalized_findings_count,
                'highest_severity' => $this->severityFromRank($contract->analysis_highest_severity_rank),
                'latest_completed_at' => $contract->analysis_latest_completed_at,
                'status' => $this->contractStatus($contract, $toolsTotal),
            ];
        }));

        return [
            'contracts' => $contracts,
            'summary' => $this->overviewSummary(clone $metrics, $toolsTotal),
            'tools' => $tools,
        ];
    }

    /**
     * @return array<string, int>
     */
    public function summary(): array
    {
        $tools = $this->overviewTools();
        $metrics = $this->contractMetrics($this->latestCurrentRunIds($tools->pluck('key')->all()));

        return $this->overviewSummary($metrics, $tools->count());
    }

    /**
     * Current normalized findings only. Raw/historical evidence remains on
     * the contract report and raw-output download endpoints.
     *
     * @param  array<string, mixed>  $filters
     * @return EloquentBuilder<NormalizedFinding>
     */
    public function currentFindings(array $filters): EloquentBuilder
    {
        $latestIds = $this->latestCurrentRunIds();

        return NormalizedFinding::query()
            ->whereExists(function (Builder $query) use ($latestIds) {
                $query->selectRaw('1')
                    ->from('analysis_contract_runs as current_contract_runs')
                    ->whereIn('current_contract_runs.id', clone $latestIds)
                    ->where('current_contract_runs.status', AnalysisContractRun::STATUS_SUCCEEDED)
                    ->whereColumn('current_contract_runs.analysis_run_id', 'normalized_findings.analysis_run_id')
                    ->whereColumn('current_contract_runs.contract_id', 'normalized_findings.contract_id');
            })
            ->when($this->filled($filters, 'q'), function (EloquentBuilder $query) use ($filters) {
                $search = trim((string) $filters['q']);
                $query->whereHas('contract', function (EloquentBuilder $contract) use ($search) {
                    $contract->where(function (EloquentBuilder $nested) use ($search) {
                        $nested->where('contract_name', 'like', '%'.$search.'%')
                            ->orWhere('address', 'like', '%'.$search.'%');
                    });
                });
            })
            ->when($this->filled($filters, 'dataset_id'), fn (EloquentBuilder $query) => $query->whereHas(
                'contract',
                fn (EloquentBuilder $contract) => $contract->where('dataset_id', (int) $filters['dataset_id'])
            ))
            ->when($this->filled($filters, 'analysis_tool_id'), fn (EloquentBuilder $query) => $query->where('analysis_tool_id', (int) $filters['analysis_tool_id']))
            ->when($this->filled($filters, 'taxonomy'), fn (EloquentBuilder $query) => $query->where('taxonomy', (string) $filters['taxonomy']))
            ->when($this->filled($filters, 'category_code'), fn (EloquentBuilder $query) => $query->where('category_code', (string) $filters['category_code']))
            ->when($this->filled($filters, 'severity'), fn (EloquentBuilder $query) => $query->where('severity', (string) $filters['severity']))
            ->when($this->filled($filters, 'status'), fn (EloquentBuilder $query) => $query->where('status', (string) $filters['status']));
    }

    /**
     * @return Collection<int, AnalysisTool>
     */
    private function overviewTools(): Collection
    {
        return AnalysisTool::query()
            ->whereIn('key', ContractAnalysisStateResolver::OPERATIONAL_TOOL_KEYS)
            ->where(function (EloquentBuilder $query) {
                $query->where(function (EloquentBuilder $ready) {
                    $ready->where('is_enabled', true)
                        ->where('last_checked_status', AnalysisTool::STATUS_AVAILABLE);
                })->orWhereHas('runs');
            })
            ->orderBy('group_key')
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  list<string>|null  $toolKeys
     */
    private function latestCurrentRunIds(?array $toolKeys = null): Builder
    {
        return DB::table('analysis_contract_runs as latest_acr')
            ->join('analysis_runs as latest_ar', 'latest_ar.id', '=', 'latest_acr.analysis_run_id')
            ->join('analysis_tools as latest_at', 'latest_at.id', '=', 'latest_ar.analysis_tool_id')
            ->join('contracts as latest_contracts', 'latest_contracts.id', '=', 'latest_acr.contract_id')
            ->when($toolKeys !== null, fn (Builder $query) => $query->whereIn('latest_at.key', $toolKeys))
            ->where(function (Builder $source) {
                $source->whereNull('latest_acr.source_fingerprint')
                    ->orWhereColumn('latest_acr.source_fingerprint', 'latest_contracts.source_hash');
            })
            ->groupBy('latest_acr.contract_id', 'latest_ar.analysis_tool_id')
            ->selectRaw('MAX(latest_acr.id)');
    }

    private function contractMetrics(Builder $latestIds): Builder
    {
        return DB::table('analysis_contract_runs as metric_acr')
            ->whereIn('metric_acr.id', $latestIds)
            ->select('metric_acr.contract_id')
            ->selectRaw('COUNT(*) AS tools_started')
            ->selectRaw('SUM(CASE WHEN metric_acr.status = ? THEN 1 ELSE 0 END) AS tools_completed', [AnalysisContractRun::STATUS_SUCCEEDED])
            ->selectRaw('SUM(CASE WHEN metric_acr.status = ? THEN 1 ELSE 0 END) AS tools_failed', [AnalysisContractRun::STATUS_FAILED])
            ->selectRaw('SUM(CASE WHEN metric_acr.status IN (?, ?) THEN 1 ELSE 0 END) AS tools_active', [AnalysisContractRun::STATUS_PENDING, AnalysisContractRun::STATUS_RUNNING])
            ->selectRaw('SUM(CASE WHEN metric_acr.status = ? THEN metric_acr.findings_count ELSE 0 END) AS tool_findings_count', [AnalysisContractRun::STATUS_SUCCEEDED])
            ->selectRaw('MAX(metric_acr.completed_at) AS latest_completed_at')
            ->groupBy('metric_acr.contract_id');
    }

    private function findingMetrics(Builder $latestIds): Builder
    {
        return DB::table('normalized_findings as metric_findings')
            ->join('analysis_contract_runs as finding_acr', function ($join) {
                $join->on('finding_acr.analysis_run_id', '=', 'metric_findings.analysis_run_id')
                    ->on('finding_acr.contract_id', '=', 'metric_findings.contract_id');
            })
            ->whereIn('finding_acr.id', $latestIds)
            ->where('finding_acr.status', AnalysisContractRun::STATUS_SUCCEEDED)
            ->select('metric_findings.contract_id')
            ->selectRaw('COUNT(*) AS normalized_findings_count')
            ->selectRaw("MIN(CASE metric_findings.severity
                WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2
                WHEN 'low' THEN 3 WHEN 'informational' THEN 4 ELSE 5 END) AS highest_severity_rank")
            ->groupBy('metric_findings.contract_id');
    }

    /**
     * @param  list<string>  $toolKeys
     */
    private function analysisHistory(array $toolKeys): Builder
    {
        return DB::table('analysis_contract_runs as history_acr')
            ->join('analysis_runs as history_ar', 'history_ar.id', '=', 'history_acr.analysis_run_id')
            ->join('analysis_tools as history_at', 'history_at.id', '=', 'history_ar.analysis_tool_id')
            ->whereIn('history_at.key', $toolKeys)
            ->select('history_acr.contract_id')
            ->distinct();
    }

    /**
     * @param  EloquentBuilder<Contract>  $query
     * @param  array<string, mixed>  $filters
     * @param  list<string>  $toolKeys
     */
    private function applyContractFilters(EloquentBuilder $query, array $filters, array $toolKeys, int $toolsTotal): void
    {
        if ($this->filled($filters, 'q')) {
            $search = trim((string) $filters['q']);
            $query->where(function (EloquentBuilder $nested) use ($search) {
                $nested->where('contracts.contract_name', 'like', '%'.$search.'%')
                    ->orWhere('contracts.address', 'like', '%'.$search.'%');
            });
        }

        if ($this->filled($filters, 'dataset_id')) {
            $query->where('contracts.dataset_id', (int) $filters['dataset_id']);
        }

        if ($this->filled($filters, 'tool_key')) {
            $toolKey = (string) $filters['tool_key'];
            $latestIds = $this->latestCurrentRunIds($toolKeys);
            $query->whereExists(function (Builder $exists) use ($latestIds, $toolKey) {
                $exists->selectRaw('1')
                    ->from('analysis_contract_runs as filter_acr')
                    ->join('analysis_runs as filter_ar', 'filter_ar.id', '=', 'filter_acr.analysis_run_id')
                    ->join('analysis_tools as filter_at', 'filter_at.id', '=', 'filter_ar.analysis_tool_id')
                    ->whereIn('filter_acr.id', $latestIds)
                    ->whereColumn('filter_acr.contract_id', 'contracts.id')
                    ->where('filter_at.key', $toolKey);
            });
        }

        if ($this->filled($filters, 'severity')) {
            $query->where('finding_metrics.highest_severity_rank', $this->severityRank((string) $filters['severity']));
        }

        if (! $this->filled($filters, 'analysis_status')) {
            return;
        }

        $started = 'COALESCE(analysis_metrics.tools_started, 0)';
        $completed = 'COALESCE(analysis_metrics.tools_completed, 0)';
        $failed = 'COALESCE(analysis_metrics.tools_failed, 0)';
        $active = 'COALESCE(analysis_metrics.tools_active, 0)';
        $findings = 'COALESCE(analysis_metrics.tool_findings_count, 0)';

        match ((string) $filters['analysis_status']) {
            'not_started' => $query->whereRaw("{$started} = 0")->whereNull('analysis_history.contract_id'),
            'needs_reanalysis' => $query->whereRaw("{$started} = 0")->whereNotNull('analysis_history.contract_id'),
            'running' => $query->whereRaw("{$active} > 0"),
            'completed_with_findings' => $query->whereRaw("{$active} = 0 AND {$completed} >= ? AND {$findings} > 0", [$toolsTotal]),
            'completed_no_findings' => $query->whereRaw("{$active} = 0 AND {$completed} >= ? AND {$findings} = 0", [$toolsTotal]),
            'partially_completed' => $query->whereRaw("{$active} = 0 AND {$completed} > 0 AND {$completed} < ?", [$toolsTotal]),
            'failed' => $query->whereRaw("{$active} = 0 AND {$completed} = 0 AND {$failed} > 0"),
            default => null,
        };
    }

    /**
     * @param  list<int>  $contractIds
     * @param  list<string>  $toolKeys
     * @return Collection<int, Collection<int, AnalysisContractRun>>
     */
    private function currentRowsForContracts(array $contractIds, array $toolKeys, Builder $latestIds): Collection
    {
        if ($contractIds === [] || $toolKeys === []) {
            return collect();
        }

        return AnalysisContractRun::query()
            ->whereIn('id', $latestIds)
            ->whereIn('contract_id', $contractIds)
            ->with('run.tool')
            ->get()
            ->groupBy('contract_id');
    }

    /**
     * @return array<string, int>
     */
    private function overviewSummary(Builder $metrics, int $toolsTotal): array
    {
        $row = DB::table('contracts as summary_contracts')
            ->leftJoinSub($metrics, 'summary_metrics', function ($join) {
                $join->on('summary_metrics.contract_id', '=', 'summary_contracts.id');
            })
            ->selectRaw('COUNT(summary_contracts.id) AS contracts_total')
            ->selectRaw('SUM(CASE WHEN COALESCE(summary_metrics.tools_completed, 0) > 0 THEN 1 ELSE 0 END) AS contracts_analyzed')
            ->selectRaw('COALESCE(SUM(summary_metrics.tools_completed), 0) AS tool_results_completed')
            ->selectRaw('SUM(CASE WHEN COALESCE(summary_metrics.tool_findings_count, 0) > 0 THEN 1 ELSE 0 END) AS contracts_with_findings')
            ->selectRaw('SUM(CASE WHEN COALESCE(summary_metrics.tools_completed, 0) > 0 AND COALESCE(summary_metrics.tools_completed, 0) < ? THEN 1 ELSE 0 END) AS contracts_partially_completed', [$toolsTotal])
            ->selectRaw('SUM(CASE WHEN COALESCE(summary_metrics.tools_completed, 0) = 0 AND COALESCE(summary_metrics.tools_failed, 0) > 0 THEN 1 ELSE 0 END) AS contracts_failed')
            ->first();

        return [
            'contracts_total' => (int) ($row->contracts_total ?? 0),
            'contracts_analyzed' => (int) ($row->contracts_analyzed ?? 0),
            'tool_results_completed' => (int) ($row->tool_results_completed ?? 0),
            'contracts_with_findings' => (int) ($row->contracts_with_findings ?? 0),
            'contracts_partially_completed' => $toolsTotal > 0 ? (int) ($row->contracts_partially_completed ?? 0) : 0,
            'contracts_failed' => (int) ($row->contracts_failed ?? 0),
        ];
    }

    private function contractStatus(Contract $contract, int $toolsTotal): string
    {
        $started = (int) $contract->analysis_tools_started;
        $completed = (int) $contract->analysis_tools_completed;
        $failed = (int) $contract->analysis_tools_failed;
        $active = (int) $contract->analysis_tools_active;
        $findings = (int) $contract->analysis_tool_findings_count;

        return match (true) {
            $started === 0 && (bool) $contract->analysis_has_history => 'needs_reanalysis',
            $started === 0 => 'not_started',
            $active > 0 => 'running',
            $toolsTotal > 0 && $completed >= $toolsTotal && $findings > 0 => 'completed_with_findings',
            $toolsTotal > 0 && $completed >= $toolsTotal => 'completed_no_findings',
            $completed > 0 => 'partially_completed',
            $failed > 0 => 'failed',
            default => 'partially_completed',
        };
    }

    private function severityRank(string $severity): int
    {
        return match ($severity) {
            NormalizedFinding::SEVERITY_CRITICAL => 0,
            NormalizedFinding::SEVERITY_HIGH => 1,
            NormalizedFinding::SEVERITY_MEDIUM => 2,
            NormalizedFinding::SEVERITY_LOW => 3,
            NormalizedFinding::SEVERITY_INFORMATIONAL => 4,
            default => 5,
        };
    }

    private function severityFromRank(mixed $rank): ?string
    {
        if ($rank === null) {
            return null;
        }

        return match ((int) $rank) {
            0 => NormalizedFinding::SEVERITY_CRITICAL,
            1 => NormalizedFinding::SEVERITY_HIGH,
            2 => NormalizedFinding::SEVERITY_MEDIUM,
            3 => NormalizedFinding::SEVERITY_LOW,
            4 => NormalizedFinding::SEVERITY_INFORMATIONAL,
            default => NormalizedFinding::SEVERITY_UNKNOWN,
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filled(array $filters, string $key): bool
    {
        return array_key_exists($key, $filters) && $filters[$key] !== null && $filters[$key] !== '';
    }
}
