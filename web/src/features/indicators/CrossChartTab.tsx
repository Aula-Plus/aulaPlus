import { useEffect, useState } from "react"
import { SectionCard } from "@/components/ui/section-card"
import {
  fetchChart,
  type ChartAxis,
  type ChartData,
  type ChartPoint,
  type IndicatorDataCatalog,
  type SubjectGrades,
} from "./indicatorsApi"
import { DEFAULT_GRADES, formatNumber, gradesText, populationText, sourceLabel } from "./indicatorText"
import { GradeRuleFields } from "./GradeRuleFields"

const WIDTH = 720
const HEIGHT = 420
const PAD = 56

/**
 * «Gráfico de cruces» (P30-GRA-02): one datum per axis and a group or the
 * whole school. Each point is a student with both data; the dotted lines are
 * the band cuts the school configured. No order and no score list: it is a
 * chart and not a table precisely so it never becomes a ranking. Who a point
 * is shows on hover (the point's <title>) and on tap, below the chart.
 *
 * An axis of levels goes from the lowest to the best: «Avance destacado» at
 * the right and at the top (IC1, Eitán 05/12). Levels are stored highest
 * first (position 1 is the best), so the axis draws them reversed.
 *
 * Indicators marked «Gráfico de cruces» come first; the other data can be
 * chosen too, so a Primaria subject read by level of progress has its own
 * axis of levels, in the scale's order (never turned into a number).
 *
 * A subject axis chooses which of its grades it reads, with the same five
 * rules an indicator has (ClickUp 1dfd3mc4bgp, second delivery).
 */
export function CrossChartTab({ catalog }: { catalog: IndicatorDataCatalog }) {
  const options = [
    ...catalog.sources.filter((source) => source.type === "indicator" && source.in_cross_chart),
    ...catalog.sources.filter((source) => source.type !== "indicator"),
  ]
  const [x, setX] = useState(options[0] ? `${options[0].type}:${options[0].id}` : "")
  const [y, setY] = useState(options[1] ? `${options[1].type}:${options[1].id}` : "")
  const [xGrades, setXGrades] = useState<SubjectGrades>(DEFAULT_GRADES)
  const [yGrades, setYGrades] = useState<SubjectGrades>(DEFAULT_GRADES)
  const [groupId, setGroupId] = useState("")
  const [chart, setChart] = useState<ChartData | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    if (!x || !y) return
    let cancelled = false
    const [xType, xId] = x.split(":")
    const [yType, yId] = y.split(":")
    fetchChart(
      { type: xType as ChartAxis["type"], id: Number(xId), ...(xType === "subject" ? { grades: xGrades } : {}) },
      { type: yType as ChartAxis["type"], id: Number(yId), ...(yType === "subject" ? { grades: yGrades } : {}) },
      groupId ? Number(groupId) : undefined,
    ).then(
      (data) => {
        if (cancelled) return
        setError(null)
        setChart(data)
      },
      () => {
        if (!cancelled) setError("No pudimos armar el gráfico.")
      },
    )
    return () => {
      cancelled = true
    }
  }, [x, y, groupId, xGrades, yGrades])

  if (options.length < 2) {
    return (
      <SectionCard title="Gráfico de cruces">
        <p className="text-sm text-muted-foreground">
          Hacen falta dos datos para el gráfico: un indicador marcado para verse en el gráfico de cruces, u otro dato.
        </p>
      </SectionCard>
    )
  }

  const select = (label: string, value: string, onChange: (value: string) => void) => (
    <label className="grid gap-1 text-sm font-medium">
      {label}
      <select
        className="h-9 rounded-md border bg-background px-2 text-sm"
        value={value}
        onChange={(event) => onChange(event.target.value)}
      >
        {options.map((source) => (
          <option key={`${source.type}:${source.id}`} value={`${source.type}:${source.id}`}>
            {sourceLabel(source.type, source.name)}
          </option>
        ))}
      </select>
    </label>
  )

  return (
    <SectionCard title="Gráfico de cruces">
      <div className="grid gap-4">
        <div className="grid gap-3 sm:grid-cols-3">
          <div className="grid content-start gap-2">
            {select("Eje horizontal", x, setX)}
            {x.startsWith("subject:") && (
              <GradeRuleFields label="eje horizontal" grades={xGrades} onChange={setXGrades} />
            )}
          </div>
          <div className="grid content-start gap-2">
            {select("Eje vertical", y, setY)}
            {y.startsWith("subject:") && <GradeRuleFields label="eje vertical" grades={yGrades} onChange={setYGrades} />}
          </div>
          <label className="grid gap-1 text-sm font-medium">
            Grupo
            <select
              className="h-9 rounded-md border bg-background px-2 text-sm"
              value={groupId}
              onChange={(event) => setGroupId(event.target.value)}
            >
              <option value="">Todo el colegio</option>
              {catalog.groups.map((group) => (
                <option key={group.id} value={String(group.id)}>
                  {group.name}
                </option>
              ))}
            </select>
          </label>
        </div>

        {error ? (
          <p className="text-sm text-destructive">{error}</p>
        ) : chart === null ? (
          <p className="text-sm text-muted-foreground">Cargando el gráfico…</p>
        ) : (
          <>
            <ScatterSvg chart={chart} />
            <p className="text-xs text-muted-foreground">
              {chart.points.length} {chart.points.length === 1 ? "alumno" : "alumnos"} con los dos datos.
              {chart.x.cuts.length + chart.y.cuts.length > 0 &&
                " Las líneas punteadas son los cortes de franja que configuró el colegio."}{" "}
              Sin orden ni puntaje: pasá por un punto o tocalo para ver quién es.
            </p>
          </>
        )}
      </div>
    </SectionCard>
  )
}

