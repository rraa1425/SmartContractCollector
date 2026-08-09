<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\DatasetNotDeletableException;
use App\Http\Controllers\Controller;
use App\Models\Dataset;
use App\Services\DatasetDeletionService;
use Illuminate\Http\RedirectResponse;

class DatasetsController extends Controller
{
    public function __construct(private readonly DatasetDeletionService $deletions)
    {
    }

    /**
     * Permanently (hard) delete a dataset and everything that belongs to
     * it — its contracts and its on-disk output folder. Admin-only (the
     * `admin` middleware group already enforces auth + active + admin —
     * see routes/web.php and App\Http\Middleware\EnsureUserIsAdmin), and
     * completely separate from CollectorController::destroy(), which only
     * ever removes a draft and is not restricted to admins. Always
     * redirects back to /logs, whether it succeeded or was refused.
     */
    public function destroy(Dataset $dataset): RedirectResponse
    {
        try {
            $this->deletions->delete($dataset);
        } catch (DatasetNotDeletableException $exception) {
            return redirect()->route('logs.index')
                ->withErrors(['delete' => $exception->getMessage()]);
        }

        return redirect()->route('logs.index')->with('status', 'dataset-deleted');
    }
}
