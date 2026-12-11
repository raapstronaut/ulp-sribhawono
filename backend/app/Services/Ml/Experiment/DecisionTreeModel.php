<?php

namespace App\Services\Ml\Experiment;

/**
 * Pohon keputusan CART kecil (Gini, kedalaman maks 3, minimal 25 baris per daun) dengan
 * probabilitas daun Laplace (pos+1)/(n+2). Hiperparameter ditetapkan sebelum melihat data uji
 * dan tidak dicari. Deterministik: kandidat ambang = titik tengah nilai unik yang berurutan;
 * seri gain diputuskan oleh urutan fitur lalu ambang terkecil.
 */
final class DecisionTreeModel
{
    public const MAX_DEPTH = 3;

    public const MIN_LEAF = 25;

    /** @var array<string, mixed> */
    private array $root = [];

    public int $leaves = 0;

    /**
     * @param  array<int, array<int, float>>  $x
     * @param  array<int, int>  $y
     */
    public function fit(array $x, array $y): self
    {
        $this->leaves = 0;
        $this->root = $this->grow($x, $y, array_keys($x), 0);

        return $this;
    }

    /** @param  array<int, float>  $row */
    public function predict(array $row): float
    {
        $node = $this->root;
        while (isset($node['feature'])) {
            $node = $row[$node['feature']] <= $node['threshold'] ? $node['left'] : $node['right'];
        }

        return $node['p'];
    }

    /**
     * Ringkasan struktur (fitur, ambang, ukuran daun) tanpa data baris.
     *
     * @param  array<int, string>  $names
     * @return array<string, mixed>
     */
    public function describe(array $names, ?array $node = null): array
    {
        $node ??= $this->root;
        if (! isset($node['feature'])) {
            return ['leaf_n' => $node['n'], 'leaf_p' => round($node['p'], 4)];
        }

        return [
            'split' => $names[$node['feature']].' <= '.round($node['threshold'], 4),
            'left' => $this->describe($names, $node['left']),
            'right' => $this->describe($names, $node['right']),
        ];
    }

    /**
     * @param  array<int, array<int, float>>  $x
     * @param  array<int, int>  $y
     * @param  array<int, int>  $idx
     * @return array<string, mixed>
     */
    private function grow(array $x, array $y, array $idx, int $depth): array
    {
        $n = count($idx);
        $pos = 0;
        foreach ($idx as $i) {
            $pos += $y[$i];
        }
        $leaf = ['n' => $n, 'p' => ($pos + 1) / ($n + 2)];
        if ($depth >= self::MAX_DEPTH || $n < 2 * self::MIN_LEAF || $pos === 0 || $pos === $n) {
            $this->leaves++;

            return $leaf;
        }

        $parent = self::gini($pos, $n);
        $best = null;
        $features = count($x[$idx[0]]);
        for ($f = 0; $f < $features; $f++) {
            $sorted = $idx;
            usort($sorted, fn (int $a, int $b) => $x[$a][$f] <=> $x[$b][$f] ?: $a <=> $b);
            $leftPos = 0;
            for ($k = 0; $k < $n - 1; $k++) {
                $leftPos += $y[$sorted[$k]];
                $current = $x[$sorted[$k]][$f];
                $next = $x[$sorted[$k + 1]][$f];
                $leftN = $k + 1;
                if ($current === $next || $leftN < self::MIN_LEAF || $n - $leftN < self::MIN_LEAF) {
                    continue;
                }
                $impurity = ($leftN * self::gini($leftPos, $leftN) + ($n - $leftN) * self::gini($pos - $leftPos, $n - $leftN)) / $n;
                $gain = $parent - $impurity;
                if ($gain > 1e-12 && ($best === null || $gain > $best['gain'] + 1e-15)) {
                    $best = ['gain' => $gain, 'feature' => $f, 'threshold' => ($current + $next) / 2];
                }
            }
        }
        if ($best === null) {
            $this->leaves++;

            return $leaf;
        }

        $left = array_values(array_filter($idx, fn (int $i) => $x[$i][$best['feature']] <= $best['threshold']));
        $right = array_values(array_filter($idx, fn (int $i) => $x[$i][$best['feature']] > $best['threshold']));

        return [
            'feature' => $best['feature'],
            'threshold' => $best['threshold'],
            'left' => $this->grow($x, $y, $left, $depth + 1),
            'right' => $this->grow($x, $y, $right, $depth + 1),
        ];
    }

    private static function gini(int $pos, int $n): float
    {
        $p = $pos / $n;

        return 2 * $p * (1 - $p);
    }
}
