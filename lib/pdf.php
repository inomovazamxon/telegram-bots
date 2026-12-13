<?php
/*
 * Juda kichik PDF yaratuvchi (kutubxonasiz): A4 sahifa, standart Helvetica shrifti,
 * matn (markazlash bilan), to'rtburchak ramkalar. Sertifikat uchun yetarli.
 * Standart shriftlar faqat lotin harflarini ko'rsatadi — kirillni latin() bilan o'giring.
 */
declare(strict_types=1);

final class MiniPdf
{
    private string $ops = '';
    private const W = [
        'F1' => [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584],
        'F2' => [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584],
    ];

    /** @param bool $landscape  true — albom (842×595 pt) */
    public function __construct(private bool $landscape = true)
    {
    }

    public function width(): float { return $this->landscape ? 841.89 : 595.28; }
    public function height(): float { return $this->landscape ? 595.28 : 841.89; }

    private static function rgb(array $c): string
    {
        return implode(' ', array_map(fn($v) => round($v / 255, 3), $c));
    }

    public function rect(float $x, float $y, float $w, float $h, array $color, float $lineWidth): void
    {
        $top = $this->height() - $y - $h;
        $this->ops .= sprintf("%s RG %.2f w %.2f %.2f %.2f %.2f re S\n", self::rgb($color), $lineWidth, $x, $top, $w, $h);
    }

    public function textWidth(string $text, float $size, bool $bold = false): float
    {
        $w = 0;
        foreach (str_split($text) as $ch) {
            $o = ord($ch);
            $w += self::W[$bold ? 'F2' : 'F1'][$o - 32] ?? 556;
        }
        return $w * $size / 1000;
    }

    /** Matnni gorizontal markazga qo'yadi; $y — tepadan masofa (pt) */
    public function centered(string $text, float $y, float $size, array $color, bool $bold = false): void
    {
        $text = self::ascii($text);
        $x = ($this->width() - $this->textWidth($text, $size, $bold)) / 2;
        $esc = strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
        $this->ops .= sprintf("BT /%s %.1f Tf %s rg %.2f %.2f Td (%s) Tj ET\n",
            $bold ? 'F2' : 'F1', $size, self::rgb($color), $x, $this->height() - $y - $size, $esc);
    }

    /** Standart shrift qo'llamaydigan belgilarni olib tashlaydi */
    public static function ascii(string $s): string
    {
        $s = strtr($s, ['ʻ' => "'", 'ʼ' => "'", '‘' => "'", '’' => "'", '“' => '"', '”' => '"', '«' => '"', '»' => '"', '–' => '-', '—' => '-']);
        return trim(preg_replace('/[^\x20-\x7E]/', '', $s));
    }

    public function output(): string
    {
        $objs = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> >>',
                $this->width(), $this->height()),
            "<< /Length " . strlen($this->ops) . " >>\nstream\n" . $this->ops . "endstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }
        return $pdf . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}

/** Kirill → lotin (o'zbekcha) */
function latin(string $text): string
{
    static $map = null;
    if ($map === null) {
        $cyr = ['а','б','в','г','д','е','ё','ж','з','и','й','к','л','м','н','о','п','р','с','т','у','ф','х','ц','ч','ш','щ','ъ','ы','ь','э','ю','я','ў','қ','ғ','ҳ'];
        $lat = ['a','b','v','g','d','e','yo','j','z','i','y','k','l','m','n','o','p','r','s','t','u','f','x','ts','ch','sh','sh','','i','','e','yu','ya',"o'",'q',"g'",'h'];
        $map = array_combine($cyr, $lat);
        foreach ($map as $c => $l) {
            $map[mb_strtoupper($c)] = mb_convert_case($l, MB_CASE_TITLE);
        }
    }
    return strtr($text, $map);
}
