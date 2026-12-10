const legendItems = [
  { key: 'low', label: 'Low', color: '#22C55E', range: '0–49%' },
  { key: 'moderate', label: 'Moderate', color: '#EAB308', range: '50–74%' },
  { key: 'high', label: 'High', color: '#F97316', range: '75–99%' },
  { key: 'exceeded', label: 'Exceeded', color: '#DC2626', range: '100%+' },
  { key: 'no-data', label: 'No allowance', color: '#94A3B8', range: 'Not available' },
];

export default function DepthHeatmapLegend() {
  return (
    <section className="depth-heatmap-legend" aria-label="Annual allowable consumption heatmap legend">
      <div className="depth-heatmap-legend__heading">
        <strong>Annual allowance consumed</strong>
        <span>Verified volume ÷ annual allowable volume</span>
      </div>
      <div className="depth-heatmap-legend__items">
        {legendItems.map((item) => (
          <div className="depth-heatmap-legend__item" key={item.key}>
            <span className="depth-heatmap-legend__swatch" style={{ background: item.color }} />
            <span>
              <strong>{item.label}</strong>
              <small>{item.range}</small>
            </span>
          </div>
        ))}
      </div>
    </section>
  );
}
