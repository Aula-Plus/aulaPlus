import { useState } from "react"
import type { ScreeningColor } from "@/types"
import { cn } from "@/lib/utils"
import type { Scale } from "./indicatorsApi"
import { bandDot, bandFill, cutsOf, domainOf, type Domain, type DrawnBand } from "./indicatorDrawing"
import { formatNumber } from "./indicatorText"

/**
 * The ways an indicator is drawn (P30-IND-03 «Dónde se ve»), shared by the
 * student file, the group profile and the small previews of the indicator
 * form, so whoever builds an indicator sees, before saving, exactly what the
 * file and the group will show.
 *
 * Red line of screen 30: none of these puts a name next to a value, and the
 * group ones are counts and unnamed points.
 */

/** Each band's stretch of the axis, for the coloured background. */
function bandSegments(bands: DrawnBand[], domain: Domain) {
  return bands.map((band, index) => {
    const from = index === 0 ? domain.min : (bands[index - 1].max ?? domain.min)
    const to = band.max ?? domain.max
    return { band, from: Math.max(from, domain.min), to: Math.min(to, domain.max) }
  })
}

const W = 320
const PAD = 12

function scaleX(domain: Domain, width = W, pad = PAD) {
  return (value: number) => pad + ((width - 2 * pad) * (value - domain.min)) / (domain.max - domain.min || 1)
}

/** «Ficha · franja con su significado». */
export function BandMeaning({ band }: { band: { name: string; color: ScreeningColor; meaning: string } }) {
  return (
    <div className="flex items-start gap-2 text-sm">
      <span aria-hidden="true" className={cn("mt-1.5 size-2.5 shrink-0 rounded-full", bandDot[band.color])} />
      <span>
        <span className="font-medium">{band.name}</span>
        {band.meaning && <span className="text-muted-foreground"> — {band.meaning}</span>}
      </span>
    </div>
  )
}

/**
 * «Ficha · barra dentro del grupo»: the bands along the axis, the stretch the
 * group covers (lowest to highest) and the student's mark — nobody else's.
 */
export function GroupRangeBar({
  bands,
  scale,
  value,
  range,
  label,
}: {
  bands: DrawnBand[]
  scale: Scale | null
  value: number
  range: { min: number; max: number } | null
  label: string
}) {
  const domain = domainOf(scale, [value, ...(range ? [range.min, range.max] : [])], bands)
  const x = scaleX(domain)
  const H = 44
  return (
    <svg viewBox={`0 0 ${W} ${H}`} width="100%" className="max-w-sm" role="img" aria-label={label}>
      {bandSegments(bands, domain).map(({ band, from, to }) => (
        <rect key={band.name} x={x(from)} y={14} width={Math.max(0, x(to) - x(from))} height={10} className={cn(bandFill[band.color], "opacity-30")} />
      ))}
      {range && (
        <rect
          data-testid="group-range"
          x={x(range.min)}
          y={10}
          width={Math.max(2, x(range.max) - x(range.min))}
          height={18}
          rx={3}
          className="fill-muted-foreground/25"
        />
      )}
      <line x1={x(value)} x2={x(value)} y1={4} y2={34} strokeWidth={3} className="stroke-foreground" />
      <text x={PAD} y={42} fontSize="9" className="fill-muted-foreground">
        {formatNumber(domain.min)}
      </text>
      <text x={W - PAD} y={42} fontSize="9" textAnchor="end" className="fill-muted-foreground">
        {formatNumber(domain.max)}
      </text>
    </svg>
  )
}

