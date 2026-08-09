<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Covers the results page (`/`, route `results.index`) search, filters,
 * sorting, and pagination added to App\Http\Controllers\ResultsController.
 * Every dataset/contract here is a throwaway row created by this file's own
 * helpers against the in-memory SQLite database (see phpunit.xml:
 * DB_DATABASE=:memory:, reset per test via RefreshDatabase) — no test in
 * this file references, queries, or could possibly affect the real
 * Dataset #7 from the production database.
 */
class ContractResultsFilteringTest extends TestCase
{
    use RefreshDatabase;

    // ---------------------------------------------------------------
    // 1-3. Search
    // ---------------------------------------------------------------

    public function test_search_matches_by_contract_name(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'UniqueSwapRouter']);
        $this->createContract($dataset, ['contract_name' => 'SomethingElse']);

        $response = $this->get(route('results.index', ['q' => 'uniqueswap']));

        $response->assertOk();
        $response->assertSee('UniqueSwapRouter');
        $response->assertDontSee('SomethingElse');
    }

    public function test_search_matches_by_contract_address_case_insensitively(): void
    {
        $dataset = $this->createDataset();
        $needle = $this->createContract($dataset, ['address' => '0x'.str_repeat('a1', 20)]);
        $this->createContract($dataset, ['address' => '0x'.str_repeat('b2', 20)]);

        $response = $this->get(route('results.index', ['q' => strtoupper($needle->address)]));

        $response->assertOk();
        $response->assertSee($needle->address);
    }

    public function test_search_matches_by_dataset_name(): void
    {
        $target = $this->createDataset(['name' => 'Collector Run November']);
        $other = $this->createDataset(['name' => 'Collector Run December']);
        $wanted = $this->createContract($target, ['contract_name' => 'FromNovemberRun']);
        $this->createContract($other, ['contract_name' => 'FromDecemberRun']);

        $response = $this->get(route('results.index', ['q' => 'november']));

        $response->assertOk();
        $response->assertSee('FromNovemberRun');
        $response->assertDontSee('FromDecemberRun');
    }

    public function test_search_matches_by_creator_address_case_insensitively(): void
    {
        $dataset = $this->createDataset();
        $needle = $this->createContract($dataset, [
            'contract_name' => 'CreatedByTarget',
            'creator_address' => '0x'.str_repeat('c3', 20),
        ]);
        $this->createContract($dataset, [
            'contract_name' => 'CreatedByOther',
            'creator_address' => '0x'.str_repeat('d4', 20),
        ]);

        $response = $this->get(route('results.index', ['q' => strtoupper($needle->creator_address)]));

        $response->assertOk();
        $response->assertSee('CreatedByTarget');
        $response->assertDontSee('CreatedByOther');
    }

    public function test_search_matches_by_creation_tx_hash(): void
    {
        $dataset = $this->createDataset();
        $needle = $this->createContract($dataset, [
            'contract_name' => 'TxHashTarget',
            'creation_tx_hash' => '0x'.str_repeat('e5', 32),
        ]);
        $this->createContract($dataset, [
            'contract_name' => 'TxHashOther',
            'creation_tx_hash' => '0x'.str_repeat('f6', 32),
        ]);

        $response = $this->get(route('results.index', ['q' => $needle->creation_tx_hash]));

        $response->assertOk();
        $response->assertSee('TxHashTarget');
        $response->assertDontSee('TxHashOther');
    }

    // ---------------------------------------------------------------
    // 4-8. Filters
    // ---------------------------------------------------------------

    public function test_category_filter_returns_only_matching_contracts(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'TokenOne', 'category' => 'token']);
        $this->createContract($dataset, ['contract_name' => 'NftOne', 'category' => 'nft']);

        $response = $this->get(route('results.index', ['category' => 'token']));

        $response->assertOk();
        $response->assertSee('TokenOne');
        $response->assertDontSee('NftOne');
    }

    public function test_network_filter_returns_only_matching_contracts(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'MainnetOne', 'network' => 'Ethereum Mainnet']);
        $this->createContract($dataset, ['contract_name' => 'SepoliaOne', 'network' => 'Sepolia']);

        $response = $this->get(route('results.index', ['network' => 'Sepolia']));

        $response->assertOk();
        $response->assertSee('SepoliaOne');
        $response->assertDontSee('MainnetOne');
    }

    public function test_compiler_version_filter_returns_only_matching_contracts(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'Compiler820', 'compiler_version' => 'v0.8.20+commit.a1b79de6']);
        $this->createContract($dataset, ['contract_name' => 'Compiler719', 'compiler_version' => 'v0.7.19+commit.abc']);

        $response = $this->get(route('results.index', ['compiler_version' => 'v0.8.20+commit.a1b79de6']));

        $response->assertOk();
        $response->assertSee('Compiler820');
        $response->assertDontSee('Compiler719');
    }

    public function test_license_filter_returns_only_matching_contracts(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'MitLicensed', 'license' => 'MIT']);
        $this->createContract($dataset, ['contract_name' => 'GplLicensed', 'license' => 'GPL-3.0']);

        $response = $this->get(route('results.index', ['license' => 'MIT']));

        $response->assertOk();
        $response->assertSee('MitLicensed');
        $response->assertDontSee('GplLicensed');
    }

    public function test_verification_status_filter_returns_only_matching_contracts(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'ReadyOne', 'verification_status' => 'Ready']);
        $this->createContract($dataset, ['contract_name' => 'NeedsReviewOne', 'verification_status' => 'Needs Review']);

        $response = $this->get(route('results.index', ['verification_status' => 'Needs Review']));

        $response->assertOk();
        $response->assertSee('NeedsReviewOne');
        $response->assertDontSee('ReadyOne');
    }

    // ---------------------------------------------------------------
    // 9-11. Sorting
    // ---------------------------------------------------------------

    public function test_sort_by_newest_orders_by_collected_at_utc_descending(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'Older', 'collected_at_utc' => now()->subDays(2)]);
        $this->createContract($dataset, ['contract_name' => 'Newer', 'collected_at_utc' => now()]);

        $response = $this->get(route('results.index', ['sort' => 'newest']));

        $response->assertOk();
        $response->assertSeeInOrder(['Newer', 'Older']);
    }

    public function test_sort_by_oldest_orders_by_collected_at_utc_ascending(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'Older', 'collected_at_utc' => now()->subDays(2)]);
        $this->createContract($dataset, ['contract_name' => 'Newer', 'collected_at_utc' => now()]);

        $response = $this->get(route('results.index', ['sort' => 'oldest']));

        $response->assertOk();
        $response->assertSeeInOrder(['Older', 'Newer']);
    }

    public function test_sort_by_name_orders_alphabetically(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'Zebra']);
        $this->createContract($dataset, ['contract_name' => 'Apple']);

        $response = $this->get(route('results.index', ['sort' => 'name_asc']));

        $response->assertOk();
        $response->assertSeeInOrder(['Apple', 'Zebra']);
    }

    public function test_sort_by_name_descending_orders_alphabetically_reversed(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'Apple']);
        $this->createContract($dataset, ['contract_name' => 'Zebra']);

        $response = $this->get(route('results.index', ['sort' => 'name_desc']));

        $response->assertOk();
        $response->assertSeeInOrder(['Zebra', 'Apple']);
    }

    public function test_sort_by_category_orders_alphabetically(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'UtilityContract', 'category' => 'utility']);
        $this->createContract($dataset, ['contract_name' => 'DefiContract', 'category' => 'defi']);

        $response = $this->get(route('results.index', ['sort' => 'category_asc']));

        $response->assertOk();
        $response->assertSeeInOrder(['DefiContract', 'UtilityContract']);
    }

    public function test_sort_by_category_descending_orders_reversed(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'DefiContract', 'category' => 'defi']);
        $this->createContract($dataset, ['contract_name' => 'UtilityContract', 'category' => 'utility']);

        $response = $this->get(route('results.index', ['sort' => 'category_desc']));

        $response->assertOk();
        $response->assertSeeInOrder(['UtilityContract', 'DefiContract']);
    }

    // ---------------------------------------------------------------
    // 12-15. Pagination
    // ---------------------------------------------------------------

    public function test_pagination_shows_25_by_default(): void
    {
        $dataset = $this->createDataset();
        for ($i = 0; $i < 30; $i++) {
            $this->createContract($dataset);
        }

        $response = $this->get(route('results.index'));

        $response->assertOk();
        $this->assertCount(25, $response->viewData('contracts')->items());
        $this->assertSame(30, $response->viewData('contracts')->total());
    }

    public function test_selecting_50_per_page_works(): void
    {
        $dataset = $this->createDataset();
        for ($i = 0; $i < 30; $i++) {
            $this->createContract($dataset);
        }

        $response = $this->get(route('results.index', ['per_page' => 50]));

        $response->assertOk();
        $this->assertCount(30, $response->viewData('contracts')->items());
    }

    public function test_an_unsupported_per_page_value_falls_back_to_25(): void
    {
        $dataset = $this->createDataset();
        for ($i = 0; $i < 30; $i++) {
            $this->createContract($dataset);
        }

        $response = $this->get(route('results.index', ['per_page' => 999]));

        $response->assertOk();
        $this->assertCount(25, $response->viewData('contracts')->items());
    }

    public function test_query_string_is_preserved_on_the_second_page(): void
    {
        $dataset = $this->createDataset();
        for ($i = 0; $i < 30; $i++) {
            $this->createContract($dataset, ['category' => 'token']);
        }
        $this->createContract($dataset, ['category' => 'nft']);

        $response = $this->get(route('results.index', ['category' => 'token', 'page' => 2]));

        $response->assertOk();
        $response->assertSee('category=token');
        $this->assertCount(5, $response->viewData('contracts')->items());
    }

    // ---------------------------------------------------------------
    // 16. No N+1
    // ---------------------------------------------------------------

    public function test_there_is_no_n_plus_one_query_growth_as_result_count_increases(): void
    {
        $dataset = $this->createDataset();
        for ($i = 0; $i < 5; $i++) {
            $this->createContract($dataset);
        }

        DB::enableQueryLog();
        $this->get(route('results.index'));
        $queriesForFive = count(DB::getQueryLog());
        DB::flushQueryLog();

        for ($i = 0; $i < 20; $i++) {
            $this->createContract($dataset);
        }
        // The 20 inserts above are themselves logged (query logging is
        // still enabled) — flush them out so only the second request's
        // own queries are counted below.
        DB::flushQueryLog();

        $this->get(route('results.index'));
        $queriesForTwentyFive = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($queriesForFive, $queriesForTwentyFive);
    }

    // ---------------------------------------------------------------
    // 17. No blank values in filter dropdowns
    // ---------------------------------------------------------------

    public function test_filter_dropdowns_never_contain_blank_values(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['category' => 'token']);
        $this->createContract($dataset, ['category' => null]);
        $this->createContract($dataset, ['category' => '']);

        $response = $this->get(route('results.index'));
        $response->assertOk();

        preg_match('/<select id="results-category"[^>]*>(.*?)<\/select>/s', $response->getContent(), $matches);
        $this->assertNotEmpty($matches, 'category <select> not found in the response.');

        // Exactly one real option (token) plus exactly one blank-valued
        // option overall — the "All" placeholder itself, never a second
        // blank option produced by a null/empty category value in the data.
        $this->assertSame(1, substr_count($matches[1], '<option value="token"'));
        $this->assertSame(1, substr_count($matches[1], 'value=""'));
    }

    // ---------------------------------------------------------------
    // 18. View button
    // ---------------------------------------------------------------

    public function test_the_view_button_opens_the_contract_details_page(): void
    {
        $dataset = $this->createDataset();
        $contract = $this->createContract($dataset);

        $response = $this->get(route('results.index'));

        $response->assertOk();
        $response->assertSee(route('contracts.show', $contract), false);
    }

    // ---------------------------------------------------------------
    // Layout: filter/search section is a single compact card using a
    // dedicated grid class, no inline styles, and a single grouped
    // actions area for the Apply/Clear buttons (task A5).
    // ---------------------------------------------------------------

    public function test_filter_section_has_no_inline_styles(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();

        preg_match('/<div class="results-filter-card"[^>]*>.*?<\/form>/s', $response->getContent(), $matches);
        $this->assertNotEmpty($matches, 'results-filter-card section not found.');
        $this->assertStringNotContainsString('style=', $matches[0]);
    }

    public function test_filter_section_uses_a_dedicated_grid_class(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $response->assertSee('results-filter-row-primary', false);
        $response->assertSee('results-filter-row-secondary', false);
    }

    public function test_apply_and_clear_buttons_are_grouped_together(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();

        preg_match(
            '/<div class="results-filter-actions">.*?<\/div>/s',
            $response->getContent(),
            $matches
        );

        $this->assertNotEmpty($matches, 'results-filter-actions group not found.');
        $this->assertStringContainsString(__('app.results_apply_button'), $matches[0]);
        $this->assertStringContainsString(__('app.results_clear_button'), $matches[0]);
    }

    public function test_all_search_and_filter_fields_are_inside_one_form(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), '<form method="GET" action="'.route('results.index').'"'));
    }

    // ---------------------------------------------------------------
    // 19. Access matches the project's current permission model
    // (the results page carries no auth/admin middleware today — see
    // routes/web.php and docs/AUDIT_REPORT_2026-07-31.md section و.4 — so
    // guests and every role should all be able to view it equally; this
    // change does not add or remove any authorization).
    // ---------------------------------------------------------------

    public function test_member_viewer_and_guest_can_all_view_the_results_page(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);

        $this->actingAs($member)->get(route('results.index'))->assertOk();
        $this->actingAs($viewer)->get(route('results.index'))->assertOk();
        $this->get(route('results.index'))->assertOk();
    }

    // ---------------------------------------------------------------
    // 20. Real Dataset #7 is never touched
    // ---------------------------------------------------------------

    public function test_this_suite_never_references_the_real_dataset_seven(): void
    {
        // RefreshDatabase + :memory: SQLite (phpunit.xml: DB_DATABASE=
        // :memory:) means every test in this file starts from a completely
        // empty database — there is no way for any test above to observe
        // or affect the real Dataset #7. This test documents that
        // guarantee explicitly, the same commitment already made in
        // DatasetDeletionTest::test_dataset_ax_is_never_touched_by_this_test_suite().
        $this->assertDatabaseCount('datasets', 0);

        $dataset = $this->createDataset();

        $this->assertDatabaseCount('datasets', 1);
        $this->assertNotSame(7, $dataset->id);
    }

    // ---------------------------------------------------------------
    // Filter-card layout redesign: two logical rows, Sort/Per-page moved
    // to the results-card header, query string preserved (15 scenarios).
    // ---------------------------------------------------------------

    /**
     * 1) The filter card contains two logical rows.
     */
    public function test_filter_card_contains_two_logical_rows(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $panel = $this->extractFilterPanel($response->getContent());
        $this->assertStringContainsString('results-filter-row-primary', $panel);
        $this->assertStringContainsString('results-filter-row-secondary', $panel);
    }

    /**
     * 2) Search is in row 1.
     */
    public function test_search_field_is_in_row_one(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $row1 = $this->extractSegment($response->getContent(), 'results-filter-row-primary');
        $this->assertStringContainsString('id="results-search"', $row1);
    }

    /**
     * 3) Dataset/Category/Network are in row 1.
     */
    public function test_dataset_category_network_are_in_row_one(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $row1 = $this->extractSegment($response->getContent(), 'results-filter-row-primary');
        $this->assertStringContainsString('id="results-dataset"', $row1);
        $this->assertStringContainsString('id="results-category"', $row1);
        $this->assertStringContainsString('id="results-network"', $row1);
    }

    /**
     * 4) Compiler-version/License/Verification-status are in row 2.
     */
    public function test_compiler_license_verification_are_in_row_two(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $row2 = $this->extractSegment($response->getContent(), 'results-filter-row-secondary');
        $this->assertStringContainsString('id="results-compiler"', $row2);
        $this->assertStringContainsString('id="results-license"', $row2);
        $this->assertStringContainsString('id="results-verification"', $row2);
    }

    /**
     * 5) Sort is NOT inside the filter card body.
     */
    public function test_sort_is_not_inside_the_filter_card_body(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $panel = $this->extractFilterPanel($response->getContent());
        $this->assertStringNotContainsString('name="sort"', $panel);
    }

    /**
     * 6) Per-page is NOT inside the filter card body.
     */
    public function test_per_page_is_not_inside_the_filter_card_body(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $panel = $this->extractFilterPanel($response->getContent());
        $this->assertStringNotContainsString('name="per_page"', $panel);
    }

    /**
     * 7) Sort and Per-page ARE inside the results-card header.
     */
    public function test_sort_and_per_page_are_inside_the_results_card_header(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $header = $this->extractListHeader($response->getContent());
        $this->assertStringContainsString('data-results-sort', $header);
        $this->assertStringContainsString('data-results-per-page', $header);
        $this->assertStringContainsString('name="sort"', $header);
        $this->assertStringContainsString('name="per_page"', $header);
    }

    /**
     * 8) Changing Sort retains the rest of the query string (other filters
     * stay applied and their selected values remain reflected).
     */
    public function test_changing_sort_retains_the_rest_of_the_query_string(): void
    {
        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'TokenOnly', 'category' => 'token']);
        $this->createContract($dataset, ['contract_name' => 'NftOnly', 'category' => 'nft']);

        $response = $this->get(route('results.index', ['category' => 'token', 'sort' => 'name_asc']));

        $response->assertOk();
        $response->assertSee('TokenOnly');
        $response->assertDontSee('NftOnly');
        $response->assertSee('<option value="token" selected', false);
        $response->assertSee('<option value="name_asc" selected', false);
    }

    /**
     * 9) Changing Per-page retains the rest of the query string.
     */
    public function test_changing_per_page_retains_the_rest_of_the_query_string(): void
    {
        $dataset = $this->createDataset();
        for ($i = 0; $i < 10; $i++) {
            $this->createContract($dataset, ['category' => 'token']);
        }
        $this->createContract($dataset, ['category' => 'nft']);

        $response = $this->get(route('results.index', ['category' => 'token', 'per_page' => 50]));

        $response->assertOk();
        $this->assertCount(10, $response->viewData('contracts')->items());
        $response->assertSee('<option value="token" selected', false);
        $response->assertSee('<option value="50" selected', false);
    }

    /**
     * 10) Apply-filters still works as before (GET submit of the same
     * form, still returns the filtered set).
     */
    public function test_apply_filters_still_works_as_before(): void
    {
        $response = $this->get(route('results.index'));
        $response->assertOk();

        $panel = $this->extractFilterPanel($response->getContent());
        $this->assertStringContainsString('type="submit" class="btn-primary"', $panel);
        $this->assertStringContainsString(__('app.results_apply_button'), $panel);

        $dataset = $this->createDataset();
        $this->createContract($dataset, ['contract_name' => 'AppliedToken', 'category' => 'token']);
        $this->createContract($dataset, ['contract_name' => 'AppliedNft', 'category' => 'nft']);

        $applied = $this->get(route('results.index', ['category' => 'token']));
        $applied->assertOk();
        $applied->assertSee('AppliedToken');
        $applied->assertDontSee('AppliedNft');
    }

    /**
     * 11) Clear-filters still works as before (link back to the bare
     * results index, no query string).
     */
    public function test_clear_filters_still_works_as_before(): void
    {
        $response = $this->get(route('results.index', ['category' => 'token']));
        $response->assertOk();

        $panel = $this->extractFilterPanel($response->getContent());
        $this->assertStringContainsString('href="'.route('results.index').'" class="btn-secondary"', $panel);
        $this->assertStringContainsString(__('app.results_clear_button'), $panel);
    }

    /**
     * 12) Pagination retains the full query string (already guaranteed by
     * ResultsController's ->withQueryString(), re-confirmed here after the
     * layout change).
     */
    public function test_pagination_retains_filters_after_the_layout_change(): void
    {
        $dataset = $this->createDataset();
        for ($i = 0; $i < 30; $i++) {
            $this->createContract($dataset, ['category' => 'token']);
        }
        $this->createContract($dataset, ['category' => 'nft']);

        $response = $this->get(route('results.index', ['category' => 'token', 'sort' => 'name_asc']));

        $response->assertOk();
        $response->assertSee('category=token', false);
        $response->assertSee('sort=name_asc', false);
    }

    /**
     * 13) No new inline styles anywhere on the page.
     */
    public function test_no_inline_styles_anywhere_on_the_results_page(): void
    {
        $response = $this->get(route('results.index'));

        $response->assertOk();
        $this->assertStringNotContainsString('style="', $response->getContent());
    }

    /**
     * 14) The page renders correctly in both RTL (Arabic) and LTR
     * (English), with the new structure intact in both directions.
     */
    public function test_results_page_layout_works_in_rtl_and_ltr(): void
    {
        $ar = $this->withSession(['locale' => 'ar'])->get(route('results.index'));
        $ar->assertOk();
        $ar->assertSee('dir="rtl"', false);
        $ar->assertSee('data-results-filter-panel', false);
        $ar->assertSee('data-results-list-header', false);

        $en = $this->withSession(['locale' => 'en'])->get(route('results.index'));
        $en->assertOk();
        $en->assertSee('dir="ltr"', false);
        $en->assertSee('data-results-filter-panel', false);
        $en->assertSee('data-results-list-header', false);
    }

    // 15) All old filter-logic tests above (search/filters/sort/pagination/
    // N+1/dropdowns/view-button/access/dataset-seven) remain in this same
    // file, unmodified in intent, and must all still pass.

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function extractFilterPanel(string $html): string
    {
        preg_match('/<div class="results-filter-card"[^>]*data-results-filter-panel[^>]*>(.*?)<\/form>\s*<\/div>/s', $html, $matches);
        $this->assertNotEmpty($matches, 'data-results-filter-panel section not found.');

        return $matches[1];
    }

    private function extractListHeader(string $html): string
    {
        preg_match('/<div class="results-card-header"[^>]*data-results-list-header[^>]*>(.*?)<\/div>\s*<div class="table-scroll">/s', $html, $matches);
        $this->assertNotEmpty($matches, 'data-results-list-header section not found.');

        return $matches[1];
    }

    private function extractSegment(string $html, string $rowClass): string
    {
        preg_match('/<div class="results-filter-row '.preg_quote($rowClass, '/').'">(.*?)<\/div>\s*(?=<div class="results-filter-row|<\/form>)/s', $html, $matches);
        $this->assertNotEmpty($matches, $rowClass.' row not found.');

        return $matches[1];
    }


    private function createDataset(array $attributes = []): Dataset
    {
        return Dataset::create(array_merge([
            'name' => 'Results Test Dataset '.uniqid(),
            'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1,
        ], $attributes));
    }

    private function createContract(Dataset $dataset, array $attributes = []): Contract
    {
        $address = $attributes['address'] ?? ('0x'.substr(sha1(uniqid('', true)), 0, 40));

        return Contract::create(array_merge([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Contract '.uniqid(),
            'category' => 'token',
            'network' => 'Ethereum Mainnet',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'license' => 'MIT',
            'verification_status' => 'Ready',
            'collected_at_utc' => now(),
        ], $attributes));
    }
}
