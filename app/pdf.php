<?php
/* A small PDF writer, enough for invoices and signed agreements: US Letter pages, Helvetica
   text, lines, filled boxes, JPEG images and signatures. No outside libraries. Coordinates are in points from the
   top left corner (the PDF itself counts from the bottom; this class turns them). */
defined('CDI') || exit;

final class Pdf
{
    public const W = 612;
    public const H = 792;

    private array $pages = [];
    private string $page = '';
    private array $images = [];

    // Glyph widths (1/1000 em) of Helvetica and Helvetica-Bold for characters 32 to 126.
    private const WIDTHS = [
        'F1' => [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,
                 1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,
                 333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584],
        'F2' => [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,
                 975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,
                 333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584],
    ];

    public function addPage(): void
    {
        if ($this->page !== '') $this->pages[] = $this->page;
        $this->page = '';
    }

    /* A piece of text as it's written inside a page's content. */
    public static function escape(string $s): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], self::enc($s));
    }

    /* Text as Windows-1252, the encoding of the PDF's built in fonts. */
    private static function enc(string $s): string
    {
        $s = strtr($s, ["\u{2009}" => ' ', "\u{202F}" => ' ', "\u{00A0}" => ' ']);
        $out = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        return is_string($out) ? $out : preg_replace('/[^\x20-\x7E]/', '?', $s);
    }

    public function width(string $s, float $size, bool $bold = false): float
    {
        $w = 0;
        $table = self::WIDTHS[$bold ? 'F2' : 'F1'];
        foreach (str_split(self::enc($s)) as $ch) {
            $o = ord($ch);
            $w += ($o >= 32 && $o <= 126) ? $table[$o - 32] : 556;
        }
        return $w * $size / 1000;
    }

    /* Writes one line of text. $align is left, right (x is the right edge) or center. */
    public function text(float $x, float $y, string $s, float $size = 10, bool $bold = false, array $rgb = [0, 0, 0], string $align = 'left'): void
    {
        if ($s === '') return;
        if ($align === 'right') $x -= $this->width($s, $size, $bold);
        elseif ($align === 'center') $x -= $this->width($s, $size, $bold) / 2;
        $t = self::escape($s);
        $this->page .= sprintf("BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            self::rgb($rgb), $bold ? 'F2' : 'F1', $size, $x, self::H - $y, $t);
    }

    /* Breaks text into lines that fit $max points. Keeps the writer's own line breaks. */
    public function wrap(string $s, float $max, float $size = 10, bool $bold = false): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', trim($s)) as $para) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($para)) as $word) {
                if ($word === '') continue;
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($this->width($try, $size, $bold) <= $max) { $line = $try; continue; }
                if ($line !== '') $lines[] = $line;
                // a single word longer than the line is cut where it runs out of room
                while ($this->width($word, $size, $bold) > $max && mb_strlen($word) > 1) {
                    $n = mb_strlen($word);
                    while ($n > 1 && $this->width(mb_substr($word, 0, $n), $size, $bold) > $max) $n--;
                    $lines[] = mb_substr($word, 0, $n);
                    $word = mb_substr($word, $n);
                }
                $line = $word;
            }
            $lines[] = $line;
        }
        return $lines;
    }

    public function rect(float $x, float $y, float $w, float $h, array $rgb = [0, 0, 0]): void
    {
        $this->page .= sprintf("%s rg %.2F %.2F %.2F %.2F re f\n", self::rgb($rgb), $x, self::H - $y - $h, $w, $h);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.6, array $rgb = [0, 0, 0]): void
    {
        $this->page .= sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n", self::rgb($rgb), $width, $x1, self::H - $y1, $x2, self::H - $y2);
    }

    /* Places a JPEG file $w points wide (the height follows its proportions). Returns the height. */
    public function jpeg(string $file, float $x, float $y, float $w): float
    {
        $info = @getimagesize($file);
        if (!$info || ($info[2] ?? 0) !== IMAGETYPE_JPEG) return 0;
        $key = 'Im' . (count($this->images) + 1);
        foreach ($this->images as $k => $img) if ($img['file'] === $file) $key = $k;
        if (!isset($this->images[$key])) {
            $this->images[$key] = ['file' => $file, 'w' => $info[0], 'h' => $info[1], 'data' => (string) file_get_contents($file),
                'cs' => ($info['channels'] ?? 3) === 1 ? '/DeviceGray' : '/DeviceRGB'];
        }
        $h = $w * $info[1] / $info[0];
        $this->page .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $w, $h, $x, self::H - $y - $h, $key);
        return $h;
    }

    /* Places a signature (a PNG from signature.php) inside a box, as big as fits, standing
       on the box's bottom line. */
    public function ink(string $png, float $x, float $y, float $w, float $h): void
    {
        $ink = png_ink($png);
        if (!$ink) return;
        $key = 'Ink' . (count($this->images) + 1);
        foreach ($this->images as $k => $img) if ($img['file'] === $png) $key = $k;
        $this->images[$key] ??= ['file' => $png, 'ink' => $ink];
        $this->page .= self::inkAt($key, $ink, $x, self::H - $y - $h, $w, $h);
    }

    /* The words that draw a signature called $key. $y is the box's bottom, from the page's bottom. */
    public static function inkAt(string $key, array $ink, float $x, float $y, float $w, float $h): string
    {
        $scale = min($w / $ink[0], $h / $ink[1]);
        return sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $ink[0] * $scale, $ink[1] * $scale, $x, $y, $key);
    }

    /* A signature as two PDF objects: black, seen through its ink. $mask is the number the
       second one gets. */
    public static function inkObjects(array $ink, int $mask): array
    {
        [$w, $h, $a] = $ink;
        $size = "/Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /DeviceGray /Filter /FlateDecode";
        $black = gzcompress(str_repeat("\0", intdiv($w + 7, 8) * $h), 9);
        $seen = gzcompress($a, 9);
        return [
            ["<< $size /BitsPerComponent 1 /SMask $mask 0 R /Length " . strlen($black) . ' >>', $black],
            ["<< $size /BitsPerComponent 8 /Length " . strlen($seen) . ' >>', $seen],
        ];
    }

    /* What is on the page so far, to add it to another PDF. */
    public function content(): string { return $this->page; }

    /* Another page, already written (content() of another one). */
    public function addContent(string $page): void { $this->addPage(); $this->page = $page; }

    private static function rgb(array $c): string
    {
        return sprintf('%.3F %.3F %.3F', $c[0] / 255, $c[1] / 255, $c[2] / 255);
    }

    public function output(string $title = ''): string
    {
        $pages = $this->pages;
        $pages[] = $this->page;
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $n = 5;
        $xobj = [];
        foreach ($this->images as $key => $img) {
            if (isset($img['ink'])) {
                [$objs[$n], $objs[$n + 1]] = self::inkObjects($img['ink'], $n + 1);
                $xobj[] = '/' . $key . ' ' . $n . ' 0 R';
                $n += 2;
                continue;
            }
            $objs[$n] = ['<< /Type /XObject /Subtype /Image /Width ' . $img['w'] . ' /Height ' . $img['h'] . ' /ColorSpace ' . $img['cs']
                . ' /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($img['data']) . ' >>', $img['data']];
            $xobj[] = '/' . $key . ' ' . $n . ' 0 R';
            $n++;
        }
        $res = '<< /Font << /F1 3 0 R /F2 4 0 R >>' . ($xobj ? ' /XObject << ' . implode(' ', $xobj) . ' >>' : '') . ' >>';
        $kids = [];
        foreach ($pages as $content) {
            $data = function_exists('gzcompress') ? gzcompress($content) : $content;
            $filter = function_exists('gzcompress') ? ' /Filter /FlateDecode' : '';
            $objs[$n] = ['<< /Length ' . strlen($data) . $filter . ' >>', $data];
            $objs[$n + 1] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::W . ' ' . self::H . '] /Resources ' . $res . ' /Contents ' . $n . ' 0 R >>';
            $kids[] = ($n + 1) . ' 0 R';
            $n += 2;
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $info = $n;
        $esc = fn($s) => str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::enc($s));
        $objs[$info] = '<< /Title (' . $esc($title) . ') /Producer (' . $esc((string) setting('business_name', '')) . ') /CreationDate (D:' . gmdate('YmdHis') . 'Z) >>';
        ksort($objs);

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $i => $o) {
            $offsets[$i] = strlen($out);
            $out .= $i . " 0 obj\n" . (is_array($o) ? $o[0] . "\nstream\n" . $o[1] . "\nendstream" : $o) . "\nendobj\n";
        }
        $xref = strlen($out);
        $max = max(array_keys($objs));
        $out .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) $out .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        $out .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R /Info $info 0 R >>\nstartxref\n$xref\n%%EOF\n";
        return $out;
    }
}
