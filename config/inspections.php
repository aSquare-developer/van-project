<?php

return [
    'vision' => ['endpoint' => env('VISION_ENDPOINT'), 'token' => env('VISION_TOKEN')],
    'roboflow' => [
        'api_key' => env('ROBOFLOW_API_KEY'),
        'workflow_route' => env('ROBOFLOW_WORKFLOW_ROUTE', 'infer'),
        'automatic_decisions' => env('ROBOFLOW_AUTOMATIC_DECISIONS', false),
    ],
    /*
     * Pre-check ("gate") per kind of check. A gate runs before the main model and rejects photos that do not show
     * the subject at all. A gate applies to an attempt when its check_key or model id is listed in applies_to.
     */
    'gates' => [
        'shelf' => [
            'enabled' => env('SHELF_GATE_ENABLED', false),
            'applies_to' => array_values(array_filter(array_map('trim', explode(',', (string) env('SHELF_GATE_APPLIES_TO', 'lisettes-workspace/silicone-shelf-status-2-resnet18-t1,silicone_holder'))))),
            'model_id' => env('SHELF_GATE_MODEL_ID'),
            'accept_class' => env('SHELF_GATE_ACCEPT_CLASS', 'shelf'),
            'min_confidence' => (float) env('SHELF_GATE_MIN_CONFIDENCE', 0.85),
            'workspace' => env('SHELF_GATE_WORKSPACE'),
            'workflow_id' => env('SHELF_GATE_WORKFLOW_ID'),
            'input_name' => env('SHELF_GATE_INPUT_NAME', 'image'),
            'output_name' => env('SHELF_GATE_OUTPUT_NAME', 'predictions'),
        ],
    ],
    'photo_retention_days' => 90,
    'orphan_reference_days' => 7,
    'checks' => [
        'silicone_holder' => [
            'name' => 'Silicone cartridge holder',
            'expected_class' => 'holder_stocked',
            'absent_class' => 'holder_empty',
            'model_version' => env('VISION_SILICONE_MODEL_VERSION'),
            'confidence_threshold' => 0.8,
        ],
    ],
];
