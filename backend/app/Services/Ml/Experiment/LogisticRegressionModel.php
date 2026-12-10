<?php

namespace App\Services\Ml\Experiment;

/**
 * Regresi logistik L2 (setara penalti sklearn C=1: 0,5·||w||² ditambah log-loss total, intersep
 * tidak dipenalti), diselesaikan dengan Newton–Raphson. Standarisasi (mean/simpangan baku)
 * dihitung dari data latih saja. Deterministik: tidak ada komponen acak.
 */
final class LogisticRegressionModel
{
    public const C = 1.0;

    public const MAX_ITERATIONS = 100;

    public const TOLERANCE = 1e-10;

    /** @var array<int, float> */
    private array $mean = [];

    /** @var array<int, float> */
    private array $scale = [];

    /** @var array<int, float> intersep di indeks 0 */
    private array $weights = [];

    public int $iterations = 0;

    public bool $converged = false;

    /**
     * @param  array<int, array<int, float>>  $x
     * @param  array<int, int>  $y
     */
    public function fit(array $x, array $y): self
    {
        $d = count($x[0]);
        $n = count($x);
        for ($j = 0; $j < $d; $j++) {
            $column = array_column($x, $j);
            $mean = array_sum($column) / $n;
            $variance = array_sum(array_map(fn (float $v) => ($v - $mean) ** 2, $column)) / $n;
            $this->mean[$j] = $mean;
            // Kolom konstan di latih: tidak diskalakan (nilainya menjadi 0 setelah dikurangi mean).
            $this->scale[$j] = $variance > 0 ? sqrt($variance) : 1.0;
        }
        $z = array_map(fn (array $row) => $this->design($row), $x);
        $w = array_fill(0, $d + 1, 0.0);

        for ($iteration = 1; $iteration <= self::MAX_ITERATIONS; $iteration++) {
            $gradient = array_fill(0, $d + 1, 0.0);
            $hessian = array_fill(0, $d + 1, array_fill(0, $d + 1, 0.0));
            foreach ($z as $i => $row) {
                $p = self::sigmoid(self::dot($w, $row));
                $residual = $p - $y[$i];
                $weight = $p * (1 - $p);
                for ($a = 0; $a <= $d; $a++) {
                    $gradient[$a] += $residual * $row[$a];
                    for ($b = $a; $b <= $d; $b++) {
                        $hessian[$a][$b] += $weight * $row[$a] * $row[$b];
                    }
                }
            }
            for ($a = 0; $a <= $d; $a++) {
                for ($b = 0; $b < $a; $b++) {
                    $hessian[$a][$b] = $hessian[$b][$a];
                }
                if ($a > 0) {
                    $gradient[$a] += $w[$a] / self::C;
                    $hessian[$a][$a] += 1 / self::C;
                }
            }
            $step = self::solve($hessian, $gradient);
            $largest = 0.0;
            foreach ($step as $a => $delta) {
                $w[$a] -= $delta;
                $largest = max($largest, abs($delta));
            }
            $this->iterations = $iteration;
            if ($largest < self::TOLERANCE) {
                $this->converged = true;
                break;
            }
        }
        $this->weights = $w;

        return $this;
    }

    /** @param  array<int, float>  $row */
    public function predict(array $row): float
    {
        return self::sigmoid(self::dot($this->weights, $this->design($row)));
    }

    /**
     * Parameter yang dipelajari (standarisasi + bobot) untuk artefak model riset.
     *
     * @return array{mean: array<int, float>, scale: array<int, float>, weights: array<int, float>, iterations: int, converged: bool}
     */
    public function export(): array
    {
        return ['mean' => $this->mean, 'scale' => $this->scale, 'weights' => $this->weights, 'iterations' => $this->iterations, 'converged' => $this->converged];
    }

    /** @param  array{mean: array<int, float|int>, scale: array<int, float|int>, weights: array<int, float|int>}  $state */
    public static function fromExport(array $state): self
    {
        $d = count($state['mean']);
        if ($d === 0 || count($state['scale']) !== $d || count($state['weights']) !== $d + 1) {
            throw new InvalidDatasetException('Parameter regresi logistik tidak lengkap.');
        }
        $model = new self;
        $model->mean = array_map('floatval', array_values($state['mean']));
        $model->scale = array_map('floatval', array_values($state['scale']));
        $model->weights = array_map('floatval', array_values($state['weights']));
        foreach ($model->scale as $scale) {
            if (! is_finite($scale) || $scale <= 0) {
                throw new InvalidDatasetException('Skala standarisasi tidak sah.');
            }
        }

        return $model;
    }

    /** @return array<int, float> */
    public function weights(): array
    {
        return $this->weights;
    }

    /**
     * @param  array<int, float>  $row
     * @return array<int, float>
     */
    private function design(array $row): array
    {
        $out = [1.0];
        foreach ($row as $j => $value) {
            $out[] = ($value - $this->mean[$j]) / $this->scale[$j];
        }

        return $out;
    }

    private static function sigmoid(float $t): float
    {
        return $t >= 0 ? 1 / (1 + exp(-$t)) : exp($t) / (1 + exp($t));
    }

    /**
     * @param  array<int, float>  $a
     * @param  array<int, float>  $b
     */
    private static function dot(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $i => $v) {
            $sum += $v * $b[$i];
        }

        return $sum;
    }

    /**
     * Eliminasi Gauss dengan pivot parsial. Hessian + penalti L2 definit positif untuk koefisien;
     * matriks singular berarti data latih tidak layak → fail-closed.
     *
     * @param  array<int, array<int, float>>  $a
     * @param  array<int, float>  $b
     * @return array<int, float>
     */
    private static function solve(array $a, array $b): array
    {
        $n = count($b);
        for ($i = 0; $i < $n; $i++) {
            $a[$i][] = $b[$i];
        }
        for ($col = 0; $col < $n; $col++) {
            $pivot = $col;
            for ($r = $col + 1; $r < $n; $r++) {
                if (abs($a[$r][$col]) > abs($a[$pivot][$col])) {
                    $pivot = $r;
                }
            }
            if (abs($a[$pivot][$col]) < 1e-12) {
                throw new InvalidDatasetException('Regresi logistik: matriks Hessian singular (data latih tidak layak).');
            }
            [$a[$col], $a[$pivot]] = [$a[$pivot], $a[$col]];
            for ($r = $col + 1; $r < $n; $r++) {
                $factor = $a[$r][$col] / $a[$col][$col];
                for ($c = $col; $c <= $n; $c++) {
                    $a[$r][$c] -= $factor * $a[$col][$c];
                }
            }
        }
        $x = array_fill(0, $n, 0.0);
        for ($r = $n - 1; $r >= 0; $r--) {
            $sum = $a[$r][$n];
            for ($c = $r + 1; $c < $n; $c++) {
                $sum -= $a[$r][$c] * $x[$c];
            }
            $x[$r] = $sum / $a[$r][$r];
        }

        return $x;
    }
}
