<?php

namespace App\Http\Controllers;

use App\Models\Dataset;
use App\Services\DatasetDatasheetGenerator;
use App\Services\DatasetSchemaService;
use Illuminate\Http\Response;

/**
 * schema.json and datasheet.md downloads (same access level as /export and
 * /verify — no auth required). schema.json's content is dataset-independent
 * (App\Services\DatasetSchemaService describes the field schema itself, not
 * one dataset's data) — the {dataset} route segment exists only so the
 * download link lives on that dataset's page, exactly like every other
 * per-dataset action.
 */
class DatasetDocumentationController extends Controller
{
    public function __construct(
        private readonly DatasetSchemaService $schema,
        private readonly DatasetDatasheetGenerator $datasheets,
    ) {
    }

    public function downloadSchema(Dataset $dataset): Response
    {
        return response(
            json_encode($this->schema->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            200,
            [
                'Content-Type' => 'application/json',
                'Content-Disposition' => 'attachment; filename="schema.json"',
            ]
        );
    }

    public function downloadDatasheet(Dataset $dataset): Response
    {
        return response(
            $this->datasheets->generate($dataset),
            200,
            [
                'Content-Type' => 'text/markdown; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="datasheet_dataset_'.$dataset->id.'.md"',
            ]
        );
    }
}
