<?php

declare(strict_types=1);

namespace Modules\ActivityReport\Tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * Reads an .xlsx from its own parts, not with the library that wrote it: a number is a float, a text is a
 * string and an empty cell is null, so a figure written as text does not pass for one.
 */
trait ReadsWorkbooks
{
    /**
     * @return list<list<string|float|null>>
     */
    private function rowsOf(string $workbook): array
    {
        $shared = array_map($this->textOf(...), $this->nodes($this->partOf($workbook, 'xl/sharedStrings.xml'), '//x:si'));
        $rows = [];

        foreach ($this->nodes($this->partOf($workbook, 'xl/worksheets/sheet1.xml'), '//x:sheetData/x:row') as $row) {
            $cells = array_fill(0, 17, null);

            foreach ($row->getElementsByTagName('c') as $cell) {
                $value = $cell->getElementsByTagName('v')->item(0)?->textContent;
                $cells[$this->columnOf($cell->getAttribute('r'))] = match ($cell->getAttribute('t')) {
                    's' => $shared[(int) $value],
                    'inlineStr' => $this->textOf($cell),
                    default => $value === null || $value === '' ? null : (float) $value,
                };
            }

            $rows[] = array_values($cells);
        }

        return $rows;
    }

    /**
     * Every part of it, metadata included
     */
    private function everythingIn(string $workbook): string
    {
        return $this->inZip($workbook, static fn (ZipArchive $zip): string => implode("\n", array_map(
            static fn (int $index): string => $zip->getNameIndex($index)."\n".$zip->getFromIndex($index),
            range(0, $zip->numFiles - 1),
        )));
    }

    private function partOf(string $workbook, string $part): string
    {
        return $this->inZip($workbook, static fn (ZipArchive $zip): string => (string) $zip->getFromName($part));
    }

    /**
     * @param  callable(ZipArchive): string  $read
     */
    private function inZip(string $workbook, callable $read): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'edition');

        try {
            file_put_contents($path, $workbook);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path), 'It is not a workbook');
            $contents = $read($zip);
            $zip->close();

            return $contents;
        } finally {
            unlink($path);
        }
    }

    /**
     * @return list<DOMElement>
     */
    private function nodes(string $xml, string $query): array
    {
        if ($xml === '') {
            return [];
        }

        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($xml));
        $path = new DOMXPath($document);
        $path->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return array_values(array_filter(iterator_to_array($path->query($query) ?: []), static fn (mixed $node): bool => $node instanceof DOMElement));
    }

    private function textOf(DOMElement $element): string
    {
        $text = '';
        foreach ($element->getElementsByTagName('t') as $part) {
            $text .= $part->textContent;
        }

        return $text;
    }

    /**
     * «C7» is the third
     */
    private function columnOf(string $reference): int
    {
        $column = 0;
        foreach (str_split(rtrim($reference, '0123456789')) as $letter) {
            $column = $column * 26 + ord($letter[0]) - 64;
        }

        return $column - 1;
    }
}
