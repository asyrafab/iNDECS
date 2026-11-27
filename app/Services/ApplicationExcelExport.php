<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use XMLWriter;
use ZipArchive;

/** Read-only record register. Call only with the department's authorised, filtered list query. */
final class ApplicationExcelExport
{
    public function download(Builder $query, string $department, mixed $selection = null, bool $choosing = false): BinaryFileResponse
    {
        $catalogue = app(ApplicationExportColumns::class);
        $columns = $catalogue->selected($department, $selection, $choosing);
        $lastColumn = $this->columnName(count($columns));
        abort_if((clone $query)->count() > 1048575, 422, 'Terlalu banyak rekod untuk Excel. Sila kecilkan skop penapis.');
        $sheetPath = tempnam(sys_get_temp_dir(), 'indecs-sheet-');
        $overflowPath = tempnam(sys_get_temp_dir(), 'indecs-detail-');
        $path = tempnam(sys_get_temp_dir(), 'indecs-excel-');
        if ($sheetPath === false || $overflowPath === false || $path === false) {
            foreach ([$sheetPath, $overflowPath, $path] as $temporary) {
                if ($temporary !== false) {
                    unlink($temporary);
                }
            }
            throw new RuntimeException('Tidak dapat menyediakan fail Excel.');
        }

        try {
            $xml = $this->startSheet($sheetPath, count($columns));
            $overflowXml = $this->startSheet($overflowPath, 4);
            $overflowRow = 1;
            $this->row($overflowXml, $overflowRow, ['Rujukan iNDECS', 'Lajur', 'Bahagian', 'Butiran penuh']);
            $row = 1;
            $this->row($xml, $row, array_column($columns, 'label'));
            foreach ((clone $query)->with($catalogue->relations($department, $columns))->lazy(250) as $application) {
                $values = $catalogue->values($application, $columns);
                foreach ($values as $index => $value) {
                    // Excel's limit is UTF-16 code units, not UTF-8 bytes or Unicode characters.
                    if (strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')) <= 65534) {
                        continue;
                    }
                    $parts = (int) ceil(mb_strlen($value) / 16000);
                    for ($part = 0; $part < $parts; $part++) {
                        abort_if($overflowRow >= 1048576, 422, 'Butiran melebihi had helaian Excel. Sila kecilkan skop penapis.');
                        $this->row($overflowXml, ++$overflowRow, [$application->application_reference,
                            array_values($columns)[$index]['label'], (string) ($part + 1), mb_substr($value, $part * 16000, 16000)]);
                        $overflowXml->flush();
                    }
                    $values[$index] = 'Butiran penuh: helaian Butiran lanjutan ('.$parts.' bahagian).';
                }
                $this->row($xml, ++$row, $values);
                $xml->flush();
            }
            $this->endSheet($xml, $lastColumn, $row);
            $this->endSheet($overflowXml, 'D', $overflowRow);
            unset($xml, $overflowXml);

            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Tidak dapat menyediakan fail Excel.');
            }
            try {
                $parts = [
                    '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
                    '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
                    'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Permohonan" sheetId="1" r:id="rId1"/><sheet name="Butiran lanjutan" sheetId="2" r:id="rId3"/></sheets></workbook>',
                    'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/></Relationships>',
                    'xl/styles.xml' => '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Google Sans"/></font><font><b/><sz val="11"/><name val="Google Sans"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"><alignment vertical="top" wrapText="1"/></xf><xf fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"><alignment vertical="top" wrapText="1"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
                ];
                foreach ($parts as $name => $content) {
                    if (! $zip->addFromString($name, '<?xml version="1.0" encoding="UTF-8"?>'.$content)) {
                        throw new RuntimeException('Tidak dapat menulis fail Excel.');
                    }
                }
                if (! $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml') || ! $zip->addFile($overflowPath, 'xl/worksheets/sheet2.xml')) {
                    throw new RuntimeException('Tidak dapat menulis rekod Excel.');
                }
            } finally {
                $closed = $zip->close();
            }
            if (! $closed) {
                throw new RuntimeException('Tidak dapat melengkapkan fail Excel.');
            }
            clearstatcache(true, $path);

            return response()->download($path, 'indecs-'.$department.'-'.now()->format('Ymd-His').'.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ])->setPrivate()->deleteFileAfterSend(true);
        } catch (\Throwable $exception) {
            unlink($path);
            throw $exception;
        } finally {
            unset($xml, $overflowXml);
            unlink($sheetPath);
            unlink($overflowPath);
        }
    }

    private function startSheet(string $path, int $columns): XMLWriter
    {
        $xml = new XMLWriter;
        if (! $xml->openUri($path)) {
            throw new RuntimeException('Tidak dapat menulis helaian Excel.');
        }
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNS(null, 'worksheet', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $xml->writeRaw('<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
        $xml->writeRaw('<cols><col min="1" max="'.$columns.'" width="28" customWidth="1"/></cols>');
        $xml->startElement('sheetData');

        return $xml;
    }

    private function endSheet(XMLWriter $xml, string $lastColumn, int $row): void
    {
        $xml->endElement();
        $xml->writeRaw('<autoFilter ref="A1:'.$lastColumn.$row.'"/>');
        $xml->endElement();
        $xml->endDocument();
        $xml->flush();
    }

    private function columnName(int $index): string
    {
        $name = '';
        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)).$name;
            $index = intdiv($index, 26);
        }

        return $name;
    }

    private function row(XMLWriter $xml, int $number, array $values): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $number);
        foreach ($values as $index => $value) {
            $xml->startElement('c');
            $xml->writeAttribute('r', $this->columnName($index + 1).$number);
            // Explicit strings preserve references/leading zeros and never execute user content as formulas.
            $xml->writeAttribute('t', 'inlineStr');
            $xml->writeAttribute('s', $number === 1 ? '1' : '0');
            $xml->startElement('is');
            $xml->startElement('t');
            $xml->writeAttribute('xml:space', 'preserve');
            $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value) ?? '';
            $xml->text($text);
            $xml->endElement();
            $xml->endElement();
            $xml->endElement();
        }
        $xml->endElement();
    }
}
