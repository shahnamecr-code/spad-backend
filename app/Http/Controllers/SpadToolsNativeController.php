<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

class SpadToolsNativeController extends Controller
{
    private const TOOLS = [
        292 => ['inpaint', null, 'png'],
        293 => ['recolor', null, 'png'],
        296 => ['enhance', null, 'png'],
        300 => ['photo-video', null, 'mp4'],
        329 => ['pdf-docx', 'pdf', 'docx'],
        330 => ['office-pdf', 'docx', 'pdf'],
        331 => ['office-pdf', 'xlsx', 'pdf'],
        333 => ['ocr', null, 'txt'],
        348 => ['heic-jpg', 'heic', 'jpg'],
        349 => ['background', null, 'png'],
        361 => ['dwg', 'dwg', 'pdf'],
        366 => ['dwg', 'dwg', 'pdf'],
        368 => ['dwg', 'dwg', 'dxf'],
    ];

    private const MIME_TYPES = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain; charset=UTF-8',
        'mp4' => 'video/mp4',
        'dxf' => 'application/dxf',
    ];

    public function run(Request $request, int $tool)
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($user->currentAccessToken()->name ?? null) !== 'partner-token', 403);
        abort_unless(isset(self::TOOLS[$tool]), 404);

        [$operation, $input, $output] = self::TOOLS[$tool];
        $rules = ['file' => 'required|file|max:6144'];
        if ($tool === 333) $rules['language'] = 'nullable|in:fas,eng,fas+eng';
        if ($tool === 300) $rules['motion'] = 'required|in:zoom-in,zoom-out';
        if ($tool === 292 || $tool === 293) {
            $rules += [
                'x' => 'required|integer|min:0',
                'y' => 'required|integer|min:0',
                'width' => 'required|integer|min:2',
                'height' => 'required|integer|min:2',
            ];
        }
        if ($tool === 293) $rules['color'] = 'required|regex:/^#[0-9a-fA-F]{6}$/D';
        $data = $request->validate($rules);
        $file = $data['file'];
        $bytes = file_get_contents($file->getRealPath());
        abort_unless(is_string($bytes), 422);
        if ($input === null) {
            $image = @getimagesizefromstring($bytes);
            abort_unless($image && $image[0] * $image[1] <= 12000000 && in_array($image[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true), 422);
            $input = $image[2] === IMAGETYPE_PNG ? 'png' : 'jpg';
        } else {
            abort_unless(strtolower($file->getClientOriginalExtension()) === $input && $this->matches($input, $bytes), 422);
        }

        $settings = config('spad_native_tools');
        abort_unless(is_executable($settings['python']), 503, 'پردازشگر داخلی اسپاد در دسترس نیست.');
        $lock = Cache::lock('spad-native-tools:worker', 65);
        abort_unless($lock->get(), 429, 'پردازشگر مشغول است. چند لحظهٔ دیگر دوباره تلاش کنید.');
        $directory = sys_get_temp_dir() . '/spad-native-' . bin2hex(random_bytes(16));
        $created = false;
        try {
            $created = mkdir($directory, 0700);
            abort_unless($created, 503);
            $source = 'input.' . $input;
            $target = ($operation === 'office-pdf' ? 'input' : 'result') . '.' . $output;
            abort_unless(file_put_contents($directory . '/' . $source, $bytes) === strlen($bytes), 503);

            $options = [];
            if ($tool === 333) $options[] = $data['language'] ?? 'fas+eng';
            if ($tool === 300) $options[] = $data['motion'];
            if ($tool === 292 || $tool === 293) {
                foreach (['x', 'y', 'width', 'height'] as $field) $options[] = (string) $data[$field];
                if ($tool === 293) $options[] = $data['color'];
            }

            $process = new Process([
                '/usr/bin/timeout', '--kill-after=2s', '48s',
                '/usr/bin/env', '-i', 'HOME=' . $directory, 'TMPDIR=' . $directory, 'PATH=/usr/bin:/bin',
                'LANG=C.UTF-8', 'OMP_NUM_THREADS=1', 'OPENBLAS_NUM_THREADS=1', 'MKL_NUM_THREADS=1',
                'U2NET_HOME=' . $settings['model_dir'], 'SPAD_SOFFICE=' . $settings['soffice'],
                'SPAD_DWG2DXF=' . $settings['dwg2dxf'], 'SPAD_TESSERACT=' . $settings['tesseract'],
                'SPAD_TESSDATA=' . $settings['tessdata'], 'SPAD_FFMPEG=' . $settings['ffmpeg'],
                $settings['python'], base_path('scripts/spad-tools/native.py'), $operation, $source, $target, ...$options,
            ], $directory, null, null, 54);
            $process->disableOutput();
            $status = $process->run();
            abort_if($status === 69, 503, 'پیش‌نیاز پردازشگر داخلی اسپاد نصب نشده است.');
            abort_if(in_array($status, [124, 137], true), 504, 'زمان پردازش فایل به پایان رسید.');
            abort_unless($status === 0 && is_file($directory . '/' . $target), 422, 'پردازش این فایل ممکن نشد.');
            $result = file_get_contents($directory . '/' . $target);
            abort_unless(is_string($result) && $result !== '' && strlen($result) <= 24 * 1024 * 1024, 422);

            return response($result, 200, [
                'Content-Type' => self::MIME_TYPES[$output],
                'Content-Disposition' => 'attachment; filename="spad-result.' . $output . '"',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException $error) {
            abort(504, 'زمان پردازش فایل به پایان رسید.');
        } finally {
            if ($created) File::deleteDirectory($directory);
            $lock->release();
        }
    }

    private function matches(string $input, string $bytes): bool
    {
        switch ($input) {
            case 'pdf': return substr($bytes, 0, 5) === '%PDF-';
            case 'docx':
            case 'xlsx': return substr($bytes, 0, 4) === "PK\x03\x04";
            case 'dwg': return preg_match('/^AC10\d{2}/D', substr($bytes, 0, 6)) === 1;
            case 'heic': return substr($bytes, 4, 4) === 'ftyp'
                && preg_match('/heic|heix|hevc|hevx|mif1|msf1/', substr($bytes, 8, 60)) === 1;
        }
        return false;
    }
}