/** «Ficha · campana»: the normal curve of the population and the student's mark. */
export function BellCurve({
  mean,
  sd,
  value,
  bands,
  label,
}: {
  mean: number
  sd: number
  value: number
  bands: DrawnBand[]
  label: string
}) {
  const spread = sd > 0 ? sd : 1
  const domain = {
    min: Math.min(mean - 3 * spread, value - spread * 0.3),
    max: Math.max(mean + 3 * spread, value + spread * 0.3),
  }
  const x = scaleX(domain)
  const H = 80
  const base = H - 14
  const density = (t: number) => Math.exp(-0.5 * ((t - mean) / spread) ** 2)
  const steps = 48
  const path = Array.from({ length: steps + 1 }, (_, index) => {
    const t = domain.min + ((domain.max - domain.min) * index) / steps
    return `${index === 0 ? "M" : "L"}${x(t).toFixed(1)},${(base - density(t) * (base - 8)).toFixed(1)}`
  }).join(" ")
  return (
    <svg viewBox={`0 0 ${W} ${H}`} width="100%" className="max-w-sm" role="img" aria-label={label}>
      <path d={`${path} L${x(domain.max)},${base} L${x(domain.min)},${base} Z`} className="fill-primary/10 stroke-primary/60" />
      {cutsOf(bands)
        .filter((cut) => cut > domain.min && cut < domain.max)
        .map((cut) => (
          <line key={cut} data-testid="band-cut" x1={x(cut)} x2={x(cut)} y1={8} y2={base} strokeDasharray="3 3" className="stroke-muted-foreground/60" />
        ))}
      <line x1={PAD} x2={W - PAD} y1={base} y2={base} className="stroke-border" />
      <line x1={x(value)} x2={x(value)} y1={4} y2={base} strokeWidth={2.5} className="stroke-foreground" />
      <circle cx={x(value)} cy={base - density(value) * (base - 8)} r={4} className="fill-foreground" />
    </svg>
  )
}

/** «Ficha · línea en el tiempo»: one point per school year, coloured by band. */
export function TimelineChart({
  points,
  bands,
  scale,
  label,
}: {
  points: { label: string; value: number; color: ScreeningColor | null }[]
  bands: DrawnBand[]
  scale: Scale | null
  label: string
}) {
  const H = 90
  const top = 8
  const base = H - 18
  const domain = domainOf(scale, points.map((point) => point.value), bands)
  const y = (value: number) => base - ((base - top) * (value - domain.min)) / (domain.max - domain.min || 1)
  const x = (index: number) => (points.length === 1 ? W / 2 : PAD + 14 + ((W - 2 * PAD - 28) * index) / (points.length - 1))
  return (
    <svg viewBox={`0 0 ${W} ${H}`} width="100%" className="max-w-sm" role="img" aria-label={label}>
      {cutsOf(bands)
        .filter((cut) => cut > domain.min && cut < domain.max)
        .map((cut) => (
          <line key={cut} data-testid="band-cut" x1={PAD} x2={W - PAD} y1={y(cut)} y2={y(cut)} strokeDasharray="3 3" className="stroke-muted-foreground/60" />
        ))}
      <polyline
        points={points.map((point, index) => `${x(index)},${y(point.value)}`).join(" ")}
        fill="none"
        strokeWidth={2}
        className="stroke-primary/70"
      />
      {points.map((point, index) => (
        <g key={point.label}>
          <circle cx={x(index)} cy={y(point.value)} r={4} className={point.color ? bandFill[point.color] : "fill-primary"}>
            <title>{`${point.label}: ${formatNumber(point.value)}`}</title>
          </circle>
          <text x={x(index)} y={H - 4} fontSize="9" textAnchor="middle" className="fill-muted-foreground">
            {point.label}
          </text>
        </g>
      ))}
    </svg>
  )
}

