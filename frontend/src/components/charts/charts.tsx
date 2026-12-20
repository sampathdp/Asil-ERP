import type { ReactNode } from "react";
import { cn } from "@/lib/utils";

/**
 * Dependency-free SVG charts. Colours come from the theme tokens. Every chart
 * carries an accessible name and per-mark <title> tooltips; values are plain
 * numbers, formatting is the caller's job.
 */

export const chartColors = [
  "var(--color-primary)",
  "#0d9488",
  "#7c3aed",
  "var(--color-warning)",
  "var(--color-danger)",
  "#64748b",
] as const;

export interface Series {
  key: string;
  label: string;
  color?: string;
}

export interface Point {
  label: string;
  values: Record<string, number>;
}

const compact = new Intl.NumberFormat("en", { notation: "compact", maximumFractionDigits: 1 });
export const compactNumber = (value: number) => compact.format(value);

function niceMax(value: number): number {
  if (value <= 0) return 1;
  const exponent = Math.floor(Math.log10(value));
  const base = 10 ** exponent;
  const fraction = value / base;
  const nice = fraction <= 1 ? 1 : fraction <= 2 ? 2 : fraction <= 5 ? 5 : 10;
  return nice * base;
}

const W = 640;
const H = 240;
const PAD = { top: 12, right: 12, bottom: 28, left: 48 };
const plotW = W - PAD.left - PAD.right;
const plotH = H - PAD.top - PAD.bottom;

function Axes({ max, labels, format }: { max: number; labels: string[]; format: (v: number) => string }) {
  const ticks = [0, 0.25, 0.5, 0.75, 1];
  const step = Math.max(1, Math.ceil(labels.length / 8));
  return (
    <g className="text-muted" fontSize={11}>
      {ticks.map((t) => {
        const y = PAD.top + plotH - t * plotH;
        return (
          <g key={t}>
            <line x1={PAD.left} x2={W - PAD.right} y1={y} y2={y} stroke="var(--color-border)" strokeDasharray={t === 0 ? undefined : "3 3"} />
            <text x={PAD.left - 6} y={y + 4} textAnchor="end" fill="currentColor">{format(max * t)}</text>
          </g>
        );
      })}
      {labels.map((label, index) =>
        index % step === 0 ? (
          <text key={label} x={PAD.left + (plotW / labels.length) * (index + 0.5)} y={H - 8} textAnchor="middle" fill="currentColor">
            {label}
          </text>
        ) : null,
      )}
    </g>
  );
}

function Legend({ series }: { series: Series[] }) {
  if (series.length < 2) return null;
  return (
    <ul className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted">
      {series.map((s, i) => (
        <li key={s.key} className="flex items-center gap-1.5">
          <span className="size-2.5 rounded-sm" style={{ background: s.color ?? chartColors[i % chartColors.length] }} aria-hidden />
          {s.label}
        </li>
      ))}
    </ul>
  );
}

/** Grouped vertical columns. */
export function ColumnChart({
  data, series, label, format = compactNumber,
}: { data: Point[]; series: Series[]; label: string; format?: (v: number) => string }) {
  const max = niceMax(Math.max(0, ...data.flatMap((p) => series.map((s) => p.values[s.key] ?? 0))));
  const band = plotW / Math.max(1, data.length);
  const barW = Math.min(28, (band * 0.7) / series.length);
  return (
    <figure>
      <svg viewBox={`0 0 ${W} ${H}`} role="img" aria-label={label} className="h-auto w-full">
        <Axes max={max} labels={data.map((p) => p.label)} format={format} />
        {data.map((point, i) =>
          series.map((s, j) => {
            const value = point.values[s.key] ?? 0;
            const h = (value / max) * plotH;
            const x = PAD.left + band * i + (band - barW * series.length) / 2 + barW * j;
            return (
              <rect key={`${point.label}-${s.key}`} x={x} y={PAD.top + plotH - h} width={barW - 2} height={Math.max(h, value > 0 ? 1 : 0)} rx={2}
                fill={s.color ?? chartColors[j % chartColors.length]}>
                <title>{`${point.label} · ${s.label}: ${format(value)}`}</title>
              </rect>
            );
          }),
        )}
      </svg>
      <Legend series={series} />
    </figure>
  );
}

