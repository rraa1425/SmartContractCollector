<?php

namespace Tests;

use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\QueueWorkerCommandRunnerContract;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\Support\FakeQueueWorkerCommandRunner;

abstract class TestCase extends BaseTestCase
{
    /**
     * The layout composer in AppServiceProvider::boot() runs
     * QueueWorkerUiStatusService::snapshot() on every authenticated page
     * (it feeds the shared banner), so without this default binding every
     * feature test in the whole suite that renders an authenticated page
     * would fall through to the real QueueWorkerCommandRunner and attempt
     * to spawn a real "schtasks"/"supervisorctl" process on whatever
     * machine runs the suite. Binding a safe fake here — with no queued
     * result, so it resolves to a harmless "unknown" status — keeps that
     * guarantee project-wide. Individual tests (see QueueWorkerUiTest and
     * DashboardTest::fakeQueueWorkerStatus()) simply rebind the contract
     * to their own fake instance when they need a specific status.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(QueueWorkerCommandRunnerContract::class, new FakeQueueWorkerCommandRunner());

        // Same reasoning as above, for Phase 2 analysis tool execution —
        // no test should ever depend on Slither/Mythril/etc. actually
        // being installed on the machine running the suite.
        $this->app->instance(AnalysisCommandRunnerContract::class, new FakeAnalysisCommandRunner());
    }
}
