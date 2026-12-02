import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  countEffectiveDecimals,
  formatDashboardValue,
  formatDisplayDecimal,
  formatMetricCardValue,
  normalizeDisplayNumber,
  resolveAutoDecimalPlaces,
  resolveSeriesDisplayCalculation,
  resolveSharedAxisCalculation,
} from './number-format';

test('合法的 8 位小数不被去尾数截短', () => {
  const value = 12345678.12345678;
  assert.equal(normalizeDisplayNumber(value), value);
  assert.equal(countEffectiveDecimals(value), 8);
  assert.equal(resolveAutoDecimalPlaces([value, 1]), 8);
  assert.equal(
    formatDisplayDecimal(value, 8, { locale: 'en-US', grouping: false }),
    '12345678.12345678',
  );
  assert.equal(
    formatDashboardValue(value, {
      decimalPlaces: '8',
      calculation: 'none',
      precisionValues: [value, 1],
    }),
    '12,345,678.12345678',
  );
});

test('默认精度仍按同组最大有效小数位补零，浮点尾数不计入', () => {
  assert.equal(countEffectiveDecimals(0.1 + 0.2), 1);
  assert.equal(normalizeDisplayNumber(0.1 + 0.2), 0.3);
  const values = [1, 1.2, 1.23456, 8.34, 0];
  const places = resolveAutoDecimalPlaces(values);
  assert.equal(places, 5);
  assert.deepEqual(
    values.map((value) => formatDisplayDecimal(value, places, { locale: 'en-US' })),
    ['1.00000', '1.20000', '1.23456', '8.34000', '0.00000'],
  );
});

test('去尾数不把更小的有效小数或未到 8 位的值提前舍入', () => {
  assert.equal(countEffectiveDecimals(1e-7), 7);
  assert.equal(countEffectiveDecimals(1.5e-10), 8);
  assert.equal(formatDisplayDecimal(0.1449999999, 2, { locale: 'en-US' }), '0.14');
  assert.equal(formatDisplayDecimal(1.005, 2, { locale: 'en-US' }), '1.01');
});

test('混合折线按各系列自己的计算类型显示，普通金额不继承百分比', () => {
  const amount = [1.2, 1.23456];
  const ratio = [14.285714285714286];
  const yoy = [14.3, -5, 0];
  const mom = [1.2, 1.23456];
  const show = (values: number[], calculation: string) =>
    values.map((value) =>
      formatDashboardValue(value, {
        decimalPlaces: 'auto',
        calculation: resolveSeriesDisplayCalculation(calculation),
        precisionValues: values,
      }),
    );

  assert.deepEqual(show(amount, 'none'), ['1.20000', '1.23456']);
  assert.deepEqual(show(ratio, 'ratio'), ['14.29%']);
  assert.deepEqual(show(yoy, 'yoy'), ['14.30%', '-5.00%', '0.00%']);
  assert.deepEqual(show(mom, 'mom'), ['1.20%', '1.23%']);
  assert.equal(resolveSeriesDisplayCalculation(undefined), 'none');
  assert.equal(resolveSharedAxisCalculation([]), 'none');
  assert.equal(resolveSharedAxisCalculation(['none', 'ratio', 'yoy', 'mom']), 'none');
  assert.equal(resolveSharedAxisCalculation(['yoy', 'yoy']), 'yoy');
  assert.equal(resolveSharedAxisCalculation(['ratio', 'mom']), 'ratio');
  assert.equal(resolveSharedAxisCalculation(['ratio', 'yoy']), 'ratio');
  assert.equal(resolveSharedAxisCalculation(['mom', 'yoy']), 'mom');
  assert.notEqual(resolveSharedAxisCalculation(['mom', 'ratio']), 'none');
});

test('手动位数对普通数值和百分比同时生效，百分号仍只加在百分比系列', () => {
  assert.equal(formatDashboardValue(1.23456, { decimalPlaces: '0', calculation: 'none' }), '1');
  assert.equal(
    formatDashboardValue(1.23456, { decimalPlaces: '8', calculation: 'none' }),
    '1.23456000',
  );
  assert.equal(
    formatDashboardValue(14.3, { decimalPlaces: '8', calculation: 'yoy' }),
    '14.30000000%',
  );
  assert.equal(formatDashboardValue(14.3, { decimalPlaces: 'auto', calculation: 'mom' }), '14.30%');
});