/** Lines with a soft fill under the first series. */
export function LineChart({
  data, series, label, format = compactNumber,
}: { data: Point[]; series: Series[]; label: string; format?: (v: number) => string }) {
  const max = niceMax(Math.max(0, ...data.flatMap((p) => series.map((s) => p.values[s.key] ?? 0))));
  const band = plotW / Math.max(1, data.length);
  const xy = (i: number, v: number): [number, number] => [PAD.left + band * (i + 0.5), PAD.top + plotH - (v / max) * plotH];
  return (
    <figure>
      <svg viewBox={`0 0 ${W} ${H}`} role="img" aria-label={label} className="h-auto w-full">
        <Axes max={max} labels={data.map((p) => p.label)} format={format} />
        {series.map((s, j) => {
          const color = s.color ?? chartColors[j % chartColors.length];
          const pts = data.map((p, i) => xy(i, p.values[s.key] ?? 0));
          if (pts.length === 0) return null;
          const line = pts.map(([x, y], i) => `${i === 0 ? "M" : "L"}${x},${y}`).join(" ");
          const area = `${line} L${pts[pts.length - 1]![0]},${PAD.top + plotH} L${pts[0]![0]},${PAD.top + plotH} Z`;
          return (
            <g key={s.key}>
              {j === 0 && <path d={area} fill={color} opacity={0.12} />}
              <path d={line} fill="none" stroke={color} strokeWidth={2} strokeLinejoin="round" />
              {pts.map(([x, y], i) => (
                <circle key={data[i]!.label} cx={x} cy={y} r={3} fill="var(--color-surface)" stroke={color} strokeWidth={2}>
                  <title>{`${data[i]!.label} · ${s.label}: ${format(data[i]!.values[s.key] ?? 0)}`}</title>
                </circle>
              ))}
            </g>
          );
        })}
      </svg>
      <Legend series={series} />
    </figure>
  );
}

export interface Slice {
  label: string;
  value: number;
  color?: string;
}

/** Donut with the total in the centre and a legend. */
export function DonutChart({
  slices, label, centre, format = compactNumber,
}: { slices: Slice[]; label: string; centre?: ReactNode; format?: (v: number) => string }) {
  const total = slices.reduce((sum, s) => sum + s.value, 0);
  const R = 56;
  const C = 2 * Math.PI * R;
  let offset = 0;
  return (
    <figure className="flex flex-wrap items-center justify-center gap-6">
      <div className="relative size-40 shrink-0">
        <svg viewBox="0 0 160 160" role="img" aria-label={label} className="size-full -rotate-90">
          <circle cx={80} cy={80} r={R} fill="none" stroke="var(--color-surface-muted)" strokeWidth={22} />
          {total > 0 &&
            slices.map((s, i) => {
              const length = (s.value / total) * C;
              const circle = (
                <circle key={s.label} cx={80} cy={80} r={R} fill="none" strokeWidth={22}
                  stroke={s.color ?? chartColors[i % chartColors.length]}
                  strokeDasharray={`${length} ${C - length}`} strokeDashoffset={-offset}>
                  <title>{`${s.label}: ${format(s.value)} (${Math.round((s.value / total) * 100)}%)`}</title>
                </circle>
              );
              offset += length;
              return circle;
            })}
        </svg>
        {centre && <div className="absolute inset-0 flex flex-col items-center justify-center text-center">{centre}</div>}
      </div>
      <ul className="space-y-1.5 text-sm">
        {slices.map((s, i) => (
          <li key={s.label} className="flex items-center gap-2">
            <span className="size-2.5 rounded-sm" style={{ background: s.color ?? chartColors[i % chartColors.length] }} aria-hidden />
            <span className="text-ink-soft">{s.label}</span>
            <span className="ml-auto pl-4 font-medium text-ink tabular-nums">{format(s.value)}</span>
          </li>
        ))}
      </ul>
    </figure>
  );
}

export interface BarItem {
  label: string;
  value: number;
  display?: string;
  color?: string;
}

/** Ranked horizontal bars; HTML so long labels wrap and stay readable. */
export function HorizontalBars({ items, label, format = compactNumber }: { items: BarItem[]; label: string; format?: (v: number) => string }) {
  const max = Math.max(0, ...items.map((i) => i.value));
  return (
    <ul aria-label={label} className="space-y-3">
      {items.map((item, i) => (
        <li key={item.label}>
          <div className="mb-1 flex items-baseline justify-between gap-3 text-sm">
            <span className="truncate text-ink-soft" title={item.label}>{item.label}</span>
            <span className="shrink-0 font-medium text-ink tabular-nums">{item.display ?? format(item.value)}</span>
          </div>
          <div className="h-2 rounded-full bg-surface-muted">
            <div className={cn("h-2 rounded-full")} style={{ width: `${max > 0 ? (item.value / max) * 100 : 0}%`, background: item.color ?? chartColors[i % chartColors.length] }} />
          </div>
        </li>
      ))}
    </ul>
  );
}

/** Small trend line for KPI tiles. */
export function Sparkline({ values, color = "var(--color-primary)" }: { values: number[]; color?: string }) {
  if (values.length < 2) return null;
  const max = Math.max(...values);
  const min = Math.min(...values);
  const span = max - min || 1;
  const pts = values.map((v, i) => `${(i / (values.length - 1)) * 100},${28 - ((v - min) / span) * 24}`).join(" ");
  return (
    <svg viewBox="0 0 100 30" preserveAspectRatio="none" className="h-8 w-full" aria-hidden>
      <polyline points={pts} fill="none" stroke={color} strokeWidth={2} vectorEffect="non-scaling-stroke" strokeLinejoin="round" />
    </svg>
  );
}
