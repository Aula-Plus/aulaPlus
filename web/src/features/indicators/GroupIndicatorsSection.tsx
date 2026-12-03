import { useEffect, useState } from "react"
import { SectionCard } from "@/components/ui/section-card"
import { BandBars, DotStrip } from "./IndicatorDisplays"
import { fetchGroupIndicators, type GroupIndicator, type GroupIndicators } from "./indicatorViewsApi"

/**
 * «Indicadores del grupo» of the group profile (screen 03 P03-CRU-02;
 * ClickUp 1dfd3mc4bgp, second delivery), self-contained so it moves as is
 * when the profile gets its tabs. Bars per band and points without names, as
 * the school chose; nothing ordered by score and no name anywhere. The
 * crossings are only a count, for Psicopedagogía and Dirección (the server
 * sends `crossings: null` to a teacher, and only the indicators with
 * «+ Docentes»). Renders nothing when there is nothing to show.
 */
export function GroupIndicatorsSection({ groupId }: { groupId: number }) {
  const [data, setData] = useState<GroupIndicators | null>(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    let cancelled = false
    fetchGroupIndicators(groupId).then(
      (result) => {
        if (!cancelled) setData(result)
      },
      () => {
        if (!cancelled) setError(true)
      },
    )
    return () => {
      cancelled = true
    }
  }, [groupId])

  if (error) {
    return (
      <SectionCard title="Indicadores del grupo">
        <p className="text-sm text-destructive">No pudimos cargar los indicadores del grupo.</p>
      </SectionCard>
    )
  }
  if (!data || (data.indicators.length === 0 && data.crossings === null)) return null

  return (
    <SectionCard title="Indicadores del grupo">
      <div className="grid gap-4">
        {data.crossings !== null && (
          <p className="text-sm" data-testid="group-crossings-count">
            {data.crossings.students_count === 0
              ? "Hoy ninguna lectura del colegio se cumple en este grupo."
              : `${data.crossings.students_count} ${data.crossings.students_count === 1 ? "alumno cumple" : "alumnos cumplen"} alguna lectura del colegio: ${data.crossings.readings
                  .map((reading) => `${reading.name} ${reading.count}`)
                  .join(" · ")}.`}
          </p>
        )}
        {data.indicators.length === 0 ? (
          <p className="text-sm text-muted-foreground">Ningún indicador está configurado para verse en el grupo.</p>
        ) : (
          <ul className="grid gap-4 md:grid-cols-2">
            {data.indicators.map((indicator) => (
              <li key={indicator.id}>
                <GroupIndicatorCard indicator={indicator} />
              </li>
            ))}
          </ul>
        )}
        <p className="text-xs text-muted-foreground">
          Cantidades y puntos sin nombres: el detalle de cada alumno está en su ficha.
        </p>
      </div>
    </SectionCard>
  )
}

function GroupIndicatorCard({ indicator }: { indicator: GroupIndicator }) {
  return (
    <article className="grid gap-2 rounded-md border p-3" aria-label={indicator.name}>
      <header className="flex flex-wrap items-baseline justify-between gap-2">
        <h3 className="text-sm font-medium">{indicator.name}</h3>
        <span className="text-xs text-muted-foreground">
          {indicator.students_with_data} de {indicator.group_size} alumnos con dato
        </span>
      </header>
      {indicator.display_places.includes("group_band_bars") && (
        <BandBars bands={indicator.bands} label={`${indicator.name}: alumnos por franja`} />
      )}
      {indicator.display_places.includes("group_points") && indicator.points && (
        <DotStrip
          values={indicator.points}
          bands={indicator.bands}
          scale={indicator.scale}
          label={`${indicator.name}: un punto por alumno, sin nombres`}
        />
      )}
    </article>
  )
}
