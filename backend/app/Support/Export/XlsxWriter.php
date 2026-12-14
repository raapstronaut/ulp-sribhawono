<?php

namespace App\Support\Export;

use RuntimeException;
use ZipArchive;

/**
 * Penulis XLSX minimal (Office Open XML) tanpa dependensi Composer: satu sheet, sel teks/angka,
 * baris pertama sebagai header. Memakai ekstensi zip bawaan PHP. Teks selalu ditulis sebagai
 * inline string sehingga nilai yang diawali = + - @ tidak pernah dieksekusi sebagai formula.
 */
final class XlsxWriter
{
    public static function available(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /**
     * @param  iterable<int, array<int, mixed>>  $rows
     * @return string path berkas sementara (hapus setelah dikirim)
     */
    public static function write(iterable $rows, string $sheetName = 'Data'): string
    {
        if (! self::available()) {
            throw new RuntimeException('Ekstensi PHP zip tidak tersedia; ekspor XLSX tidak dapat dibuat.');
        }
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Berkas XLSX sementara tidak dapat dibuat.');
        }
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        $r = 0;
        foreach ($rows as $row) {
            $r++;
            $sheet .= '<row r="'.$r.'">';
            foreach (array_values($row) as $c => $value) {
                $ref = self::column($c).$r;
                if ($value === null || $value === '') {
                    continue;
                }
                if ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
                    $sheet .= '<c r="'.$ref.'"'.($r === 1 ? ' s="1"' : '').'><v>'.$value.'</v></c>';
                } else {
                    $text = htmlspecialchars(self::clean((string) $value), ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $sheet .= '<c r="'.$ref.'" t="inlineStr"'.($r === 1 ? ' s="1"' : '').'><is><t xml:space="preserve">'.$text.'</t></is></c>';
                }
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';
        $name = htmlspecialchars(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $sheetName) ?: 'Data', 0, 31), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$name.'" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf/><xf fontId="1" applyFont="1"/></cellXfs></styleSheet>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();

        return $path;
    }

    private static function column(int $index): string
    {
        $name = '';
        for ($i = $index + 1; $i > 0; $i = intdiv($i - 1, 26)) {
            $name = chr(65 + (($i - 1) % 26)).$name;
        }

        return $name;
    }

    /** Hapus karakter kontrol yang tidak sah di XML. */
    private static function clean(string $value): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';
    }
}
