<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\DatasetExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/**
 * The results page (`/`, route `results.index`). Backed entirely by real
 * database queries — search, filters, sorting, and pagination are all
 * applied to the query before it ever reaches the database, and the page
 * only ever loads the current page's rows into memory (never the full
 * `contracts` table). Filter option lists (dataset/category/network/
 * compiler_version/license/verification_status) are derived from the
 * distinct values actually present in the `contracts` table, not a
 * hand-written list, so a value that no longer exists in the data never
 * appears as a choice.
 */
class ResultsController extends Controller
{
    /**
     * Sort keys a request is allowed to select, mapped to the exact
     * [column, direction] pairs applied via orderBy(). This is the only
     * place a sort request can influence the query — the raw `sort` query
     * string value is never passed to orderBy() itself, so there is no way
     * for a request to sort by an arbitrary/unindexed column.
     *
     * @var array<string, list<array{0: string, 1: string}>>
     */
    private const SORT_OPTIONS = [
        'newest' => [['collected_at_utc', 'desc'], ['id', 'desc']],
        'oldest' => [['collected_at_utc', 'asc'], ['id', 'asc']],
        'name_asc' => [['contract_name', 'asc'], ['id', 'asc']],
        'name_desc' => [['contract_name', 'desc'], ['id', 'asc']],
        'category_asc' => [['category', 'asc'], ['id', 'asc']],
        'category_desc' => [['category', 'desc'], ['id', 'asc']],
        'collected_newest' => [['collected_at_utc', 'desc'], ['id', 'desc']],
        'collected_oldest' => [['collected_at_utc', 'asc'], ['id', 'asc']],
    ];

    private const DEFAULT_SORT = 'newest';

    /**
     * The only page sizes a request is allowed to select. Anything else
     * (missing, non-numeric, or not in this list) silently falls back to
     * the first value.
     *
     * @var list<int>
     */
    private const PER_PAGE_OPTIONS = [25, 50, 100];

    private const DEFAULT_PER_PAGE = 25;

    /**
     * Simple exact-match filters: request query key => contracts column.
     * Every one of these is validated against the real distinct values
     * before being applied (see filterOptions()), so an unrecognized value
     * simply matches nothing rather than ever reaching raw SQL unguarded.
     *
     * @var array<string, string>
     */
    private const EXACT_FILTERS = [
        'category' => 'category',
        'network' => 'network',
        'compiler_version' => 'compiler_version',
        'license' => 'license',
        'verification_status' => 'verification_status',
    ];

    public function index(Request $request): View
    {
        $totals = [
            'total_contracts' => (int) Dataset::sum('contracts_count'),
            'accepted_contracts' => (int) Dataset::sum('accepted_count'),
            'rejected_contracts' => (int) Dataset::sum('rejected_count'),
            'duplicate_contracts' => (int) Dataset::sum('duplicate_count'),
        ];

        $lastCollection = Dataset::query()->latest('created_at')->first();
        $lastVerification = Dataset::query()->whereNotNull('verification_status')->latest('updated_at')->first();
        $lastExport = DatasetExport::query()->latest('exported_at')->first();

        $filterOptions = $this->filterOptions();

        $search = trim((string) preg_replace('/\s+/', ' ', (string) $request->query('q', '')));
        $activeFilters = $this->activeFilters($request, $filterOptions);
        $sort = $this->resolveSort($request);
        $perPage = $this->resolvePerPage($request);

        $query = Contract::query();

        if ($search !== '') {
            $this->applySearch($query, $search);
        }

        foreach ($activeFilters as $column => $value) {
            $query->where($column, $value);
        }

        foreach (self::SORT_OPTIONS[$sort] as [$column, $direction]) {
            $query->orderBy($column, $direction);
        }

        /** @var LengthAwarePaginator $contracts */
        $contracts = $query->paginate($perPage)->withQueryString();

        $hasAnyContracts = Contract::query()->exists();

        return view('results.index', [
            'totals' => $totals,
            'lastCollection' => $lastCollection,
            'lastVerification' => $lastVerification,
            'lastExport' => $lastExport,
            'contracts' => $contracts,
            'hasAnyContracts' => $hasAnyContracts,
            'filterOptions' => $filterOptions,
            'sortOptions' => array_keys(self::SORT_OPTIONS),
            'perPageOptions' => self::PER_PAGE_OPTIONS,
            'search' => $search,
            'selectedSort' => $sort,
            'selectedPerPage' => $perPage,
            'selectedFilters' => [
                'dataset_id' => $request->query('dataset_id', ''),
                'category' => $request->query('category', ''),
                'network' => $request->query('network', ''),
                'compiler_version' => $request->query('compiler_version', ''),
                'license' => $request->query('license', ''),
                'verification_status' => $request->query('verification_status', ''),
            ],
        ]);
    }

