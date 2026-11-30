<?php

return [
    'python' => env('SPAD_NATIVE_PYTHON', '/opt/spad-tools/venv/bin/python'),
    'model_dir' => env('SPAD_NATIVE_MODELS', '/opt/spad-tools/models'),
    'soffice' => env('SPAD_NATIVE_SOFFICE', '/usr/bin/soffice'),
    'dwg2dxf' => env('SPAD_NATIVE_DWG2DXF', '/usr/local/bin/dwg2dxf'),
];
