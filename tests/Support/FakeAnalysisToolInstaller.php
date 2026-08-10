<?php

namespace Tests\Support;

use App\Models\AnalysisTool;
use App\Services\Analysis\AnalysisToolInstallerContract;
use App\Services\Analysis\AnalysisToolInstallOutcome;
use Closure;

/**
 * Test double for App\Services\Analysis\AnalysisToolInstallerContract —
 * lets App\Jobs\Analysis\InstallAnalysisToolJobTest exercise the job's own
 * orchestration (locking, short-circuiting, state transitions) without
 * depending on AnalysisToolInstaller's Python-detection detail. Most
 * other tests use the real AnalysisToolInstaller wired to
 * FakeAnalysisCommandRunner instead — this fake exists only where a test
 * wants Job-level isolation.
 */
class FakeAnalysisToolInstaller implements AnalysisToolInstallerContract
{
    /** @var list<int> */
    public array $installCalls = [];

    public bool $supportsResult = true;

    private ?AnalysisToolInstallOutcome $outcome = null;

    /** @var list<string> */
    public array $stagesReported = [];

    public function returning(AnalysisToolInstallOutcome $outcome): static
    {
        $this->outcome = $outcome;

        return $this;
    }

    public function supports(AnalysisTool $tool): bool
    {
        return $this->supportsResult;
    }

    public function install(AnalysisTool $tool, ?Closure $onStageChange = null): AnalysisToolInstallOutcome
    {
        $this->installCalls[] = $tool->id;

        if ($onStageChange !== null) {
            $onStageChange(AnalysisTool::INSTALL_STATUS_INSTALLING);
            $this->stagesReported[] = AnalysisTool::INSTALL_STATUS_INSTALLING;
            $onStageChange(AnalysisTool::INSTALL_STATUS_VERIFYING);
            $this->stagesReported[] = AnalysisTool::INSTALL_STATUS_VERIFYING;
        }

        return $this->outcome ?? AnalysisToolInstallOutcome::success('1.0.0', '/fake/path/to/tool');
    }
}