interface Range {
  min: number
  max: number
}

/** The axis range: from the data and the cuts, padded (as the prototype). */
/** Where a value goes on its axis: a level's position, reversed (the best last). */
function along(axis: ChartAxis, value: number): number {
  return axis.kind === "level" ? -value : value
}

function rangeOf(axis: ChartAxis, values: number[]): Range {
  if (axis.kind === "level" && axis.levels.length > 0) {
    const positions = axis.levels.map((level) => along(axis, level.position))
    return { min: Math.min(...positions) - 0.5, max: Math.max(...positions) + 0.5 }
  }
  const all = [...values, ...axis.cuts]
  if (all.length === 0) return { min: 0, max: 1 }
  const low = Math.min(...all)
  const high = Math.max(...all)
  const spread = high - low || 1
  return { min: low - spread * 0.06, max: high + spread * 0.06 }
}

function ticksOf(axis: ChartAxis, range: Range): { value: number; label: string }[] {
  if (axis.kind === "level") return axis.levels.map((level) => ({ value: along(axis, level.position), label: level.name }))
  const step = (range.max - range.min) / 4
  return Array.from({ length: 5 }, (_, index) => {
    const value = range.min + step * index
    return { value, label: formatNumber(Math.round(value * 10) / 10) }
  })
}

function pointTitle(point: ChartPoint, chart: ChartData): string {
  const part = (axis: ChartAxis, value: number, label: string | null, population: ChartPoint["x_population"]) => {
    const shown = axis.kind === "level" ? (label ?? "") : `${formatNumber(value)}${label ? ` (${label})` : ""}`
    return `${axisName(axis)} ${shown}${population ? `, ${populationText(population)}` : ""}`
  }
  return [
    point.name,
    point.group_name,
    part(chart.x, point.x, point.x_label, point.x_population),
    part(chart.y, point.y, point.y_label, point.y_population),
  ].join(" · ")
}

/** The axis's datum; a subject also says which grades it read. */
function axisName(axis: ChartAxis): string {
  return axis.type === "subject" && axis.grades ? `${axis.name ?? ""} (${gradesText(axis.grades)})` : (axis.name ?? "")
}

/**
 * On an axis of levels many students share a position: a small fixed offset
 * (from the point's index, not its value) keeps them from hiding each other.
 */
function jitter(axis: ChartAxis, index: number): number {
  return axis.kind === "level" ? (((index * 37) % 7) - 3) * 0.06 : 0
}

/** A level name in two lines when it has two words or more, so five fit side by side. */
function wrapLabel(label: string): [string, string | null] {
  const space = label.indexOf(" ")
  return space === -1 ? [label, null] : [label.slice(0, space), label.slice(space + 1)]
}

