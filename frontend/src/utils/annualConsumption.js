export const getAnnualConsumptionRatio = (quarry) => {
  const allowable = Number(quarry?.annual_allowable_volume_cubic_meters);
  const consumed = Number(quarry?.permit_term_consumed_volume_cubic_meters ?? quarry?.total_volume ?? 0);

  if (!Number.isFinite(allowable) || allowable <= 0 || !Number.isFinite(consumed)) return null;
  return Math.max(0, consumed / allowable);
};

export const getAnnualConsumptionColor = (ratio) => {
  if (ratio === null || ratio === undefined || !Number.isFinite(Number(ratio))) return '#94A3B8';
  if (ratio >= 1) return '#DC2626';
  if (ratio >= 0.75) return '#F97316';
  if (ratio >= 0.5) return '#EAB308';
  return '#22C55E';
};

export const annualConsumptionColorExpression = (property = 'consumption_ratio') => [
  'case',
  ['==', ['get', property], null], '#94A3B8',
  ['interpolate', ['linear'], ['min', ['to-number', ['get', property], 0], 1],
    0, '#22C55E',
    0.5, '#EAB308',
    0.75, '#F97316',
    1, '#DC2626',
  ],
];
