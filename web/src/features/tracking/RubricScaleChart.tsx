import type { ReactNode } from "react"
import {
  CartesianGrid,
  ComposedChart,
  ResponsiveContainer,
  Scatter,
  Tooltip,
  XAxis,
  YAxis,
} from "recharts"
import { Label } from "@/components/ui/label"
import { SingleSelect } from "@/components/ui/single-select"
import { formatShortDate } from "@/lib/utils"
import type { RubricScale } from "@/types"
import { chartScaleLabels, levelLabel, type ChartScale } from "./rubricScale"

/**
 * «Escala»: switches the vertical axis between the rubric levels and the
 * 1-to-10 grade. Only shown when the chart has a rubric scale (Primaria).
 */
export function ChartScaleSelect({
  id,
  value,
  onChange,
}: {
  id: string
  value: ChartScale
  onChange: (value: ChartScale) => void
}) {
  return (
    <div className="grid gap-1.5">
      <Label htmlFor={id}>Escala</Label>
      <SingleSelect
        id={id}
        className="w-44"
        options={(Object.keys(chartScaleLabels) as ChartScale[]).map((key) => ({
          value: key,
          label: chartScaleLabels[key],
        }))}
        value={value}
        onChange={(next) => onChange(next as ChartScale)}
      />
    </div>
  )
}

export interface RubricPoint {
  /** The assessment's date. */
  administered_at: string
  scale_level_id: number
  /** Dot radius; the group chart grows it with the students count. */
  radius?: number
  /** Tooltip lines (Spanish). */
  lines: string[]
}

interface Datum {
  x: number
  y: number
  radius: number
  lines: string[]
}

/**
 * One chart per rubric scale: the vertical axis is the scale's levels, by
 * name and in the official order (highest on top), never a number (PA-088).
 * A point's height comes only from its level; the number next to a level is
 * in the axis label and the tooltip, never in the placement.
 */
export function RubricScaleChart({
  scale,
  points,
  connect = false,
  showTitle = false,
  footer,
}: {
  scale: RubricScale
  points: RubricPoint[]
  /** Joins the points in date order (a student's line). */
  connect?: boolean
  /** Names the scale above the chart (when there is more than one). */
  showTitle?: boolean
  footer?: ReactNode
}) {
  const levels = [...scale.levels].sort((a, b) => a.position - b.position)
  // Highest level on top: level i (0 = highest) sits at levels.length - i.
  const heightOf = new Map(levels.map((level, index) => [level.id, levels.length - index]))
  const labelAt = new Map(levels.map((level, index) => [levels.length - index, levelLabel(level)]))

  const data: Datum[] = points
    .filter((point) => heightOf.has(point.scale_level_id))
    .map((point) => ({
      x: new Date(point.administered_at).getTime(),
      y: heightOf.get(point.scale_level_id) as number,
      radius: point.radius ?? 5,
      lines: point.lines,
    }))
    .sort((a, b) => a.x - b.x)

  let min = Math.min(...data.map((datum) => datum.x))
  let max = Math.max(...data.map((datum) => datum.x))
  if (min === max) {
    const DAY = 86_400_000
    min -= DAY
    max += DAY
  }

  return (
    <div className="grid gap-2" aria-label={`Niveles de ${scale.name}`}>
      {showTitle && <p className="text-sm font-medium">{scale.name}</p>}
      <ResponsiveContainer width="100%" height={Math.max(220, levels.length * 48)}>
        <ComposedChart data={data} margin={{ top: 16, right: 16, bottom: 8, left: 8 }}>
          <CartesianGrid strokeDasharray="3 3" className="stroke-muted" />
          <XAxis
            dataKey="x"
            type="number"
            scale="time"
            domain={[min, max]}
            tickFormatter={(value: number) => formatShortDate(new Date(value).toISOString().slice(0, 10))}
            tick={{ fontSize: 12 }}
          />
          <YAxis
            dataKey="y"
            type="number"
            domain={[0.5, levels.length + 0.5]}
            ticks={levels.map((_, index) => levels.length - index)}
            tickFormatter={(value: number) => labelAt.get(value) ?? ""}
            tick={{ fontSize: 12 }}
            width={140}
            interval={0}
          />
          <Tooltip cursor={{ strokeDasharray: "3 3" }} content={<RubricTooltip />} />
          <Scatter
            dataKey="y"
            fill="#2563eb"
            line={connect ? { stroke: "#2563eb", strokeWidth: 2 } : false}
            isAnimationActive={false}
            shape={(props: { cx?: number; cy?: number; payload?: Datum }) =>
              props.cx === undefined || props.cy === undefined ? <g /> : (
                <circle cx={props.cx} cy={props.cy} r={props.payload?.radius ?? 5} fill="#2563eb" fillOpacity={0.85} />
              )
            }
          />
        </ComposedChart>
      </ResponsiveContainer>
      {footer}
    </div>
  )
}

function RubricTooltip({ active, payload }: { active?: boolean; payload?: { payload: Datum }[] }) {
  if (!active || !payload || payload.length === 0) return null
  const datum = payload[0].payload
  return (
    <div className="rounded-md border bg-background p-2 text-xs shadow-sm">
      {datum.lines.map((line, index) => (
        <p key={index} className={index === 0 ? "font-medium" : "text-muted-foreground"}>
          {line}
        </p>
      ))}
    </div>
  )
}
