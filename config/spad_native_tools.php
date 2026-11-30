<?php

return [
    'python' => env('SPAD_NATIVE_PYTHON', '/opt/spad-tools/venv/bin/python'),
    'model_dir' => env('SPAD_NATIVE_MODELS', '/opt/spad-tools/models'),
    'soffice' => env('SPAD_NATIVE_SOFFICE', '/usr/bin/soffice'),
    'tesseract' => env('SPAD_NATIVE_TESSERACT', '/usr/bin/tesseract'),
    'tessdata' => env('SPAD_NATIVE_TESSDATA', '/opt/spad-tools/tessdata'),
    'ffmpeg' => env('SPAD_NATIVE_FFMPEG', '/usr/bin/ffmpeg'),
    'dwg2dxf' => env('SPAD_NATIVE_DWG2DXF', '/usr/local/bin/dwg2dxf'),
];
