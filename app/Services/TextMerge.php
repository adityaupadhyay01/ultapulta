<?php

namespace App\Services;

/**
 * Line-based diff and three-way merge for text files (no dependencies).
 *
 * - hunks($a, $b): where $b differs from $a, as [aStart, aEnd, bStart, bEnd]
 *   (lines $a[aStart..aEnd) were replaced by $b[bStart..bEnd)).
 * - merge3($base, $theirs, $mine): combines both sets of changes made to $base.
 *   Changes to different parts merge automatically; changes to the same or
 *   adjacent lines become a conflict block:
 *
 *       <<<<<<< theirs label
 *       their lines
 *       =======
 *       my lines
 *       >>>>>>> my label
 *
 * Common leading/trailing lines are trimmed first, so typical edits are cheap.
 * The LCS table for the remaining middle is capped (MAX_LCS_CELLS); beyond that
 * the whole middle is treated as one changed block, which is always correct,
 * just less precise.
 */
class TextMerge
{
    const MARK_THEIRS = '<<<<<<<';
    const MARK_SPLIT = '=======';
    const MARK_MINE = '>>>>>>>';
    const MAX_LCS_CELLS = 400000;

    /**
     * Split text into lines (without line endings). "" has no lines.
     *
     * @param string $text
     * @return string[]
     */
    public static function lines($text)
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string)$text);
        if ($text === '') {
            return [];
        }
        if (substr($text, -1) === "\n") {
            $text = substr($text, 0, -1);
        }
        return explode("\n", $text);
    }

    /**
     * The line ending a text mostly uses: "
" when more lines end in CRLF than in LF, else "
".
     *
     * @param string $text
     * @return string
     */
    public static function lineEnding($text)
    {
        $text = (string)$text;
        $crlf = substr_count($text, "
");
        $lf = substr_count($text, "
") - $crlf;
        return $crlf > $lf ? "
" : "
";
    }

    /**
     * Convert all line endings of a text to $eol ("
" or "
").
     *
     * @param string $text
     * @param string $eol
     * @return string
     */
    public static function withLineEnding($text, $eol)
    {
        $text = str_replace(["
", ""], "
", (string)$text);
        return $eol === "
" ? str_replace("
", "
", $text) : $text;
    }

    /**
     * @param string $text
     * @return bool
     */
    public static function endsWithNewline($text)
    {
        $text = (string)$text;
        return $text !== '' && (substr($text, -1) === "\n" || substr($text, -1) === "\r");
    }

    /**
     * Changed regions between two line arrays.
     *
     * @param string[] $a
     * @param string[] $b
     * @return array[] List of [aStart, aEnd, bStart, bEnd]
     */
    public static function hunks(array $a, array $b)
    {
        $n = count($a);
        $m = count($b);

        $pre = 0;
        while ($pre < $n && $pre < $m && $a[$pre] === $b[$pre]) {
            $pre++;
        }
        $suf = 0;
        while ($suf < $n - $pre && $suf < $m - $pre && $a[$n - 1 - $suf] === $b[$m - 1 - $suf]) {
            $suf++;
        }

        $aMid = array_slice($a, $pre, $n - $pre - $suf);
        $bMid = array_slice($b, $pre, $m - $pre - $suf);
        if (empty($aMid) && empty($bMid)) {
            return [];
        }

        $pairs = self::lcsPairs($aMid, $bMid);
        if ($pairs === null) {
            return [[$pre, $n - $suf, $pre, $m - $suf]];
        }

        $hunks = [];
        $ai = 0;
        $bi = 0;
        foreach ($pairs as $pair) {
            list($i, $j) = $pair;
            if ($i > $ai || $j > $bi) {
                $hunks[] = [$pre + $ai, $pre + $i, $pre + $bi, $pre + $j];
            }
            $ai = $i + 1;
            $bi = $j + 1;
        }
        if ($ai < count($aMid) || $bi < count($bMid)) {
            $hunks[] = [$pre + $ai, $pre + count($aMid), $pre + $bi, $pre + count($bMid)];
        }

        return $hunks;
    }

    /**
     * Matching line positions of a longest common subsequence.
     *
     * @param string[] $a
     * @param string[] $b
     * @return array[]|null List of [i, j], or null if the table would be too large
     */
    private static function lcsPairs(array $a, array $b)
    {
        $n = count($a);
        $m = count($b);
        if ($n === 0 || $m === 0) {
            return [];
        }
        if (($n + 1) * ($m + 1) > self::MAX_LCS_CELLS) {
            return null;
        }

        $lengths = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lengths[$i][$j] = ($a[$i] === $b[$j])
                    ? $lengths[$i + 1][$j + 1] + 1
                    : max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
            }
        }

        $pairs = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $pairs[] = [$i, $j];
                $i++;
                $j++;
            } elseif ($lengths[$i + 1][$j] >= $lengths[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }
        return $pairs;
    }

    /**
     * Three-way merge.
     *
     * @param string $base        The version both sides started from
     * @param string $theirs      The other person's version
     * @param string $mine        This user's version
     * @param string $theirsLabel Shown after <<<<<<<
     * @param string $mineLabel   Shown after >>>>>>>
     * @return array{text: string, conflicts: int}
     */
    public static function merge3($base, $theirs, $mine, $theirsLabel = 'theirs', $mineLabel = 'yours')
    {
        $B = self::lines($base);
        $T = self::lines($theirs);
        $M = self::lines($mine);
        $hT = self::hunks($B, $T);
        $hM = self::hunks($B, $M);

        $out = [];
        $conflicts = 0;
        $pos = 0;
        $it = 0;
        $im = 0;
        $nT = count($hT);
        $nM = count($hM);

        while ($it < $nT || $im < $nM) {
            // Start a group with the earliest remaining change
            $takeT = $im >= $nM || ($it < $nT && $hT[$it][0] <= $hM[$im][0]);
            $start = $takeT ? $hT[$it][0] : $hM[$im][0];
            $end = $start;
            $groupT = [];
            $groupM = [];

            // Pull in every change that overlaps or touches the group
            $grew = true;
            while ($grew) {
                $grew = false;
                while ($it < $nT && $hT[$it][0] <= $end) {
                    $groupT[] = $hT[$it];
                    $end = max($end, $hT[$it][1]);
                    $it++;
                    $grew = true;
                }
                while ($im < $nM && $hM[$im][0] <= $end) {
                    $groupM[] = $hM[$im];
                    $end = max($end, $hM[$im][1]);
                    $im++;
                    $grew = true;
                }
            }

            for ($k = $pos; $k < $start; $k++) {
                $out[] = $B[$k];
            }

            if (empty($groupM)) {
                $out = array_merge($out, self::region($B, $T, $groupT, $start, $end));
            } elseif (empty($groupT)) {
                $out = array_merge($out, self::region($B, $M, $groupM, $start, $end));
            } else {
                $tLines = self::region($B, $T, $groupT, $start, $end);
                $mLines = self::region($B, $M, $groupM, $start, $end);
                if ($tLines === $mLines) {
                    $out = array_merge($out, $tLines); // both made the same change
                } else {
                    $conflicts++;
                    $out[] = self::MARK_THEIRS . ' ' . $theirsLabel;
                    $out = array_merge($out, $tLines);
                    $out[] = self::MARK_SPLIT;
                    $out = array_merge($out, $mLines);
                    $out[] = self::MARK_MINE . ' ' . $mineLabel;
                }
            }

            $pos = $end;
        }

        for ($k = $pos; $k < count($B); $k++) {
            $out[] = $B[$k];
        }

        $text = implode("\n", $out);
        if (!empty($out) && (self::endsWithNewline($theirs) || self::endsWithNewline($mine))) {
            $text .= "\n";
        }

        return ['text' => $text, 'conflicts' => $conflicts];
    }

    /**
     * Base lines [start, end) with one side's changes applied.
     *
     * @param string[] $base
     * @param string[] $side
     * @param array[]  $hunks Hunks of $side against $base inside [start, end)
     * @param int      $start
     * @param int      $end
     * @return string[]
     */
    private static function region(array $base, array $side, array $hunks, $start, $end)
    {
        $lines = [];
        $pos = $start;
        foreach ($hunks as $h) {
            for ($k = $pos; $k < $h[0]; $k++) {
                $lines[] = $base[$k];
            }
            for ($k = $h[2]; $k < $h[3]; $k++) {
                $lines[] = $side[$k];
            }
            $pos = $h[1];
        }
        for ($k = $pos; $k < $end; $k++) {
            $lines[] = $base[$k];
        }
        return $lines;
    }

    /**
     * Whether text still contains unresolved conflict markers.
     *
     * @param string $text
     * @return bool
     */
    public static function hasConflictMarkers($text)
    {
        foreach (self::lines($text) as $line) {
            if (strpos($line, self::MARK_THEIRS) === 0 || strpos($line, self::MARK_MINE) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Rows for a unified diff display of $old -> $new with a few lines of context.
     *
     * @param string $old
     * @param string $new
     * @param int    $context
     * @param int    $maxRows
     * @return array{rows: array, truncated: bool, changes: int}
     *         row: ['type' => ' '|'-'|'+'|'gap', 'text' => string, 'old' => int|null, 'new' => int|null]
     */
    public static function diffRows($old, $new, $context = 3, $maxRows = 1500)
    {
        $A = self::lines($old);
        $Bn = self::lines($new);
        $hunks = self::hunks($A, $Bn);
        $rows = [];
        $ai = 0;
        $n = count($A);

        foreach ($hunks as $index => $h) {
            list($as, $ae, $bs, $be) = $h;
            $ctxStart = max($ai, $as - $context);
            if ($ctxStart > $ai) {
                $rows[] = ['type' => 'gap', 'text' => '', 'old' => null, 'new' => null];
            }
            for ($k = $ctxStart; $k < $as; $k++) {
                $rows[] = ['type' => ' ', 'text' => $A[$k], 'old' => $k + 1, 'new' => $k - $as + $bs + 1];
            }
            for ($k = $as; $k < $ae; $k++) {
                $rows[] = ['type' => '-', 'text' => $A[$k], 'old' => $k + 1, 'new' => null];
            }
            for ($k = $bs; $k < $be; $k++) {
                $rows[] = ['type' => '+', 'text' => $Bn[$k], 'old' => null, 'new' => $k + 1];
            }
            $nextStart = isset($hunks[$index + 1]) ? $hunks[$index + 1][0] : $n;
            $ctxEnd = min($nextStart, $ae + $context);
            for ($k = $ae; $k < $ctxEnd; $k++) {
                $rows[] = ['type' => ' ', 'text' => $A[$k], 'old' => $k + 1, 'new' => $k - $ae + $be + 1];
            }
            $ai = $ctxEnd;

            if (count($rows) > $maxRows) {
                return ['rows' => array_slice($rows, 0, $maxRows), 'truncated' => true, 'changes' => count($hunks)];
            }
        }
        if (!empty($hunks) && $ai < $n) {
            $rows[] = ['type' => 'gap', 'text' => '', 'old' => null, 'new' => null];
        }

        return ['rows' => $rows, 'truncated' => false, 'changes' => count($hunks)];
    }
}
