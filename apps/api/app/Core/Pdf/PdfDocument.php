<?php

declare(strict_types=1);

namespace App\Core\Pdf;

/**
 * A small, dependency-free PDF 1.4 writer for business documents: A4 pages, the standard Helvetica
 * fonts (no embedding), text with left/right/centre alignment, lines and filled rectangles.
 * Coordinates are in points from the top-left corner. Text is encoded as Windows-1252; characters
 * outside it are transliterated, so currency codes (BDT, USD) are used instead of symbols.
 */
final class PdfDocument
{
    public const WIDTH = 595.28;

    public const HEIGHT = 841.89;

    private const W_REGULAR = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];

    private const W_BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];

    /** @var list<string> */
    private array $pages = [];

    private string $current = '';

    public function __construct(private readonly string $title = 'Document') {}

    public function addPage(): self
    {
        if ($this->current !== '') {
            $this->pages[] = $this->current;
        }
        $this->current = ' ';

        return $this;
    }

    /** @param  array{0:float, 1:float, 2:float}  $rgb  0–1 */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, array $rgb = [0.1, 0.1, 0.12], string $align = 'left'): self
    {
        $enc = self::encode($text);
        $width = $this->width($enc, $size, $bold);
        $x = match ($align) {
            'right' => $x - $width, 'center' => $x - $width / 2, default => $x
        };
        $this->current .= sprintf("BT /%s %.2F Tf %.3F %.3F %.3F rg %.2F %.2F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $rgb[0], $rgb[1], $rgb[2], $x, self::HEIGHT - $y, self::escape($enc));

        return $this;
    }

    /** Wraps text to a width; returns the y after the last line. */
    public function paragraph(float $x, float $y, float $maxWidth, string $text, float $size = 9, float $leading = 12, bool $bold = false, array $rgb = [0.25, 0.25, 0.3]): float
    {
        foreach (preg_split('/\R/', $text) ?: [] as $para) {
            $line = '';
            foreach (preg_split('/\s+/', trim($para)) ?: [] as $word) {
                $try = $line === '' ? $word : "{$line} {$word}";
                if ($line !== '' && $this->width(self::encode($try), $size, $bold) > $maxWidth) {
                    $this->text($x, $y, $line, $size, $bold, $rgb);
                    $y += $leading;
                    $line = $word;
                } else {
                    $line = $try;
                }
            }
            $this->text($x, $y, $line, $size, $bold, $rgb);
            $y += $leading;
        }

        return $y;
    }

    /** @param  array{0:float, 1:float, 2:float}  $rgb */
    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.5, array $rgb = [0.85, 0.85, 0.88]): self
    {
        $this->current .= sprintf("%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $rgb[0], $rgb[1], $rgb[2], $width, $x1, self::HEIGHT - $y1, $x2, self::HEIGHT - $y2);

        return $this;
    }

    /** @param  array{0:float, 1:float, 2:float}  $rgb */
    public function rect(float $x, float $y, float $w, float $h, array $rgb): self
    {
        $this->current .= sprintf("%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f\n", $rgb[0], $rgb[1], $rgb[2], $x, self::HEIGHT - $y - $h, $w, $h);

        return $this;
    }

    public function width(string $encoded, float $size, bool $bold = false): float
    {
        $table = $bold ? self::W_BOLD : self::W_REGULAR;
        $units = 0;
        foreach (str_split($encoded) as $ch) {
            $o = ord($ch);
            $units += ($o >= 32 && $o <= 126) ? $table[$o - 32] : 556;
        }

        return $units * $size / 1000;
    }

    public function output(): string
    {
        $pages = $this->pages;
        if ($this->current !== '') {
            $pages[] = $this->current;
        }
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[5] = '<< /Title ('.self::escape(self::encode($this->title)).') /Producer (NELSIS CLOUD) >>';
        $kids = [];
        $n = 6;
        foreach ($pages as $content) {
            $pageId = $n++;
            $contentId = $n++;
            $kids[] = "{$pageId} 0 R";
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::WIDTH, self::HEIGHT, $contentId);
            $stream = gzcompress($content) ?: $content;
            $objects[$contentId] = '<< /Length '.strlen($stream).' /Filter /FlateDecode >>'."\nstream\n".$stream."\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $max = max(array_keys($objects));
        $out .= 'xref'."\n0 ".($max + 1)."\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $out .= isset($offsets[$i]) ? sprintf("%010d 00000 n \n", $offsets[$i]) : "0000000000 65535 f \n";
        }

        return $out."trailer\n<< /Size ".($max + 1)." /Root 1 0 R /Info 5 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private static function encode(string $text): string
    {
        $text = strtr($text, ['৳' => 'BDT ', '—' => '-', '–' => '-', '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '•' => '-', '…' => '...', '×' => 'x']);
        $out = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);

        return $out === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '' : $out;
    }

    private static function escape(string $s): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $s);
    }
}
