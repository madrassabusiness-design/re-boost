<?php
// =============================================================
//  RE-BOOST — petit générateur de PDF (sans bibliothèque externe)
//  Polices standard Helvetica / Helvetica-Bold (accents français
//  via l'encodage Windows-1252), rectangles, traits, images JPEG.
//  Coordonnées en points (1 pt = 1/72 pouce), origine en HAUT à gauche.
// =============================================================

declare(strict_types=1);

final class SimplePdf
{
    // Largeurs des caractères 32 à 255 (pour 1000 unités), encodage Windows-1252
    private const HELV = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,761,556,0,222,556,333,1000,556,556,333,1000,667,333,1000,0,611,0,0,222,222,333,333,350,556,1000,333,1000,500,333,944,0,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500];
    private const HELV_B = [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,761,556,0,278,556,500,1000,556,556,333,1000,667,333,1000,0,611,0,0,278,278,500,500,350,556,1000,333,1000,556,333,944,0,500,667,278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556];
    public const WIDTH = 595.28;   // A4
    public const HEIGHT = 841.89;

    private array $pages = [];
    private string $stream = '';
    private bool $bold = false;
    private float $size = 10;
    private array $images = [];

    public function addPage(): void
    {
        if ($this->stream !== '' || $this->pages) {
            $this->pages[] = $this->stream;
        }
        $this->stream = '';
    }

    public function setFont(float $size, bool $bold = false): void
    {
        $this->size = $size;
        $this->bold = $bold;
    }

    public static function encode(string $text): string
    {
        $converted = @iconv('UTF-8', 'CP1252//TRANSLIT', $text);
        return $converted === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) : $converted;
    }

    public function textWidth(string $text, ?float $size = null, ?bool $bold = null): float
    {
        $widths = ($bold ?? $this->bold) ? self::HELV_B : self::HELV;
        $total = 0;
        foreach (str_split(self::encode($text)) as $ch) {
            $code = ord($ch);
            $total += $code >= 32 ? $widths[$code - 32] : 0;
        }
        return $total * ($size ?? $this->size) / 1000;
    }

    private static function rgb(array $c): string
    {
        return sprintf('%.3F %.3F %.3F', $c[0] / 255, $c[1] / 255, $c[2] / 255);
    }

    // Texte sur la ligne de base $y. $align : L (gauche), R (droite : $x = bord droit), C (centre : $x = milieu)
    public function text(float $x, float $y, string $text, array $color = [0, 0, 0], string $align = 'L'): void
    {
        if ($align === 'R') $x -= $this->textWidth($text);
        if ($align === 'C') $x -= $this->textWidth($text) / 2;
        $escaped = strtr(self::encode($text), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
        $this->stream .= sprintf("BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            self::rgb($color), $this->bold ? 'F2' : 'F1', $this->size, $x, self::HEIGHT - $y, $escaped);
    }

    // Découpe un texte en lignes d'au plus $width points
    public function wrap(string $text, float $width): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text)) as $word) {
            $try = $line === '' ? $word : "$line $word";
            if ($line !== '' && $this->textWidth($try) > $width) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '') $lines[] = $line;
        return $lines;
    }

    public function rect(float $x, float $y, float $w, float $h, ?array $fill, ?array $stroke = null, float $lineWidth = 0.6): void
    {
        $ops = sprintf('%.2F %.2F %.2F %.2F re', $x, self::HEIGHT - $y - $h, $w, $h);
        if ($fill && $stroke) {
            $this->stream .= sprintf("%s rg %s RG %.2F w %s B\n", self::rgb($fill), self::rgb($stroke), $lineWidth, $ops);
        } elseif ($fill) {
            $this->stream .= sprintf("%s rg %s f\n", self::rgb($fill), $ops);
        } elseif ($stroke) {
            $this->stream .= sprintf("%s RG %.2F w %s S\n", self::rgb($stroke), $lineWidth, $ops);
        }
    }

    public function line(float $x1, float $y1, float $x2, float $y2, array $color, float $width = 0.6): void
    {
        $this->stream .= sprintf("%s RG %.2F w %.2F %.2F m %.2F %.2F l S\n",
            self::rgb($color), $width, $x1, self::HEIGHT - $y1, $x2, self::HEIGHT - $y2);
    }

    // Image JPEG (couleurs RVB ou niveaux de gris)
    public function jpeg(string $file, float $x, float $y, float $w, float $h): void
    {
        if (!isset($this->images[$file])) {
            $info = @getimagesize($file);
            if (!$info || $info[2] !== IMAGETYPE_JPEG) return;
            $this->images[$file] = [
                'name' => 'Im' . (count($this->images) + 1),
                'w' => $info[0], 'h' => $info[1],
                'cs' => ($info['channels'] ?? 3) === 1 ? '/DeviceGray' : '/DeviceRGB',
                'data' => (string) file_get_contents($file),
            ];
        }
        $this->stream .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n",
            $w, $h, $x, self::HEIGHT - $y - $h, $this->images[$file]['name']);
    }

    public function output(): string
    {
        $pages = $this->pages;
        $pages[] = $this->stream;

        $objects = [];   // numéro => contenu
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $next = 5;

        $xobjects = '';
        foreach ($this->images as $img) {
            $objects[$next] = sprintf("<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace %s /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
                $img['w'], $img['h'], $img['cs'], strlen($img['data']), $img['data']);
            $xobjects .= sprintf('/%s %d 0 R ', $img['name'], $next);
            $next++;
        }
        $resources = '<< /Font << /F1 3 0 R /F2 4 0 R >>' . ($xobjects ? " /XObject << $xobjects>>" : '') . ' >>';

        $kids = [];
        foreach ($pages as $content) {
            $filter = '';
            if (function_exists('gzcompress')) {
                $content = gzcompress($content);
                $filter = ' /Filter /FlateDecode';
            }
            $contentId = $next++;
            $objects[$contentId] = sprintf("<< /Length %d%s >>\nstream\n%s\nendstream", strlen($content), $filter, $content);
            $pageId = $next++;
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources %s /Contents %d 0 R >>',
                self::WIDTH, self::HEIGHT, $resources, $contentId);
            $kids[] = "$pageId 0 R";
        }
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $kids), count($kids));
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 $count\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
        return $pdf;
    }
}
