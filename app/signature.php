<?php
/* Handwritten signatures: what a customer draws or photographs on the order page, and the
   business's own from Settings. The browser (sign.js) sends a small PNG whose transparency
   is the ink. Here only the ink is read out of it and written into a new, clean PNG, so
   nothing else that was in the file is ever kept. No image library is needed. */
defined('CDI') || exit;

const SIGNATURE_MAX_BYTES = 700000;

/* Checks a signature from the browser (a data: address or plain base64). Returns the clean
   PNG: black ink on nothing, cut to its edges. */
function signature_read(string $data): string
{
    $data = preg_replace('~^data:image/png;base64,~', '', trim($data));
    if ($data === '') throw new InvalidArgumentException('Add your signature first.');
    $png = strlen($data) <= SIGNATURE_MAX_BYTES ? base64_decode($data, true) : false;
    $ink = $png === false ? null : png_ink($png);
    if (!$ink) throw new InvalidArgumentException('That signature couldn\'t be read. Clear it and sign again.');
    [$w, $h, $a] = $ink;

    // faint specks are paper, not ink; then cut to the ink's edges
    $a = strtr($a, array_fill_keys(array_map('chr', range(1, 24)), "\0"));
    [$left, $right, $top, $bottom] = [$w, -1, -1, -1];
    for ($y = 0; $y < $h; $y++) {
        $row = substr($a, $y * $w, $w);
        $in = strlen(ltrim($row, "\0"));
        if ($in === 0) continue;
        if ($top < 0) $top = $y;
        $bottom = $y;
        $left = min($left, $w - $in);
        $right = max($right, strlen(rtrim($row, "\0")) - 1);
    }
    $solid = 0;
    foreach (count_chars($a, 1) as $v => $n) if ($v >= 96) $solid += $n;
    [$bw, $bh] = [$right - $left + 1, $bottom - $top + 1];
    if ($top < 0 || $solid < 60 || max($bw, $bh) < 24) throw new InvalidArgumentException('Your signature is empty or too small. Clear it and sign again.');
    if ($bw * $bh > 40000 && $solid > 0.6 * $bw * $bh) throw new InvalidArgumentException('That doesn\'t look like a signature. Clear it and sign again.');
    $cut = '';
    for ($y = $top; $y <= $bottom; $y++) $cut .= substr($a, $y * $w + $left, $bw);
    return png_of_ink($bw, $bh, $cut);
}

/* The transparency of a PNG as [width, height, one byte per pixel], or null when it isn't
   a plain 8 bit PNG with transparency, or is too big. */
function png_ink(string $png): ?array
{
    if (!function_exists('gzuncompress')) throw new RuntimeException('This server can\'t read signatures: PHP\'s zlib is missing.');
    if (!str_starts_with($png, "\x89PNG\r\n\x1a\n")) return null;
    $head = null;
    $data = '';
    for ($p = 8, $end = strlen($png); $p + 12 <= $end;) {
        $n = unpack('N', substr($png, $p, 4))[1];
        $type = substr($png, $p + 4, 4);
        if ($n > $end - $p - 12) return null;
        if ($type === 'IHDR' && $n === 13) $head = unpack('Nw/Nh/Cdepth/Ctype/Cpack/Cfilter/Clace', substr($png, $p + 8, 13));
        elseif ($type === 'IDAT') $data .= substr($png, $p + 8, $n);
        elseif ($type === 'IEND') break;
        $p += 12 + $n;
    }
    if (!$head || $head['depth'] !== 8 || $head['lace'] !== 0 || !in_array($head['type'], [4, 6], true)) return null;
    [$w, $h] = [$head['w'], $head['h']];
    if ($w < 1 || $h < 1 || $w > 1400 || $h > 700) return null;
    $bpp = $head['type'] === 6 ? 4 : 2;
    $line = $w * $bpp + 1;
    $raw = @gzuncompress($data, $line * $h);
    if (!is_string($raw) || strlen($raw) !== $line * $h) return null;

    // PNG stores each row as differences; every channel stands by itself, so only the
    // transparency has to be worked out
    $out = '';
    $up = array_fill(0, $w, 0);
    for ($y = 0; $y < $h; $y++) {
        $at = $y * $line;
        $filter = ord($raw[$at]);
        if ($filter > 4) return null;
        $left = $corner = 0;
        $row = '';
        for ($x = 0, $i = $at + $bpp; $x < $w; $x++, $i += $bpp) {
            $v = ord($raw[$i]);
            $b = $up[$x];
            if ($filter === 1) $v += $left;
            elseif ($filter === 2) $v += $b;
            elseif ($filter === 3) $v += ($left + $b) >> 1;
            elseif ($filter === 4) {
                $pa = abs($b - $corner);
                $pb = abs($left - $corner);
                $pc = abs($left + $b - 2 * $corner);
                $v += $pa <= $pb && $pa <= $pc ? $left : ($pb <= $pc ? $b : $corner);
            }
            $v &= 255;
            $corner = $b;
            $left = $up[$x] = $v;
            $row .= chr($v);
        }
        $out .= $row;
    }
    return [$w, $h, $out];
}

/* A PNG with black ink: $ink is one byte of transparency per pixel. */
function png_of_ink(int $w, int $h, string $ink): string
{
    $raw = '';
    for ($y = 0; $y < $h; $y++) $raw .= "\0\0" . implode("\0", str_split(substr($ink, $y * $w, $w)));
    $chunk = fn(string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 4, 0, 0, 0)) . $chunk('IDAT', gzcompress($raw, 9)) . $chunk('IEND', '');
}

function signature_src(string $png): string { return 'data:image/png;base64,' . base64_encode($png); }

/* ---------- the business's own signature ---------- */
/* Kept in the database only, and shown to signed in admins only. On the website it's
   nowhere: customers see it in the signed PDF. */
function company_signature(): ?string
{
    $r = row("SELECT data FROM private_files WHERE k = 'company_signature'");
    $png = $r ? base64_decode((string) $r['data'], true) : false;
    return $png === false || $png === '' ? null : $png;
}

function save_company_signature(?string $png): void
{
    q("DELETE FROM private_files WHERE k = 'company_signature'");
    if ($png !== null) q('INSERT INTO private_files (k, data, updated_at) VALUES (?, ?, ?)', ['company_signature', base64_encode($png), now_utc()]);
}
