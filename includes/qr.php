<?php
/**
 * Pure-PHP QR Code generator (no Composer, no Python, no external service).
 *
 * What it does
 * ------------
 * Turns any text (for example a product URL) into a QR Code, and can draw it
 * as a PNG picture using PHP's built-in GD extension. It works on free shared
 * hosting because it only needs plain PHP 8 + GD.
 *
 * How it works (short version)
 * ----------------------------
 *  1. The text is stored as UTF-8 bytes ("byte mode").
 *  2. The smallest QR version (size 1..40) that can hold the bytes at the
 *     chosen error-correction level (L, M, Q or H) is picked.
 *  3. Reed-Solomon error-correction bytes are added, so the code still scans
 *     when part of it is dirty or damaged, and the blocks are interleaved.
 *  4. The fixed patterns are drawn (three big finder squares, timing lines,
 *     alignment squares, format and version information).
 *  5. The data bits are placed in the zig-zag order defined by the standard.
 *  6. All 8 mask patterns are tried and the one with the lowest "penalty"
 *     score (fewest confusing blocks/stripes) is kept.
 *
 * This is an independent PHP port of the well-known algorithm used by
 * Project Nayuki's MIT-licensed "QR Code generator" library.
 *
 * Public API
 * ----------
 *   qr_matrix(string $text, string $ecc = 'M'): array
 *       Square array of rows; each value is a bool (true = dark module).
 *   qr_png(string $text, int $scale = 8, int $border = 4, string $ecc = 'M',
 *          string $darkHex = '#000000'): string
 *       PNG file bytes. $scale = pixels per module, $border = quiet zone
 *       width in modules (the white margin around the code).
 */

