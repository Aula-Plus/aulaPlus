import { useCallback, useEffect, useState } from "react"
import { RequestErrorNotice } from "@/components/ui/request-error-notice"
import { describeRequestError, type RequestErrorInfo } from "@/lib/requestError"
import { SectionCard } from "@/components/ui/section-card"
import { BandBars, DotStrip } from "./IndicatorDisplays"
import { fetchGroupIndicators, type GroupIndicator, type GroupIndicators } from "./indicatorViewsApi"

/**
 * «Indicadores del grupo» of the group profile (screen 03 P03-CRU-02;
 * ClickUp 1dfd3mc4bgp, second delivery), inside the «Cruces» tab of the
 * group profile (Eitán, 05/12). Bars per band and points, as the school
 * chose; each point says who it is on hover or tap (Eitán, 04/12), and
 * nothing lists students ordered by score. The
 * crossings are only a count, for Psicopedagogía and Dirección (the server
 * sends `crossings: null` to a teacher, and only the indicators with
 * «+ Docentes»). Renders nothing when there is nothing to show.
 */
/** The group's indicators, loaded once by the profile to know whether «Cruces» shows. */
export function useGroupIndicators(groupId: number) {
  const [data, setData] = useState<GroupIndicators | null>(null)
  const [error, setError] = useState<RequestErrorInfo | null>(null)
  const [attempt, setAttempt] = useState(0)

  useEffect(() => {
    let cancelled = false
    fetchGroupIndicators(groupId).then(
      (result) => {
        if (cancelled) return
        setData(result)
        setError(null)
      },
      (failure: unknown) => {
        // Whatever was on screen stays; only the notice is added.
        if (!cancelled) setError(describeRequestError(failure))
      },
    )
    return () => {
      cancelled = true
    }
  }, [groupId, attempt])

  const retry = useCallback(() => {
    setError(null)
    setAttempt((value) => value + 1)
  }, [])

  return { data, error, retry }
}

/** Whether the group has anything for «Cruces»: shown only then (Eitán, 05/12). */
export function groupHasCrossingsContent(data: GroupIndicators | null): boolean {
  if (!data) return false
  return data.indicators.length > 0 || (data.crossings !== null && data.crossings.readings.length > 0)
}

export function GroupIndicatorsSection({
  data,
  error,
  onRetry,
}: {
  data: GroupIndicators | null
  error: RequestErrorInfo | null
  onRetry: () => void
}) {
  if (error && !data) {
    return (
      <SectionCard title="Indicadores del grupo">
        <RequestErrorNotice error={error} message="No pudimos cargar los indicadores del grupo." onRetry={onRetry} />
      </SectionCard>
    )
  }
  if (!data) return <p className="text-muted-foreground">Cargando…</p>

  return (
    <SectionCard title="Indicadores del grupo">
      <div className="grid gap-4">
        {error && <RequestErrorNotice error={error} message="No pudimos actualizar los indicadores del grupo." onRetry={onRetry} />}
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
          Pasá por un punto o tocalo para ver quién es. El detalle de cada alumno está en su ficha.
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
          values={indicator.points.map((point) => point.value)}
          names={indicator.points.map((point) => point.name)}
          bands={indicator.bands}
          scale={indicator.scale}
          label={`${indicator.name}: un punto por alumno`}
        />
      )}
    </article>
  )
}
