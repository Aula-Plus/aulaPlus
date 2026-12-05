import { RequestErrorNotice } from "@/components/ui/request-error-notice"
import type { RequestErrorInfo } from "@/lib/requestError"
import { Link } from "react-router-dom"
import { ChartScatter } from "lucide-react"
import { EmptyState } from "@/components/ui/empty-state"
import { SectionCard } from "@/components/ui/section-card"
import { BandMeaning, BellCurve, GroupRangeBar, TimelineChart } from "./IndicatorDisplays"
import type { StudentIndicator, StudentIndicators } from "./indicatorViewsApi"
import { formatNumber, populationText, readingRuleText } from "./indicatorText"

/**
 * The «Cruces» tab of the student file (screen 04 P04-CRU-01/02; ClickUp
 * 1dfd3mc4bgp, second delivery): the readings of the school that hold for
 * this student, each with the rule that held, and the student's indicators,
 * each drawn as the school chose in «Dónde se ve».
 *
 * What arrives is what the server let this viewer see: a teacher gets only
 * the indicators with «+ Docentes» and `crossings: null`, so the readings
 * block is not even rendered for them. No reading is written by the AI.
 */
export function StudentCrossingsTab({
  data,
  error,
  onRetry,
}: {
  data: StudentIndicators | null
  error: RequestErrorInfo | null
  onRetry: () => void
}) {
  if (error && !data) {
    return <RequestErrorNotice error={error} message="No pudimos cargar los indicadores del alumno." onRetry={onRetry} />
  }
  if (!data) {
    return <p className="text-sm text-muted-foreground">Cargando…</p>
  }

  return (
    <>
      {data.crossings !== null && (
        <SectionCard title="Lecturas que se cumplen">
          {data.crossings.length === 0 ? (
            <p className="text-sm text-muted-foreground">Hoy no se cumple ninguna lectura del colegio.</p>
          ) : (
            <ul className="grid gap-3">
              {data.crossings.map((crossing) => (
                <li key={crossing.id} className="grid gap-1 rounded-md border p-3 text-sm">
                  <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <span className="font-medium">{crossing.name}</span>
                    <span className="text-xs text-muted-foreground">Escrita por el colegio</span>
                  </div>
                  <p>«{crossing.reading}»</p>
                  <p className="text-muted-foreground">Se cumplió: {readingRuleText(crossing.conditions)}.</p>
                  <Link
                    className="text-xs text-primary underline-offset-4 hover:underline"
                    to="/indicadores-y-cruces?solapa=cruces"
                  >
                    Ver la configuración del cruce →
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </SectionCard>
      )}

      <SectionCard title="Indicadores">
        {data.indicators.length === 0 ? (
          <EmptyState
            icon={ChartScatter}
            message={
              data.crossings === null
                ? "Psicopedagogía y Dirección todavía no abrieron ningún indicador a los docentes."
                : "Ningún indicador está configurado para verse en la ficha."
            }
          />
        ) : (
          <ul className="grid gap-4 md:grid-cols-2">
            {data.indicators.map((indicator) => (
              <li key={indicator.id}>
                <IndicatorCard indicator={indicator} />
              </li>
            ))}
          </ul>
        )}
      </SectionCard>
    </>
  )
}

function IndicatorCard({ indicator }: { indicator: StudentIndicator }) {
  const hasValue = indicator.value !== null
  return (
    <article className="grid gap-3 rounded-md border p-3" aria-label={indicator.name}>
      <header className="flex flex-wrap items-baseline justify-between gap-2">
        <h3 className="text-sm font-medium">{indicator.name}</h3>
        <span className="text-sm">
          {hasValue ? (
            <>
              <span className="font-semibold">{formatNumber(indicator.value as number)}</span>
              {indicator.band && <span className="text-muted-foreground"> · {indicator.band.name}</span>}
            </>
          ) : (
            <span className="text-muted-foreground">Sin dato en {indicator.school_year}</span>
          )}
        </span>
      </header>
      {indicator.population && (
        <p className="text-xs text-muted-foreground">Puntaje Z {populationText(indicator.population)}</p>
      )}
      {indicator.display_places.map((place) => (
        <Display key={place} place={place} indicator={indicator} />
      ))}
    </article>
  )
}

function Display({ place, indicator }: { place: StudentIndicator["display_places"][number]; indicator: StudentIndicator }) {
  const value = indicator.value
  switch (place) {
    case "profile_band":
      return indicator.band ? <BandMeaning band={indicator.band} /> : null
    case "profile_bar":
      if (value === null) return null
      return indicator.group_range ? (
        <div className="grid gap-1">
          <GroupRangeBar
            bands={indicator.bands}
            scale={indicator.scale}
            value={value}
            range={indicator.group_range}
            label={`${indicator.name}: el alumno dentro del rango de ${indicator.group_range.group_name}`}
          />
          <p className="text-xs text-muted-foreground">
            La marca es el alumno; la zona gris va del menor al mayor de {indicator.group_range.group_name} (
            {indicator.group_range.size} alumnos con dato).
          </p>
        </div>
      ) : (
        <p className="text-xs text-muted-foreground">Su grupo no tiene suficientes alumnos con dato para la barra.</p>
      )
    case "profile_bell":
      if (value === null) return null
      return indicator.bell ? (
        <div className="grid gap-1">
          <BellCurve
            mean={indicator.bell.mean}
            sd={indicator.bell.sd}
            value={value}
            bands={indicator.bands}
            label={`${indicator.name}: el alumno en la campana`}
          />
          <p className="text-xs text-muted-foreground">Campana {populationText(indicator.bell.population)}.</p>
        </div>
      ) : (
        <p className="text-xs text-muted-foreground">No hay suficientes alumnos con dato para la campana.</p>
      )
    case "profile_timeline":
      return indicator.timeline && indicator.timeline.length > 0 ? (
        <TimelineChart
          points={indicator.timeline.map((point) => ({
            label: String(point.year),
            value: point.value,
            color: point.band_color,
          }))}
          bands={indicator.bands}
          scale={indicator.scale}
          label={`${indicator.name}: línea en el tiempo`}
        />
      ) : (
        <p className="text-xs text-muted-foreground">Todavía no hay datos de otros años.</p>
      )
    default:
      return null
  }
}