    /**
     * Partial, case-insensitive, whitespace-tolerant search across the
     * contract's own name/address/creator/tx-hash columns plus its parent
     * dataset's name. Every value is bound as a parameter (never
     * interpolated into the SQL string), and the dataset-name branch uses
     * a single whereHas() subquery rather than loading datasets separately
     * — no N+1 here or anywhere else in this method.
     */
    private function applySearch(Builder $query, string $term): void
    {
        $like = '%'.mb_strtolower($term).'%';

        $query->where(function (Builder $q) use ($like) {
            $q->whereRaw('LOWER(contract_name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(address) LIKE ?', [$like])
                ->orWhereRaw('LOWER(creator_address) LIKE ?', [$like])
                ->orWhereRaw('LOWER(creation_tx_hash) LIKE ?', [$like])
                ->orWhereHas('dataset', function (Builder $d) use ($like) {
                    $d->whereRaw('LOWER(name) LIKE ?', [$like]);
                });
        });
    }

    /**
     * Resolve the exact-match filters actually present on the request,
     * dropping anything blank and anything whose value is not one of the
     * real distinct values currently in the table (so a stale/forged value
     * can never leak into the query, and can never produce a confusing
     * "filtered to a value nothing matches because it doesn't really
     * exist" result silently — it's simply ignored).
     *
     * @param  array<string, list<string>>  $filterOptions
     * @return array<string, string>
     */
    private function activeFilters(Request $request, array $filterOptions): array
    {
        $active = [];

        foreach (self::EXACT_FILTERS as $requestKey => $column) {
            $value = trim((string) $request->query($requestKey, ''));

            if ($value !== '' && in_array($value, $filterOptions[$requestKey], true)) {
                $active[$column] = $value;
            }
        }

        $datasetId = $request->query('dataset_id', '');

        if ($datasetId !== '' && ctype_digit((string) $datasetId) && in_array((int) $datasetId, $filterOptions['dataset_ids'], true)) {
            $active['dataset_id'] = (int) $datasetId;
        }

        return $active;
    }

    private function resolveSort(Request $request): string
    {
        $sort = (string) $request->query('sort', self::DEFAULT_SORT);

        return array_key_exists($sort, self::SORT_OPTIONS) ? $sort : self::DEFAULT_SORT;
    }

    private function resolvePerPage(Request $request): int
    {
        $perPage = $request->query('per_page');

        if (is_numeric($perPage) && in_array((int) $perPage, self::PER_PAGE_OPTIONS, true)) {
            return (int) $perPage;
        }

        return self::DEFAULT_PER_PAGE;
    }

    /**
     * Distinct, non-empty values actually present in the contracts table
     * right now (plus the list of datasets that actually have at least one
     * contract), used both to populate the filter dropdowns and to
     * validate incoming filter values in activeFilters(). Each is a single
     * light aggregate query — never the full contracts table.
     *
     * @return array{
     *     category: list<string>,
     *     network: list<string>,
     *     compiler_version: list<string>,
     *     license: list<string>,
     *     verification_status: list<string>,
     *     datasets: \Illuminate\Support\Collection<int, Dataset>,
     *     dataset_ids: list<int>,
     * }
     */
    private function filterOptions(): array
    {
        $distinct = function (string $column): array {
            return Contract::query()
                ->whereNotNull($column)
                ->where($column, '!=', '')
                ->distinct()
                ->orderBy($column)
                ->pluck($column)
                ->all();
        };

        $datasets = Dataset::query()
            ->whereHas('contracts')
            ->orderBy('name')
            ->get(['id', 'name']);

        return [
            'category' => $distinct('category'),
            'network' => $distinct('network'),
            'compiler_version' => $distinct('compiler_version'),
            'license' => $distinct('license'),
            'verification_status' => $distinct('verification_status'),
            'datasets' => $datasets,
            'dataset_ids' => $datasets->pluck('id')->all(),
        ];
    }
}