test('指标卡分别应用自动、数字、金额和百分比，并支持切回数字', () => {
  const value = 100.15;
  const options = { decimalPlaces: '2', calculation: 'none' };
  assert.equal(formatMetricCardValue(value, options), '100.15');
  assert.deepEqual(
    ['auto', 'number', 'currency', 'percent', 'number'].map((numberFormat) =>
      formatMetricCardValue(value, { ...options, numberFormat }),
    ),
    ['100.15', '100.15', '¥100.15', '100.15%', '100.15'],
  );
});

test('指标卡百分比不乘一百，保留手动精度、负数、零和空值', () => {
  const options = { numberFormat: 'percent', decimalPlaces: '2' };
  assert.deepEqual(
    [100.25, -0.2, 0, 0.1, null, undefined, Number.NaN, Infinity].map((value) =>
      formatMetricCardValue(value, options),
    ),
    ['100.25%', '-0.20%', '0.00%', '0.10%', '—', '—', '—', '—'],
  );
  assert.equal(formatMetricCardValue(0.1, { numberFormat: 'percent' }), '0.10%');
  assert.equal(formatMetricCardValue(0.1, { ...options, decimalPlaces: '0' }), '0%');
  assert.equal(formatMetricCardValue(-0.001, options), '0.00%');
  assert.equal(formatMetricCardValue(0.1, { ...options, decimalPlaces: '8' }), '0.10000000%');
});

test('指标卡金额沿用货币符号，手工金额前后缀不重复添加', () => {
  const options = { numberFormat: 'currency', decimalPlaces: '2' };
  assert.equal(formatMetricCardValue(-0.2, options), '¥-0.20');
  assert.equal(formatMetricCardValue(0, options), '¥0.00');
  assert.equal(formatMetricCardValue(null, options), '—');
  for (const prefix of ['¥', '￥', '$', 'USD ', 'CNY ', 'RMB ']) {
    assert.equal(formatMetricCardValue(100.15, { ...options, prefix }), '100.15');
  }
  for (const suffix of ['元', '万元', ' USD']) {
    assert.equal(formatMetricCardValue(100.15, { ...options, suffix }), '100.15');
  }
  assert.equal(formatMetricCardValue(100.15, { ...options, prefix: '收入：' }), '¥100.15');
});

test('指标卡占比优先且不重复百分号，同环比主值与增长率保持独立', () => {
  for (const numberFormat of ['auto', 'number', 'currency', 'percent']) {
    assert.equal(
      formatMetricCardValue(100, { numberFormat, calculation: 'ratio', decimalPlaces: '2' }),
      '100.00%',
    );
  }
  for (const calculation of ['none', 'ratio', 'mom', 'yoy']) {
    for (const suffix of ['%', '％', '%/年']) {
      const text = formatMetricCardValue(0.1, {
        numberFormat: 'percent',
        calculation,
        suffix,
      });
      assert.equal(`${text}${suffix}`, `0.10${suffix}`);
    }
  }
  for (const calculation of ['mom', 'yoy']) {
    assert.equal(
      formatMetricCardValue(100.15, { numberFormat: 'currency', calculation, decimalPlaces: '2' }),
      '¥100.15',
    );
    assert.equal(formatDashboardValue(-0.2, { calculation, decimalPlaces: '2' }), '-0.20%');
  }
});

test('指标卡显式字段格式优先，自动格式保留原组件单位', () => {
  assert.equal(formatMetricCardValue(100.15, { numberFormat: 'auto', unit: 'yuan' }), '100.15元');
  assert.equal(
    formatMetricCardValue(100.15, { numberFormat: 'auto', unit: 'custom', unitSuffix: '个' }),
    '100.15个',
  );
  assert.equal(
    formatMetricCardValue(100.15, { numberFormat: 'number', unit: 'percent' }),
    '100.15',
  );
  assert.equal(
    formatMetricCardValue(100.15, { numberFormat: 'currency', unit: 'yuan' }),
    '¥100.15',
  );
  assert.equal(formatMetricCardValue(100.15, { numberFormat: 'percent', unit: 'yuan' }), '100.15%');
});
