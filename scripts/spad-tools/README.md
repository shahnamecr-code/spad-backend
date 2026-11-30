# Local SPAD file processing

The authenticated endpoint `POST /api/spad-tools/native/{tool}` accepts multipart field `file`. It returns a private binary response and uses neither a provider account nor a provider API key.

| Tool ID | Operation | Runtime |
| --- | --- | --- |
| 292 | Reconstruct a small selected rectangle from surrounding pixels | OpenCV Telea |
| 293 | Recolor a selected rectangle preserving light and shade | Pillow |
| 296 | Photo contrast and sharpness enhancement | Pillow |
| 300 | Five-second camera zoom from a still photo | FFmpeg with libx264 |
| 329 | PDF text layer to DOCX | pdf2docx and PyMuPDF |
| 330, 331 | DOCX or XLSX to PDF | LibreOffice headless |
| 333 | Printed Persian and English OCR | Tesseract 5 with fas and eng models |
| 348 | HEIC to JPEG | Pillow and pillow-heif |
| 349 | PNG or JPEG to transparent PNG | U²-Net small weights and ONNX Runtime CPU |
| 361, 366 | DWG model space to PDF | LibreDWG, ezdxf and Matplotlib |
| 368 | DWG to DXF | LibreDWG |

## Install on the SPAD processing host

Use Linux with Python 3.12, libseccomp, GNU timeout, LibreOffice Writer and Calc, suitable document fonts LibreDWG `dwg2dxf`, Tesseract 5 with Persian and English language data, and FFmpeg with libx264. Provision the dependencies and weights during installation. The request path uses local files only.

```sh
python3.12 -m venv /opt/spad-tools/venv
/opt/spad-tools/venv/bin/pip install -r scripts/spad-tools/requirements.txt
install -d /opt/spad-tools/models
curl -fL https://github.com/danielgatis/rembg/releases/download/v0.0.0/u2netp.onnx -o /opt/spad-tools/models/u2netp.onnx
printf '%s  %s\n' 309c8469258dda742793dce0ebea8e6dd393174f89934733ecc8b14c76f4ddd8 /opt/spad-tools/models/u2netp.onnx | sha256sum -c -
```

Use the following Laravel environment settings when runtime files are installed at different paths. Rebuild the Laravel configuration cache after changing them.

```dotenv
SPAD_NATIVE_PYTHON=/opt/spad-tools/venv/bin/python
SPAD_NATIVE_MODELS=/opt/spad-tools/models
SPAD_NATIVE_SOFFICE=/usr/bin/soffice
SPAD_NATIVE_DWG2DXF=/usr/local/bin/dwg2dxf
SPAD_NATIVE_TESSERACT=/usr/bin/tesseract
SPAD_NATIVE_TESSDATA=/opt/spad-tools/tessdata
SPAD_NATIVE_FFMPEG=/usr/bin/ffmpeg
```

Place `fas.traineddata` and `eng.traineddata` in the configured Tesseract data directory. On Debian-family hosts the `tesseract-ocr-fas` and `tesseract-ocr-eng` packages provide these files.

Use a dedicated restricted application runtime with read-only runtime and model files and no access to other host users' data. Enforce a memory limit for the execution container or service to cover LibreOffice, which reserves large virtual memory mappings. The worker denies network sockets, runs with a minimal environment, uses a fresh private temporary directory and deletes input and output after the response is prepared. Configure the backend worker and reverse proxy for requests lasting up to 55 seconds. Use a shared Laravel cache with atomic locks if several HTTP instances share the same execution host.

The upload limit is 6 MiB and the output limit is 24 MiB. PDF to DOCX supports up to 40 pages of selectable text and has no OCR. LibreOffice rendering depends on installed fonts. DWG rendering is limited to the model space and supported CAD entities. PDF output does not reproduce paper-space sheets or plot settings.

## Verify with real files

Set `SPAD_NATIVE_INTEGRATION=1` and set `SPAD_NATIVE_TEST_FIXTURES` to a directory containing `source.pdf`, `source.docx`, `source.xlsx`, `source.heic`, `source.png`, `source.dwg`, and `ocr.png` (DWG 2013 is an example). Use a PDF with selectable text and a DWG with model-space geometry. The OCR fixture should contain the words «ساختمان» and “SPAD LOCAL OCR” in clear printed type.

```sh
vendor/bin/phpunit --filter SpadToolsNativeTest
```