/** «Grupo · barras por franja»: how many students in each band, no names. */
export function BandBars({ bands, label }: { bands: { name: string; color: ScreeningColor; count: number }[]; label: string }) {
  const H = 90
  const base = H - 18
  const top = 14
  const most = Math.max(1, ...bands.map((band) => band.count))
  const slot = (W - 2 * PAD) / Math.max(1, bands.length)
  return (
    <svg viewBox={`0 0 ${W} ${H}`} width="100%" className="max-w-sm" role="img" aria-label={label}>
      {bands.map((band, index) => {
        const height = ((base - top) * band.count) / most
        const left = PAD + slot * index + slot * 0.2
        return (
          <g key={band.name}>
            <rect x={left} y={base - height} width={slot * 0.6} height={Math.max(height, 1)} rx={2} className={bandFill[band.color]} />
            <text x={left + slot * 0.3} y={base - height - 3} fontSize="10" textAnchor="middle" className="fill-foreground">
              {band.count}
            </text>
            <text x={left + slot * 0.3} y={H - 4} fontSize="9" textAnchor="middle" className="fill-muted-foreground">
              {band.name.length > 14 ? `${band.name.slice(0, 13)}…` : band.name}
            </text>
          </g>
        )
      })}
    </svg>
  )
}

/**
 * «Grupo · puntos sin nombres»: one dot per student along the axis. The
 * values come sorted by value, so the dots carry no order of who is who; the
 * small vertical offset only keeps equal values apart.
 */
/**
 * One point per student. With `names`, each point says who it is on hover
 * and on tap (tablet and phone have no hover): where each one falls, not a
 * ranking (Eitán, 04/12).
 */
export function DotStrip({
  values,
  bands,
  scale,
  label,
  names,
}: {
  values: number[]
  bands: DrawnBand[]
  scale: Scale | null
  label: string
  names?: string[]
}) {
  const H = 52
  const domain = domainOf(scale, values, bands)
  const x = scaleX(domain)
  const [selected, setSelected] = useState<number | null>(null)
  const selectedName = names && selected !== null ? names[selected] : null
  return (
    <div className="grid gap-1">
    <svg viewBox={`0 0 ${W} ${H}`} width="100%" className="max-w-sm" role="img" aria-label={label}>
      {bandSegments(bands, domain).map(({ band, from, to }) => (
        <rect key={band.name} x={x(from)} y={8} width={Math.max(0, x(to) - x(from))} height={30} className={cn(bandFill[band.color], "opacity-15")} />
      ))}
      {values.map((value, index) => {
        const name = names?.[index]
        return (
          <circle
            key={index}
            data-testid="group-point"
            cx={x(value)}
            cy={16 + ((index * 7) % 15)}
            r={name ? 5 : 3.5}
            className={cn(selected === index ? "fill-primary" : "fill-foreground/70", name && "cursor-pointer")}
            aria-label={name}
            onClick={name ? () => setSelected(selected === index ? null : index) : undefined}
          >
            {name && <title>{name}</title>}
          </circle>
        )
      })}
      <text x={PAD} y={H - 2} fontSize="9" className="fill-muted-foreground">
        {formatNumber(domain.min)}
      </text>
      <text x={W - PAD} y={H - 2} fontSize="9" textAnchor="end" className="fill-muted-foreground">
        {formatNumber(domain.max)}
      </text>
    </svg>
    {selectedName && (
      <p className="text-xs" data-testid="group-point-name">
        {selectedName}
      </p>
    )}
    </div>
  )
}

/** A small «Gráfico de cruces» with the indicator on the horizontal axis (previews only). */
export function MiniScatter({ values, bands, label }: { values: { x: number; y: number }[]; bands: DrawnBand[]; label: string }) {
  const H = 90
  const domain = domainOf(null, values.map((point) => point.x), bands)
  const x = scaleX(domain)
  const y = (value: number) => H - 10 - (H - 20) * value
  return (
    <svg viewBox={`0 0 ${W} ${H}`} width="100%" className="max-w-sm" role="img" aria-label={label}>
      <rect x={PAD} y={6} width={W - 2 * PAD} height={H - 12} className="fill-muted/30 stroke-border" />
      {cutsOf(bands).map((cut) => (
        <line key={cut} data-testid="band-cut" x1={x(cut)} x2={x(cut)} y1={6} y2={H - 6} strokeDasharray="3 3" className="stroke-muted-foreground/60" />
      ))}
      {values.map((point, index) => (
        <circle key={index} cx={x(point.x)} cy={y(point.y)} r={3} className="fill-primary/60" />
      ))}
    </svg>
  )
}
