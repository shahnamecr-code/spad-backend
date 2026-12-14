<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use ZipStream\Option\Archive;
use ZipStream\ZipStream;

final class ValuationContactExport
{
    private const HEADINGS = ['شماره همراه', 'نام', 'نام خانوادگی'];
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** Rows arrive in mobile order, so duplicate removal uses constant space. */
    public static function download(iterable $contacts, string $format, int $adminId)
    {
        $excel = $format === 'xlsx';
        $stream = fopen('php://temp', 'w+b');
        if ($excel) {
            fwrite($stream, '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<sheetViews><sheetView workbookViewId="0" rightToLeft="1">'
                . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
                . '</sheetView></sheetViews><cols><col min="1" max="3" width="24" customWidth="1"/></cols><sheetData>');
        } else {
            fwrite($stream, "\xEF\xBB\xBF");
        }
        self::writeRow($stream, self::HEADINGS, $excel, 1);
        $count = 0;
        $lastMobile = null;
        foreach ($contacts as $row) {
            $mobile = (string) $row->mobile;
            // Do not export a replacement number for an old inquiry, or decrypt property details.
            if ($lastMobile === $mobile || !preg_match('/^09[0-9]{9}$/D', $mobile)
                || !hash_equals(ValuationActivity::fingerprint('mobile', $mobile), $row->mobile_hash)) {
                continue;
            }
            $lastMobile = $mobile;
            $count++;
            self::writeRow($stream, [$mobile, (string) $row->first_name, (string) $row->last_name], $excel, $count + 1);
        }

        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'X-Contact-Count' => (string) $count];
        Log::info('SPAD valuation SMS contact export', ['admin_id' => $adminId, 'count' => $count, 'format' => $format]);
        if (!$count) {
            fclose($stream);
            return response()->noContent(204, $headers);
        }
        if ($excel) {
            fwrite($stream, '</sheetData><autoFilter ref="A1:C' . ($count + 1) . '"/></worksheet>');
        }
        rewind($stream);
        $headers['Content-Type'] = $excel ? self::XLSX : 'text/csv; charset=UTF-8';
        return response()->streamDownload(static function () use ($stream, $excel) {
            try {
                if ($excel) {
                    self::workbook($stream);
                } else {
                    fpassthru($stream);
                }
            } finally {
                fclose($stream);
            }
        }, 'spad-valuation-sms-' . now()->format('Y-m-d') . '.' . $format, $headers);
    }

    private static function writeRow($stream, array $values, bool $excel, int $row): void
    {
        $values = array_map(static function (string $value): string {
            return trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value));
        }, $values);
        if (!$excel) {
            // CSV consumers may interpret user-supplied names as spreadsheet formulas.
            foreach ($values as $i => $value) {
                if (preg_match('/^[\p{Z}\p{C}]*[=+@-]/u', $value)) $values[$i] = "'" . $value;
            }
            fputcsv($stream, $values, ',', '"', '');
            return;
        }

        // Inline strings preserve leading zeros and never execute a formula.
        fwrite($stream, '<row r="' . $row . '">');
        foreach ($values as $index => $value) {
            $text = htmlspecialchars($value, ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
            fwrite($stream, '<c r="' . chr(65 + $index) . $row . '" t="inlineStr"><is><t>' . $text . '</t></is></c>');
        }
        fwrite($stream, '</row>');
    }

    private static function workbook($stream): void
    {
        $options = new Archive();
        $options->setSendHttpHeaders(false);
        $options->setEnableZip64(false);
        $zip = new ZipStream(null, $options);
        $rels = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $package = 'http://schemas.openxmlformats.org/package/2006';
        $zip->addFile('[Content_Types].xml', '<Types xmlns="' . $package . '/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="' . self::XLSX . '.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>');
        $zip->addFile('_rels/.rels', '<Relationships xmlns="' . $package . '/relationships">'
            . '<Relationship Id="rId1" Type="' . $rels . '/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFile('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="' . $rels . '">'
            . '<sheets><sheet name="مخاطبان پیامک" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFile('xl/_rels/workbook.xml.rels', '<Relationships xmlns="' . $package . '/relationships">'
            . '<Relationship Id="rId1" Type="' . $rels . '/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFileFromStream('xl/worksheets/sheet1.xml', $stream);
        $zip->finish();
    }
}
