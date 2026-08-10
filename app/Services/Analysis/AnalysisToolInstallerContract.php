<?php

namespace App\Services\Analysis;

use App\Models\AnalysisTool;
use Closure;

/**
 * The one seam between D2's "one-click install" and actually installing a
 * tool. Implementations must build every command from fixed, trusted
 * definitions in code only — never from a request, the database, or any
 * other caller-supplied value (see App\Services\Analysis\
 * AnalysisToolInstaller's class docblock). Tests bind a fake here the same
 * way App\Services\Analysis\AnalysisCommandRunnerContract is faked, so no
 * test ever installs a real package.
 */
interface AnalysisToolInstallerContract
{
    /**
     * Whether this installer has a fixed install definition for $tool on
     * the current operating system. Never true for a tool this installer
     * does not have a trusted, hard-coded strategy for.
     */
    public function supports(AnalysisTool $tool): bool;

    /**
     * Performs the install. $onStageChange, if given, is called with one
     * of App\Models\AnalysisTool::INSTALL_STATUS_INSTALLING /
     * INSTALL_STATUS_VERIFYING as the install progresses, so a caller
     * (App\Jobs\Analysis\InstallAnalysisToolJob) can persist live stage
     * transitions without this class knowing anything about how/where
     * state is stored.
     */
    public function install(AnalysisTool $tool, ?Closure $onStageChange = null): AnalysisToolInstallOutcome;
}
