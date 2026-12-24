<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Renderer;

/**
 * A real, minimal PDF built in memory: `$pages` A4 pages, each drawing its own number in a base font, with a valid
 * cross-reference table. What a test needs when the bytes must survive a real PDF parser.
 */
final class SamplePdf
{
    private function __construct()
    {
    }

    /**
     * @param string|null $title the document's `/Title`, verbatim (line breaks included): what a metadata reader
     *                           prints before its own fields
     */
    public static function withPages(int $pages, ?string $title = null): string
    {
        $kids = [];
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', ''];

        for ($page = 1; $page <= $pages; ++$page) {
            $pageObject = \count($objects) + 1;
            $kids[] = $pageObject . ' 0 R';
            $content = 'BT /F1 48 Tf 72 720 Td (Page ' . $page . ') Tj ET';
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents ' . ($pageObject + 1)
                . ' 0 R /Resources << /Font << /F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> >> >> >>';
            $objects[] = '<< /Length ' . \strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        }

        $objects[1] = '<< /Type /Pages /Kids [' . \implode(' ', $kids) . '] /Count ' . $pages . ' >>';

        $info = null;

        if (null !== $title) {
            $objects[] = '<< /Title (' . \addcslashes($title, '\()') . ') >>';
            $info = \count($objects);
        }

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $index => $object) {
            $offsets[] = \strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }

        $xref = \strlen($pdf);
        $pdf .= "xref\n0 " . (\count($objects) + 1) . "\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= \sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<< /Size " . (\count($objects) + 1) . ' /Root 1 0 R'
            . (null === $info ? '' : ' /Info ' . $info . ' 0 R') . " >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }
}
