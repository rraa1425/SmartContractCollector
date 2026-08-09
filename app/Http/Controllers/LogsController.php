<?php

namespace App\Http\Controllers;

use App\Models\Dataset;
use App\Models\ImportSession;
use Illuminate\View\View;

class LogsController extends Controller
{
    /**
     * Every dataset ever created, newest first, paginated, plus every ZIP
     * import session ever created — shown in its own separate section (an
     * ImportSession is not a Dataset, and appears here even before any
     * batch has produced one — see docs/PROGRESS_LOG.md). The two are
     * deliberately never merged into one table.
     */
    public function index(): View
    {
        $datasets = Dataset::query()
            ->latest('created_at')
            ->paginate(15);

        $importSessions = ImportSession::query()
            ->latest('created_at')
            ->paginate(15, ['*'], 'import_sessions_page');

        return view('logs.index', ['datasets' => $datasets, 'importSessions' => $importSessions]);
    }
}