function ScatterSvg({ chart }: { chart: ChartData }) {
  const [selected, setSelected] = useState<number | null>(null)
  if (chart.points.length === 0) {
    return <p className="text-sm text-muted-foreground">Ningún alumno tiene los dos datos todavía.</p>
  }

  // Room for whole level names: on the left for the vertical axis, below for
  // the horizontal one (IC1: the five names, whole).
  const left = chart.y.kind === "level" ? 150 : PAD
  const bottom = chart.x.kind === "level" ? PAD + 16 : PAD
  const xRange = rangeOf(chart.x, chart.points.map((point) => along(chart.x, point.x)))
  const yRange = rangeOf(chart.y, chart.points.map((point) => along(chart.y, point.y)))
  const toX = (value: number) => left + ((WIDTH - left - PAD) * (value - xRange.min)) / (xRange.max - xRange.min || 1)
  const toY = (value: number) => HEIGHT - bottom - ((HEIGHT - PAD - bottom) * (value - yRange.min)) / (yRange.max - yRange.min || 1)
  const selectedPoint = selected === null ? null : chart.points[selected]

  return (
    <div className="overflow-x-auto">
      <svg
        viewBox={`0 0 ${WIDTH} ${HEIGHT}`}
        width="100%"
        className="max-w-3xl"
        role="img"
        aria-label={`Gráfico de cruces: ${chart.x.name ?? ""} y ${chart.y.name ?? ""}`}
      >
        <rect
          x={left}
          y={PAD}
          width={WIDTH - left - PAD}
          height={HEIGHT - PAD - bottom}
          className="fill-muted/30 stroke-border"
        />
        {ticksOf(chart.x, xRange).map((tick) => {
          const [first, second] = chart.x.kind === "level" ? wrapLabel(tick.label) : [tick.label, null]
          return (
            <text key={`xt-${tick.value}`} x={toX(tick.value)} y={HEIGHT - bottom + 16} textAnchor="middle" fontSize="11" className="fill-muted-foreground">
              <tspan x={toX(tick.value)}>{first}</tspan>
              {second && (
                <tspan x={toX(tick.value)} dy="13">
                  {second}
                </tspan>
              )}
            </text>
          )
        })}
        {ticksOf(chart.y, yRange).map((tick) => (
          <text key={`yt-${tick.value}`} x={left - 6} y={toY(tick.value) + 4} textAnchor="end" fontSize="11" className="fill-muted-foreground">
            {tick.label}
          </text>
        ))}
        {chart.x.cuts.map((cut) => (
          <line
            key={`xc-${cut}`}
            data-testid="band-cut"
            x1={toX(cut)}
            x2={toX(cut)}
            y1={PAD}
            y2={HEIGHT - bottom}
            strokeDasharray="4 4"
            className="stroke-muted-foreground/60"
          />
        ))}
        {chart.y.cuts.map((cut) => (
          <line
            key={`yc-${cut}`}
            data-testid="band-cut"
            y1={toY(cut)}
            y2={toY(cut)}
            x1={left}
            x2={WIDTH - PAD}
            strokeDasharray="4 4"
            className="stroke-muted-foreground/60"
          />
        ))}
        <text x={(left + WIDTH - PAD) / 2} y={HEIGHT - 8} textAnchor="middle" fontSize="12" className="fill-muted-foreground">
          {axisName(chart.x)}
        </text>
        <text
          x={14}
          y={(PAD + HEIGHT - bottom) / 2}
          textAnchor="middle"
          fontSize="12"
          transform={`rotate(-90 14 ${(PAD + HEIGHT - bottom) / 2})`}
          className="fill-muted-foreground"
        >
          {axisName(chart.y)}
        </text>
        {chart.points.map((point, index) => (
          <circle
            key={index}
            data-testid="chart-point"
            cx={toX(along(chart.x, point.x) + jitter(chart.x, index))}
            cy={toY(along(chart.y, point.y) + jitter(chart.y, index))}
            r={6}
            className={selected === index ? "cursor-pointer fill-primary stroke-background" : "cursor-pointer fill-primary/60 stroke-background"}
            onClick={() => setSelected(selected === index ? null : index)}
          >
            <title>{pointTitle(point, chart)}</title>
          </circle>
        ))}
      </svg>
      {selectedPoint && (
        <p className="text-sm" data-testid="chart-point-name">
          {pointTitle(selectedPoint, chart)}
        </p>
      )}
    </div>
  )
}