final class ProStockQr
{
    /** Error-correction codewords per block, indexed [level][version]. Level order: L, M, Q, H. */
    private const ECC_CODEWORDS_PER_BLOCK = [
        'L' => [-1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        'M' => [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
        'Q' => [-1, 13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30, 24, 28, 28, 26, 30, 28, 30, 30, 30, 30, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        'H' => [-1, 17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24, 30, 28, 28, 26, 28, 30, 24, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
    ];

    /** Number of error-correction blocks, indexed [level][version]. */
    private const NUM_ERROR_CORRECTION_BLOCKS = [
        'L' => [-1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
        'M' => [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
        'Q' => [-1, 1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12, 17, 16, 18, 21, 20, 23, 23, 25, 27, 29, 34, 34, 35, 38, 40, 43, 45, 48, 51, 53, 56, 59, 62, 65, 68],
        'H' => [-1, 1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18, 16, 19, 21, 25, 25, 25, 34, 30, 32, 35, 37, 40, 42, 45, 48, 51, 54, 57, 60, 63, 66, 70, 74, 77, 81],
    ];

    /** 2-bit value of each level as written into the format information. */
    private const FORMAT_BITS = ['L' => 1, 'M' => 0, 'Q' => 3, 'H' => 2];

    // Penalty weights used when choosing the best mask.
    private const PENALTY_N1 = 3;
    private const PENALTY_N2 = 3;
    private const PENALTY_N3 = 40;
    private const PENALTY_N4 = 10;

    private int $version;
    private int $size;
    private string $ecl;
    /** @var array<int, array<int, bool>> modules[y][x], true = dark */
    private array $modules = [];
    /** @var array<int, array<int, bool>> true where a module belongs to a fixed pattern */
    private array $isFunction = [];

    /** GF(256) exp/log tables for Reed-Solomon (built once). */
    private static array $gfExp = [];
    private static array $gfLog = [];

    /**
     * Build a QR Code for $text.
     *
     * @param string   $text    Text to encode (stored as UTF-8 bytes).
     * @param string   $ecc     Error-correction level: L, M, Q or H.
     * @param int|null $version Force a version 1..40 (null = smallest that fits).
     * @param int|null $mask    Force a mask 0..7 (null = pick best by penalty rules).
     * @return array<int, array<int, bool>> rows of modules, true = dark
     */
    public static function matrix(string $text, string $ecc = 'M', ?int $version = null, ?int $mask = null): array
    {
        $ecc = strtoupper($ecc);
        if (!isset(self::FORMAT_BITS[$ecc])) {
            throw new InvalidArgumentException('QR error-correction level must be L, M, Q or H');
        }
        if ($mask !== null && ($mask < 0 || $mask > 7)) {
            throw new InvalidArgumentException('QR mask must be 0..7');
        }
        $bytes = array_values(unpack('C*', $text) ?: []);
        $len = count($bytes);

        // Pick the version: smallest one whose data capacity fits mode + length + data bits.
        $minVer = $version ?? 1;
        $maxVer = $version ?? 40;
        if ($minVer < 1 || $maxVer > 40) {
            throw new InvalidArgumentException('QR version must be 1..40');
        }
        $chosen = 0;
        for ($v = $minVer; $v <= $maxVer; $v++) {
            $capacityBits = self::numDataCodewords($v, $ecc) * 8;
            $ccBits = $v <= 9 ? 8 : 16; // byte-mode character-count field width
            if ($len < (1 << $ccBits) && 4 + $ccBits + $len * 8 <= $capacityBits) {
                $chosen = $v;
                break;
            }
        }
        if ($chosen === 0) {
            throw new InvalidArgumentException('Text is too long to fit in a QR Code');
        }

        // Build the data bit stream: mode indicator 0100 (byte), length, data bytes.
        $ccBits = $chosen <= 9 ? 8 : 16;
        $bits = [];
        self::appendBits($bits, 0x4, 4);
        self::appendBits($bits, $len, $ccBits);
        foreach ($bytes as $b) {
            self::appendBits($bits, $b, 8);
        }
        $capacityBits = self::numDataCodewords($chosen, $ecc) * 8;
        // Terminator (up to 4 zero bits), then pad to a whole byte.
        self::appendBits($bits, 0, min(4, $capacityBits - count($bits)));
        self::appendBits($bits, 0, (8 - count($bits) % 8) % 8);
        // Pad bytes alternate 0xEC, 0x11 until the capacity is full.
        for ($pad = 0xEC; count($bits) < $capacityBits; $pad ^= 0xEC ^ 0x11) {
            self::appendBits($bits, $pad, 8);
        }
        $dataCodewords = [];
        $n = count($bits);
        for ($i = 0; $i < $n; $i += 8) {
            $byte = 0;
            for ($j = 0; $j < 8; $j++) {
                $byte = ($byte << 1) | $bits[$i + $j];
            }
            $dataCodewords[] = $byte;
        }

        $qr = new self($chosen, $ecc);
        return $qr->build($dataCodewords, $mask);
    }

    /**
     * Render $text as PNG bytes with GD.
     */
    public static function png(string $text, int $scale = 8, int $border = 4, string $ecc = 'M', string $darkHex = '#000000'): string
    {
        if (!function_exists('imagecreate') || !function_exists('imagepng')) {
            throw new RuntimeException('The GD extension (with PNG support) is required for QR images');
        }
        $scale = max(1, min(32, $scale));
        $border = max(0, min(16, $border));
        $matrix = self::matrix($text, $ecc);
        $n = count($matrix);
        $px = ($n + 2 * $border) * $scale;

        $hex = ltrim($darkHex, '#');
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $hex = '000000';
        }
        $img = imagecreate($px, $px); // 2-colour palette image keeps the PNG tiny
        imagecolorallocate($img, 255, 255, 255); // first colour = background
        $dark = imagecolorallocate($img, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));

        for ($y = 0; $y < $n; $y++) {
            $row = $matrix[$y];
            $x = 0;
            while ($x < $n) {
                if (!$row[$x]) {
                    $x++;
                    continue;
                }
                // Draw a horizontal run of dark modules as one rectangle (fewer GD calls).
                $start = $x;
                while ($x < $n && $row[$x]) {
                    $x++;
                }
                $x0 = ($start + $border) * $scale;
                $y0 = ($y + $border) * $scale;
                imagefilledrectangle($img, $x0, $y0, ($x + $border) * $scale - 1, $y0 + $scale - 1, $dark);
            }
        }

        ob_start();
        imagepng($img, null, 9);
        $png = (string) ob_get_clean();
        if (PHP_VERSION_ID < 80000) {
            imagedestroy($img);
        }
        return $png;
    }

    // ------------------------------------------------------------------
    // Internal construction
    // ------------------------------------------------------------------

    private function __construct(int $version, string $ecl)
    {
        $this->version = $version;
        $this->ecl = $ecl;
        $this->size = $version * 4 + 17;
        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->isFunction = array_fill(0, $this->size, $row);
    }

    /** @param int[] $dataCodewords */
    private function build(array $dataCodewords, ?int $mask): array
    {
        $this->drawFunctionPatterns();
        $allCodewords = $this->addEccAndInterleave($dataCodewords);
        $this->drawCodewords($allCodewords);

        if ($mask === null) {
            $minPenalty = PHP_INT_MAX;
            $mask = 0;
            for ($m = 0; $m < 8; $m++) {
                $this->applyMask($m);
                $this->drawFormatBits($m);
                $penalty = $this->penaltyScore();
                if ($penalty < $minPenalty) {
                    $mask = $m;
                    $minPenalty = $penalty;
                }
                $this->applyMask($m); // XOR again = undo
            }
        }
        $this->applyMask($mask);
        $this->drawFormatBits($mask);
        return $this->modules;
    }

    private function drawFunctionPatterns(): void
    {
        $size = $this->size;
        // Timing patterns (alternating line on row 6 and column 6).
        for ($i = 0; $i < $size; $i++) {
            $this->setFunctionModule(6, $i, $i % 2 === 0);
            $this->setFunctionModule($i, 6, $i % 2 === 0);
        }
        // Three finder patterns (with their white separators).
        $this->drawFinderPattern(3, 3);
        $this->drawFinderPattern($size - 4, 3);
        $this->drawFinderPattern(3, $size - 4);

        // Alignment patterns (skip the three corners that hold finders).
        $pos = $this->alignmentPatternPositions();
        $num = count($pos);
        for ($i = 0; $i < $num; $i++) {
            for ($j = 0; $j < $num; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $num - 1) || ($i === $num - 1 && $j === 0)) {
                    continue;
                }
                $this->drawAlignmentPattern($pos[$i], $pos[$j]);
            }
        }
        // Reserve format area with dummy bits (overwritten later) and draw version info.
        $this->drawFormatBits(0);
        $this->drawVersion();
    }

    private function drawFormatBits(int $mask): void
    {
        $data = (self::FORMAT_BITS[$this->ecl] << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412; // 15 bits

        // First copy (around the top-left finder).
        for ($i = 0; $i <= 5; $i++) {
            $this->setFunctionModule(8, $i, self::getBit($bits, $i));
        }
        $this->setFunctionModule(8, 7, self::getBit($bits, 6));
        $this->setFunctionModule(8, 8, self::getBit($bits, 7));
        $this->setFunctionModule(7, 8, self::getBit($bits, 8));
        for ($i = 9; $i < 15; $i++) {
            $this->setFunctionModule(14 - $i, 8, self::getBit($bits, $i));
        }
        // Second copy (split between top-right and bottom-left).
        $size = $this->size;
        for ($i = 0; $i < 8; $i++) {
            $this->setFunctionModule($size - 1 - $i, 8, self::getBit($bits, $i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFunctionModule(8, $size - 15 + $i, self::getBit($bits, $i));
        }
        $this->setFunctionModule(8, $size - 8, true); // the "dark module", always dark
    }

    private function drawVersion(): void
    {
        if ($this->version < 7) {
            return;
        }
        $rem = $this->version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        $bits = ($this->version << 12) | $rem; // 18 bits
        for ($i = 0; $i < 18; $i++) {
            $bit = self::getBit($bits, $i);
            $a = $this->size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $this->setFunctionModule($a, $b, $bit);
            $this->setFunctionModule($b, $a, $bit);
        }
    }

    private function drawFinderPattern(int $x, int $y): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $dist = max(abs($dx), abs($dy));
                $xx = $x + $dx;
                $yy = $y + $dy;
                if ($xx >= 0 && $xx < $this->size && $yy >= 0 && $yy < $this->size) {
                    $this->setFunctionModule($xx, $yy, $dist !== 2 && $dist !== 4);
                }
            }
        }
    }

    private function drawAlignmentPattern(int $x, int $y): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $this->setFunctionModule($x + $dx, $y + $dy, max(abs($dx), abs($dy)) !== 1);
            }
        }
    }

    private function setFunctionModule(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    /** @return int[] centre coordinates of alignment patterns, ascending */
    private function alignmentPatternPositions(): array
    {
        if ($this->version === 1) {
            return [];
        }
        $numAlign = intdiv($this->version, 7) + 2;
        $step = intdiv($this->version * 8 + $numAlign * 3 + 5, $numAlign * 4 - 4) * 2;
        $result = [6];
        for ($i = $numAlign - 2; $i >= 0; $i--) {
            $result[] = $this->size - 7 - $i * $step;
        }
        return $result;
    }

    /**
     * Split data into blocks, add Reed-Solomon ECC to each, and interleave.
     *
     * @param int[] $data
     * @return int[]
     */
    private function addEccAndInterleave(array $data): array
    {
        $ver = $this->version;
        $numBlocks = self::NUM_ERROR_CORRECTION_BLOCKS[$this->ecl][$ver];
        $blockEccLen = self::ECC_CODEWORDS_PER_BLOCK[$this->ecl][$ver];
        $rawCodewords = intdiv(self::numRawDataModules($ver), 8);
        $numShortBlocks = $numBlocks - $rawCodewords % $numBlocks;
        $shortBlockLen = intdiv($rawCodewords, $numBlocks);

        $divisor = self::rsDivisor($blockEccLen);
        $blocks = [];
        $k = 0;
        for ($i = 0; $i < $numBlocks; $i++) {
            $datLen = $shortBlockLen - $blockEccLen + ($i < $numShortBlocks ? 0 : 1);
            $dat = array_slice($data, $k, $datLen);
            $k += $datLen;
            $ecc = self::rsRemainder($dat, $divisor);
            if ($i < $numShortBlocks) {
                $dat[] = 0; // placeholder so all blocks have equal length
            }
            $blocks[] = array_merge($dat, $ecc);
        }

        $result = [];
        $blockLen = count($blocks[0]);
        for ($i = 0; $i < $blockLen; $i++) {
            foreach ($blocks as $j => $block) {
                if ($i !== $shortBlockLen - $blockEccLen || $j >= $numShortBlocks) {
                    $result[] = $block[$i];
                }
            }
        }
        return $result;
    }

    /** Place codeword bits in the zig-zag pattern, skipping function modules. */
    private function drawCodewords(array $data): void
    {
        $size = $this->size;
        $totalBits = count($data) * 8;
        $i = 0;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5; // skip the vertical timing column
            }
            $upward = (($right + 1) & 2) === 0;
            for ($vert = 0; $vert < $size; $vert++) {
                $y = $upward ? $size - 1 - $vert : $vert;
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    if (!$this->isFunction[$y][$x] && $i < $totalBits) {
                        $this->modules[$y][$x] = (($data[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    /** XOR the data area with mask pattern $mask (calling twice undoes it). */
    private function applyMask(int $mask): void
    {
        $size = $this->size;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($this->isFunction[$y][$x]) {
                    continue;
                }
                switch ($mask) {
                    case 0: $invert = ($x + $y) % 2 === 0; break;
                    case 1: $invert = $y % 2 === 0; break;
                    case 2: $invert = $x % 3 === 0; break;
                    case 3: $invert = ($x + $y) % 3 === 0; break;
                    case 4: $invert = (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0; break;
                    case 5: $invert = ($x * $y) % 2 + ($x * $y) % 3 === 0; break;
                    case 6: $invert = (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0; break;
                    default: $invert = (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0; break;
                }
                if ($invert) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    /** Standard QR penalty score: lower means easier for scanners. */
    private function penaltyScore(): int
    {
        $size = $this->size;
        $m = $this->modules;
        $result = 0;

        // Rule 1 + 3 on rows.
        for ($y = 0; $y < $size; $y++) {
            $runColor = false;
            $runLen = 0;
            $history = [0, 0, 0, 0, 0, 0, 0];
            for ($x = 0; $x < $size; $x++) {
                if ($m[$y][$x] === $runColor) {
                    $runLen++;
                    if ($runLen === 5) {
                        $result += self::PENALTY_N1;
                    } elseif ($runLen > 5) {
                        $result++;
                    }
                } else {
                    $this->finderPenaltyAddHistory($runLen, $history);
                    if (!$runColor) {
                        $result += $this->finderPenaltyCountPatterns($history) * self::PENALTY_N3;
                    }
                    $runColor = $m[$y][$x];
                    $runLen = 1;
                }
            }
            $result += $this->finderPenaltyTerminateAndCount($runColor, $runLen, $history) * self::PENALTY_N3;
        }
        // Rule 1 + 3 on columns.
        for ($x = 0; $x < $size; $x++) {
            $runColor = false;
            $runLen = 0;
            $history = [0, 0, 0, 0, 0, 0, 0];
            for ($y = 0; $y < $size; $y++) {
                if ($m[$y][$x] === $runColor) {
                    $runLen++;
                    if ($runLen === 5) {
                        $result += self::PENALTY_N1;
                    } elseif ($runLen > 5) {
                        $result++;
                    }
                } else {
                    $this->finderPenaltyAddHistory($runLen, $history);
                    if (!$runColor) {
                        $result += $this->finderPenaltyCountPatterns($history) * self::PENALTY_N3;
                    }
                    $runColor = $m[$y][$x];
                    $runLen = 1;
                }
            }
            $result += $this->finderPenaltyTerminateAndCount($runColor, $runLen, $history) * self::PENALTY_N3;
        }
        // Rule 2: 2x2 blocks of one colour.
        for ($y = 0; $y < $size - 1; $y++) {
            for ($x = 0; $x < $size - 1; $x++) {
                $c = $m[$y][$x];
                if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) {
                    $result += self::PENALTY_N2;
                }
            }
        }
        // Rule 4: balance of dark and light modules.
        $dark = 0;
        foreach ($m as $row) {
            foreach ($row as $v) {
                if ($v) {
                    $dark++;
                }
            }
        }
        $total = $size * $size;
        $k = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        $result += $k * self::PENALTY_N4;
        return $result;
    }

    private function finderPenaltyCountPatterns(array $h): int
    {
        $n = $h[1];
        $core = $n > 0 && $h[2] === $n && $h[3] === $n * 3 && $h[4] === $n && $h[5] === $n;
        return ($core && $h[0] >= $n * 4 && $h[6] >= $n ? 1 : 0)
             + ($core && $h[6] >= $n * 4 && $h[0] >= $n ? 1 : 0);
    }

    private function finderPenaltyTerminateAndCount(bool $currentRunColor, int $currentRunLength, array &$h): int
    {
        if ($currentRunColor) {
            $this->finderPenaltyAddHistory($currentRunLength, $h);
            $currentRunLength = 0;
        }
        $currentRunLength += $this->size; // light border after the last run
        $this->finderPenaltyAddHistory($currentRunLength, $h);
        return $this->finderPenaltyCountPatterns($h);
    }

    private function finderPenaltyAddHistory(int $runLen, array &$h): void
    {
        if ($h[0] === 0) {
            $runLen += $this->size; // light border before the first run
        }
        array_pop($h);
        array_unshift($h, $runLen);
    }

    // ------------------------------------------------------------------
    // Static helpers
    // ------------------------------------------------------------------

    private static function appendBits(array &$bits, int $val, int $len): void
    {
        for ($i = $len - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    }

    private static function getBit(int $x, int $i): bool
    {
        return (($x >> $i) & 1) !== 0;
    }

    /** Number of modules available for data + ECC bits in a version. */
    private static function numRawDataModules(int $ver): int
    {
        $result = (16 * $ver + 128) * $ver + 64;
        if ($ver >= 2) {
            $numAlign = intdiv($ver, 7) + 2;
            $result -= (25 * $numAlign - 10) * $numAlign - 55;
            if ($ver >= 7) {
                $result -= 36;
            }
        }
        return $result;
    }

    private static function numDataCodewords(int $ver, string $ecl): int
    {
        return intdiv(self::numRawDataModules($ver), 8)
            - self::ECC_CODEWORDS_PER_BLOCK[$ecl][$ver] * self::NUM_ERROR_CORRECTION_BLOCKS[$ecl][$ver];
    }

    private static function gfInit(): void
    {
        if (self::$gfExp) {
            return;
        }
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            self::$gfExp[$i] = $x;
            self::$gfLog[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            self::$gfExp[$i] = self::$gfExp[$i - 255];
        }
    }

    private static function gfMul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        return self::$gfExp[self::$gfLog[$a] + self::$gfLog[$b]];
    }

    /** Reed-Solomon generator polynomial of the given degree (leading 1 omitted). */
    private static function rsDivisor(int $degree): array
    {
        self::gfInit();
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::gfMul($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::gfMul($root, 0x02);
        }
        return $result;
    }

    /** Reed-Solomon remainder of $data divided by $divisor = the ECC bytes. */
    private static function rsRemainder(array $data, array $divisor): array
    {
        $degree = count($divisor);
        $result = array_fill(0, $degree, 0);
        foreach ($data as $b) {
            $factor = $b ^ $result[0];
            array_shift($result);
            $result[] = 0;
            if ($factor !== 0) {
                for ($i = 0; $i < $degree; $i++) {
                    $result[$i] ^= self::gfMul($divisor[$i], $factor);
                }
            }
        }
        return $result;
    }
}

if (!function_exists('qr_matrix')) {
    /**
     * QR Code for $text as rows of bools (true = dark). $ecc: L, M, Q or H.
     *
     * @return array<int, array<int, bool>>
     */
    function qr_matrix(string $text, string $ecc = 'M'): array
    {
        return ProStockQr::matrix($text, $ecc);
    }
}

if (!function_exists('qr_png')) {
    /**
     * QR Code for $text as PNG bytes. $scale = pixels per module,
     * $border = quiet-zone width in modules, $darkHex = colour of dark modules.
     */
    function qr_png(string $text, int $scale = 8, int $border = 4, string $ecc = 'M', string $darkHex = '#000000'): string
    {
        return ProStockQr::png($text, $scale, $border, $ecc, $darkHex);
    }
}
