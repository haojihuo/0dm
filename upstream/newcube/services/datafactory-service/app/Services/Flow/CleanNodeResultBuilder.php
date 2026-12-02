<?php

namespace App\Services\Flow;

/**
 * 清洗节点：在内存中对上游预览结果应用字段裁剪/重命名/类型转换、公式列与条件筛选。
 */
final class CleanNodeResultBuilder
{
    public function __construct(
        private readonly CleanNodeConfigNormalizer $normalizer = new CleanNodeConfigNormalizer,
        private readonly CleanFilterEvaluator $filterEval = new CleanFilterEvaluator,
        private readonly CleanFormulaEvaluator $formulaEval = new CleanFormulaEvaluator,
        private readonly CleanTypeCaster $caster = new CleanTypeCaster,
    ) {}

    /**
     * @param  list<string>  $upstreamColumns
     * @param  list<array<string, mixed>>  $upstreamRows
     * @param  array<string, mixed>  $rawConfig
     * @param  array<string, string>  $labels  upstream key => display label
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, cast_warnings: list<array{column: string, type: string, failed: int, total: int, message: string}>}
     */
    public function build(
        array $upstreamColumns,
        array $upstreamRows,
        array $rawConfig,
        array $labels = [],
        string $nodeName = '',
        string $nodeId = '',
    ): array {
        $norm = $this->normalizer->normalize($rawConfig);
        $referenceValidator = new CleanFormulaReferenceValidator;
        $referenceErrors = $referenceValidator->collectForCleanConfig(
            $rawConfig,
            $upstreamColumns,
            $labels,
            $nodeName,
            $nodeId,
        );
        if ($referenceErrors !== []) {
            throw new FormulaReferenceException($referenceValidator->firstMessage($referenceErrors), $referenceErrors);
        }
        if ($this->normalizer->isPassthrough($norm)) {
            return [
                'columns' => $upstreamColumns,
                'rows' => $upstreamRows,
                'cast_warnings' => [],
            ];
        }

        $enabledSelected = [];
        foreach ($norm['selected_fields'] as $f) {
            if ($f['enabled'] ?? true) {
                $enabledSelected[] = $f;
            }
        }
        $hasFormulas = $norm['formula_fields'] !== [];
        $filterOnly = $enabledSelected === [] && ! $hasFormulas;
        $outputItems = $this->normalizer->orderedOutputItems($norm);

        $outCols = [];
        if ($filterOnly) {
            $outCols = $upstreamColumns;
        } else {
            foreach ($outputItems as $it) {
                $outCols[] = (string) $it['field']['name'];
            }
        }

        $outRows = [];
        /** @var array<string, array{type: string, failed: int, total: int}> $castStats */
        $castStats = [];
        foreach ($upstreamRows as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (! $this->filterEval->matches($row, $norm['filters'])) {
                continue;
            }
            if ($filterOnly) {
                $line = [];
                foreach ($upstreamColumns as $c) {
                    $line[$c] = $row[$c] ?? null;
                }
                $outRows[] = $line;

                continue;
            }
            $line = [];
            $referenceKeys = array_values(array_filter(array_map(static fn ($key) => trim((string) $key), $upstreamColumns)));
            foreach ($outputItems as $it) {
                if ($it['kind'] === 'source') {
                    $f = $it['field'];
                    $name = (string) $f['name'];
                    $rawVal = $this->pickCell($row, (string) $f['source_column'], (string) $f['field_code']);
                    $casted = $this->caster->cast($rawVal, (string) $f['type']);
                    $line[$name] = $casted;
                    $this->noteCast($castStats, $name, (string) $f['type'], $rawVal, $casted);
                    if ($name !== '') {
                        $referenceKeys[] = $name;
                    }

                    continue;
                }
                $ff = $it['field'];
                $kind = strtolower(trim((string) ($ff['calc_kind'] ?? 'formula')));
                if ($kind === 'rank' || $kind === 'cumulative') {
                    continue;
                }
                $fn = (string) $ff['name'];
                $type = (string) $ff['type'];
                $formulaCtx = array_merge($row, $line);
                $expression = $referenceValidator->rewriteExpression((string) ($ff['expression'] ?? ''), $referenceKeys, $labels);
                $ev = $this->formulaEval->evaluate($expression, $formulaCtx, $type);
                if ($ev === null || $ev === '') {
                    $dv = trim((string) ($ff['default_value'] ?? ''));
                    if ($dv !== '') {
                        $ev = $dv;
                    }
                }
                $casted = $this->caster->cast($ev, $type);
                $line[$fn] = $casted;
                $this->noteCast($castStats, $fn, $type, $ev, $casted);
                if (trim($fn) !== '') {
                    $referenceKeys[] = trim($fn);
                }
            }
            $outRows[] = $line;
        }

        (new CleanDerivedColumnApplier)->apply($outRows, $norm['formula_fields']);

        return [
            'columns' => $outCols,
            'rows' => $outRows,
            'cast_warnings' => $this->castWarnings($castStats),
        ];
    }

    /**
     * @param  array<string, array{type: string, failed: int, total: int}>  $castStats
     */
    private function noteCast(array &$castStats, string $name, string $type, mixed $raw, mixed $casted): void
    {
        $name = trim($name);
        if ($name === '') {
            return;
        }
        if (! isset($castStats[$name])) {
            $castStats[$name] = ['type' => $type, 'failed' => 0, 'total' => 0];
        }
        $castStats[$name]['total']++;
        if ($this->caster->isCastFailure($raw, $casted)) {
            $castStats[$name]['failed']++;
        }
    }

    /**
     * @param  array<string, array{type: string, failed: int, total: int}>  $castStats
     * @return list<array{column: string, type: string, failed: int, total: int, message: string}>
     */
    private function castWarnings(array $castStats): array
    {
        $warnings = [];
        foreach ($castStats as $column => $stat) {
            if ($stat['failed'] < 1) {
                continue;
            }
            $warnings[] = [
                'column' => $column,
                'type' => $stat['type'],
                'failed' => $stat['failed'],
                'total' => $stat['total'],
                'message' => CleanTypeCaster::warningMessage($column, $stat['type'], $stat['failed'], $stat['total']),
            ];
        }

        return $warnings;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function pickCell(array $row, string $sourceColumn, string $fieldCode): mixed
    {
        foreach ([$sourceColumn, $fieldCode] as $key) {
            $key = trim($key);
            if ($key === '') {
                continue;
            }
            if (array_key_exists($key, $row)) {
                return $row[$key];
            }
        }
        foreach ([$sourceColumn, $fieldCode] as $key) {
            $key = trim($key);
            if ($key === '') {
                continue;
            }
            foreach ($row as $k => $v) {
                if (trim((string) $k) === $key) {
                    return $v;
                }
            }
        }

        return null;
    }
}
