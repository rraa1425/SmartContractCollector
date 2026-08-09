<?php

namespace Tests\Feature;

use App\Models\AnalysisTool;
use App\Models\TaxonomyMapping;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 4: App\Models\TaxonomyMapping — the only place a
 * tool's raw_category is translated into a canonical SWC/DASP code.
 */
class TaxonomyMappingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_mapping_can_be_created_for_a_tool(): void
    {
        $tool = $this->makeTool();

        $mapping = TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'reentrancy-eth', 'taxonomy' => 'swc',
            'category_code' => 'SWC-107', 'category_name' => 'Reentrancy', 'is_active' => true,
        ]);

        $this->assertSame($tool->id, $mapping->tool->id);
        $this->assertTrue($mapping->is_active);
    }

    public function test_the_same_tool_raw_category_and_taxonomy_cannot_be_mapped_twice(): void
    {
        $tool = $this->makeTool();

        TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'reentrancy-eth', 'taxonomy' => 'swc',
            'category_code' => 'SWC-107', 'category_name' => 'Reentrancy', 'is_active' => true,
        ]);

        $this->expectException(QueryException::class);
        TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'reentrancy-eth', 'taxonomy' => 'swc',
            'category_code' => 'SWC-999', 'category_name' => 'Different', 'is_active' => true,
        ]);
    }

    public function test_the_same_raw_category_can_map_to_both_taxonomies(): void
    {
        $tool = $this->makeTool();

        TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'reentrancy-eth', 'taxonomy' => 'swc',
            'category_code' => 'SWC-107', 'category_name' => 'Reentrancy', 'is_active' => true,
        ]);
        $second = TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'reentrancy-eth', 'taxonomy' => 'dasp',
            'category_code' => 'DASP-1', 'category_name' => 'Reentrancy', 'is_active' => true,
        ]);

        $this->assertNotNull($second->id);
        $this->assertSame(2, TaxonomyMapping::where('raw_category', 'reentrancy-eth')->count());
    }

    public function test_the_same_raw_category_can_be_mapped_differently_by_different_tools(): void
    {
        $toolA = $this->makeTool();
        $toolB = $this->makeTool();

        TaxonomyMapping::create([
            'analysis_tool_id' => $toolA->id, 'raw_category' => 'reentrancy', 'taxonomy' => 'swc',
            'category_code' => 'SWC-107', 'category_name' => 'Reentrancy', 'is_active' => true,
        ]);
        $mappingB = TaxonomyMapping::create([
            'analysis_tool_id' => $toolB->id, 'raw_category' => 'reentrancy', 'taxonomy' => 'swc',
            'category_code' => 'SWC-107', 'category_name' => 'Reentrancy', 'is_active' => true,
        ]);

        $this->assertNotNull($mappingB->id);
    }

    public function test_deleting_a_tool_cascades_to_its_mappings(): void
    {
        $tool = $this->makeTool();
        TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'x', 'taxonomy' => 'swc',
            'category_code' => 'SWC-1', 'category_name' => 'X', 'is_active' => true,
        ]);

        $tool->delete();

        $this->assertDatabaseCount('taxonomy_mappings', 0);
    }

    private function makeTool(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'taxonomy-mapping-test-'.uniqid(),
            'name' => 'Taxonomy Mapping Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/taxonomy-mapping-test-tool',
            'is_enabled' => true,
        ]);
    }
}
