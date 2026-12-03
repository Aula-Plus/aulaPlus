import { cn } from "@/lib/utils"
import type { IndicatorBand, IndicatorDisplayPlace, IndicatorSummary } from "./indicatorsApi"
import { displayPlaceWhere } from "./indicatorText"
import {
  BandBars,
  BandMeaning,
  BellCurve,
  DotStrip,
  GroupRangeBar,
  MiniScatter,
  TimelineChart,
} from "./IndicatorDisplays"
import { cutsOf, type DrawnBand } from "./indicatorDrawing"

const EXAMPLE_COUNTS = [3, 6, 9, 5, 2]

/** The form's bands, usable for drawing even half-filled. */
function drawable(bands: IndicatorBand[]): DrawnBand[] {
  return bands.map((band, index) => ({
    name: band.name.trim() || `Franja ${index + 1}`,
    color: band.color,
    max: index === bands.length - 1 ? null : band.max,
  }))
}

/**
 * A representative value inside each band, from its cuts: the middle of the
 * band, and one step out for the first and the last.
 */
function exampleValues(bands: DrawnBand[]): number[] {
  const cuts = cutsOf(bands)
  if (cuts.length === 0) return bands.map((_, index) => index * 10 + 5)
  const step = cuts.length > 1 ? (cuts[cuts.length - 1] - cuts[0]) / (cuts.length - 1) : Math.max(Math.abs(cuts[0]) / 2, 1)
  return bands.map((_, index) => {
    if (index === 0) return cuts[0] - step / 2
    if (index >= cuts.length) return cuts[cuts.length - 1] + step / 2
    return (cuts[index - 1] + cuts[index]) / 2
  })
}

/**
 * One small preview per «Dónde se ve» choice: the drawing the file, the group
 * or the chart will show, and where it lands. The bands are the ones being
 * written; the numbers are an example unless «Ver cómo queda con los datos de
 * hoy» already brought today's counts (then the bars per band use them).
 */
export function DisplayPlacePreview({
  place,
  bands,
  summary,
  checked,
}: {
  place: IndicatorDisplayPlace
  bands: IndicatorBand[]
  summary: IndicatorSummary | null
  checked: boolean
}) {
  const drawn = drawable(bands)
  const examples = exampleValues(drawn)
  const realCounts = summary !== null && summary.students_with_data > 0
  const middle = Math.min(1, examples.length - 1)
  const studentValue = examples[middle] ?? 0
  const spread = Math.abs((examples[examples.length - 1] ?? 1) - (examples[0] ?? 0)) || 1
  const exampleBand = bands[middle] ?? bands[0]

  let drawing
  let usesToday = false
  switch (place) {
    case "profile_band":
      drawing = exampleBand ? (
        <BandMeaning
          band={{
            name: exampleBand.name.trim() || "Franja",
            color: exampleBand.color,
            meaning: exampleBand.meaning.trim() || "Lo que el colegio escriba en «Qué significa».",
          }}
        />
      ) : null
      break
    case "profile_bar":
      drawing = (
        <GroupRangeBar
          bands={drawn}
          scale={null}
          value={studentValue}
          range={{ min: examples[0] ?? 0, max: examples[examples.length - 1] ?? 1 }}
          label="Vista previa: barra dentro del grupo"
        />
      )
      break
    case "profile_bell":
      drawing = (
        <BellCurve
          mean={(examples[0] + examples[examples.length - 1]) / 2}
          sd={spread / 3}
          value={studentValue}
          bands={drawn}
          label="Vista previa: campana"
        />
      )
      break
    case "profile_timeline":
      drawing = (
        <TimelineChart
          points={[0, middle, examples.length - 1].map((index, position) => ({
            label: `Año ${position + 1}`,
            value: examples[index] ?? 0,
            color: drawn[index]?.color ?? null,
          }))}
          bands={drawn}
          scale={null}
          label="Vista previa: línea en el tiempo"
        />
      )
      break
    case "group_band_bars": {
      usesToday = realCounts
      const counts = realCounts
        ? drawn.map((band) => summary.bands.find((candidate) => candidate.name === band.name)?.count ?? 0)
        : drawn.map((_, index) => EXAMPLE_COUNTS[index % EXAMPLE_COUNTS.length])
      drawing = (
        <BandBars
          bands={drawn.map((band, index) => ({ name: band.name, color: band.color, count: counts[index] }))}
          label="Vista previa: barras por franja"
        />
      )
      break
    }
    case "group_points":
      drawing = (
        <DotStrip
          values={examples.flatMap((value, index) =>
            Array.from({ length: Math.min(EXAMPLE_COUNTS[index % EXAMPLE_COUNTS.length], 5) }, (_, n) => value + ((n - 2) * spread) / 30),
          )}
          bands={drawn}
          scale={null}
          label="Vista previa: puntos sin nombres"
        />
      )
      break
    case "cross_chart":
      drawing = (
        <MiniScatter
          values={examples.flatMap((value, index) => [
            { x: value - spread / 25, y: 0.2 + 0.15 * index },
            { x: value + spread / 25, y: 0.45 + 0.1 * index },
          ])}
          bands={drawn}
          label="Vista previa: gráfico de cruces"
        />
      )
      break
  }

  return (
    <figure
      data-testid={`place-preview-${place}`}
      className={cn("grid gap-1 rounded-md border p-2", checked ? "border-primary/60 bg-primary/5" : "opacity-60")}
    >
      <div className="min-h-8">{drawing}</div>
      <figcaption className="text-xs text-muted-foreground">
        {displayPlaceWhere[place]}{" "}
        <span className="italic">{usesToday ? "Con los datos de hoy." : "Datos de ejemplo."}</span>
      </figcaption>
    </figure>
  )
}
