<?php
/**
 * ساخت گزارش Word فارسی (RTL) برای «بخش ۲۴ — محتوا و درآمد محتوا».
 * بدون وابستگی خارجی: OOXML خام + ZipArchive.
 * اجرا: php tools/build_content_docx.php
 */

declare(strict_types=1);

function x(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** @param list<array{0:string,1?:bool,2?:string,3?:int}> $runs */
function runsXml(array $runs): string
{
    $out = '';
    foreach ($runs as $run) {
        $text = (string)($run[0] ?? '');
        $bold = (bool)($run[1] ?? false);
        $color = (string)($run[2] ?? '');
        $size = (int)($run[3] ?? 0);
        if ($text === '') {
            continue;
        }
        $rPr = '<w:rFonts w:ascii="Tahoma" w:hAnsi="Tahoma" w:cs="Tahoma"/>'
            . ($bold ? '<w:b/><w:bCs/>' : '')
            . ($color !== '' ? '<w:color w:val="' . x($color) . '"/>' : '')
            . ($size > 0 ? '<w:sz w:val="' . (2 * $size) . '"/><w:szCs w:val="' . (2 * $size) . '"/>' : '')
            . '<w:rtl/><w:lang w:bidi="fa-IR"/>';
        $out .= '<w:r><w:rPr>' . $rPr . '</w:rPr><w:t xml:space="preserve">' . x($text) . '</w:t></w:r>';
    }
    return $out;
}

/**
 * @param list<array{0:string,1?:bool,2?:string,3?:int}>|string $runs
 */
function para($runs, bool $bold = false, int $size = 0, string $color = '', string $align = 'right', int $spaceAfter = 120): string
{
    if (is_string($runs)) {
        $runs = [[$runs, $bold, $color, $size]];
    }
    $pPr = '<w:pPr><w:bidi/><w:spacing w:after="' . $spaceAfter . '" w:line="300" w:lineRule="auto"/>'
        . '<w:jc w:val="' . $align . '"/>'
        . '<w:rPr>' . ($bold ? '<w:b/><w:bCs/>' : '') . '<w:rtl/></w:rPr></w:pPr>';

    return '<w:p>' . $pPr . runsXml($runs) . '</w:p>';
}

function heading(string $text, int $level = 1): string
{
    $size = $level === 1 ? 16 : 13;
    $color = $level === 1 ? '1F3864' : '2E5496';
    $pPr = '<w:pPr><w:bidi/><w:spacing w:before="240" w:after="120"/>'
        . '<w:outlineLvl w:val="' . ($level - 1) . '"/>'
        . '<w:jc w:val="right"/><w:rPr><w:b/><w:bCs/><w:rtl/></w:rPr></w:pPr>';

    return '<w:p>' . $pPr . runsXml([[$text, true, $color, $size]]) . '</w:p>';
}

function bullet(string $text): string
{
    $pPr = '<w:pPr><w:bidi/><w:spacing w:after="80" w:line="300" w:lineRule="auto"/>'
        . '<w:ind w:right="360" w:hanging="220"/><w:jc w:val="right"/>'
        . '<w:rPr><w:rtl/></w:rPr></w:pPr>';

    return '<w:p>' . $pPr . runsXml([['• ' . $text]]) . '</w:p>';
}

/** @param list<list<string>> $rows */
function table(array $rows, array $widths, bool $header = true): string
{
    $grid = '';
    foreach ($widths as $w) {
        $grid .= '<w:gridCol w:w="' . (int)$w . '"/>';
    }

    $tblPr = '<w:tblPr><w:bidiVisual/><w:tblW w:w="0" w:type="auto"/>'
        . '<w:tblBorders>'
        . '<w:top w:val="single" w:sz="6" w:color="A6A6A6"/>'
        . '<w:left w:val="single" w:sz="6" w:color="A6A6A6"/>'
        . '<w:bottom w:val="single" w:sz="6" w:color="A6A6A6"/>'
        . '<w:right w:val="single" w:sz="6" w:color="A6A6A6"/>'
        . '<w:insideH w:val="single" w:sz="4" w:color="D0D0D0"/>'
        . '<w:insideV w:val="single" w:sz="4" w:color="D0D0D0"/>'
        . '</w:tblBorders>'
        . '<w:tblLayout w:type="fixed"/>'
        . '<w:tblCellMar><w:top w:w="60" w:type="dxa"/><w:start w:w="90" w:type="dxa"/><w:bottom w:w="60" w:type="dxa"/><w:end w:w="90" w:type="dxa"/></w:tblCellMar>'
        . '</w:tblPr>';

    $xml = '<w:tbl>' . $tblPr . '<w:tblGrid>' . $grid . '</w:tblGrid>';
    foreach ($rows as $i => $row) {
        $isHead = $header && $i === 0;
        $cells = '';
        foreach (array_values($row) as $c => $cell) {
            $w = (int)($widths[$c] ?? 2000);
            $shd = $isHead ? '<w:shd w:val="clear" w:color="auto" w:fill="DEEAF6"/>' : '';
            $pPr = '<w:pPr><w:bidi/><w:spacing w:after="20" w:line="260" w:lineRule="auto"/>'
                . '<w:jc w:val="right"/><w:rPr>' . ($isHead ? '<w:b/><w:bCs/>' : '') . '<w:rtl/></w:rPr></w:pPr>';
            $cells .= '<w:tc><w:tcPr><w:tcW w:w="' . $w . '" w:type="dxa"/>' . $shd
                . '<w:vAlign w:val="center"/></w:tcPr>'
                . '<w:p>' . $pPr . runsXml([[(string)$cell, $isHead, '', 10]]) . '</w:p></w:tc>';
        }
        $trPr = $isHead ? '<w:trPr><w:tblHeader/></w:trPr>' : '';
        $xml .= '<w:tr>' . $trPr . $cells . '</w:tr>';
    }
    $xml .= '</w:tbl>';

    return $xml . para('', false, 0, '', 'right', 60);
}

function pageBreak(): string
{
    return '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
}

/** @param list<string> $blocks */
function documentXml(array $blocks): string
{
    $body = implode("\n", $blocks);
    $sectPr = '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
        . '<w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/>'
        . '<w:bidi/><w:docGrid w:linePitch="360"/></w:sectPr>';

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<w:body>' . $body . $sectPr . '</w:body></w:document>';
}

function stylesXml(): string
{
    $normal = '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/>'
        . '<w:pPr><w:bidi/><w:spacing w:after="120" w:line="300" w:lineRule="auto"/><w:jc w:val="right"/></w:pPr>'
        . '<w:rPr><w:rFonts w:ascii="Tahoma" w:hAnsi="Tahoma" w:cs="Tahoma"/><w:sz w:val="21"/><w:szCs w:val="21"/><w:rtl/><w:lang w:bidi="fa-IR"/></w:rPr></w:style>';

    $tableNormal = '<w:style w:type="table" w:default="1" w:styleId="TableNormal"><w:name w:val="Normal Table"/></w:style>';

    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . $normal . $tableNormal . '</w:styles>';
}

function contentTypesXml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
        . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
        . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
        . '</Types>';
}

function rootRelsXml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
        . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
        . '</Relationships>';
}

function docRelsXml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';
}

function coreXml(string $title, string $date): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
        . 'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" '
        . 'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
        . '<dc:title>' . x($title) . '</dc:title>'
        . '<dc:creator>Code Review</dc:creator>'
        . '<cp:lastModifiedBy>Code Review</cp:lastModifiedBy>'
        . '<dcterms:created xsi:type="dcterms:W3CDTF">' . x($date) . '</dcterms:created>'
        . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . x($date) . '</dcterms:modified>'
        . '</cp:coreProperties>';
}

function appXml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" '
        . 'xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
        . '<Application>Freebuff</Application></Properties>';
}
