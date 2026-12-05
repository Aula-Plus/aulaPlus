import { assessmentTypeLabels } from "@/types"
import type {
  CrossingOperator,
  CrossingPreview,
  DataSource,
  IndicatorCalculation,
  IndicatorDisplayPlace,
  Population,
  Scale,
  SourceType,
  SubjectGradeRule,
  SubjectGrades,
  ZScorePopulation,
} from "./indicatorsApi"

/** Spanish labels of screen 30 (code values stay English, CLAUDE.md). */
export const sourceTypeLabels: Record<SourceType, string> = {
  screening: "Screening",
  subject: "Calificaciones",
  external: "Dato cargado",
  indicator: "Indicador",
  assessment: "Evaluación",
}

export const calculationLabels: Record<IndicatorCalculation, string> = {
  raw: "Dato tal cual",
  average: "Promedio",
  z_score: "Puntaje Z",
  difference: "Diferencia (A − B)",
}

export const zPopulationLabels: Record<ZScorePopulation, string> = {
  grade_year: "Mismo grado y año lectivo",
  group: "Su grupo",
  school: "Todo el colegio",
}

export const displayPlaceLabels: Record<IndicatorDisplayPlace, string> = {
  profile_bar: "Ficha · barra dentro del grupo",
  group_band_bars: "Grupo · barras por franja",
  cross_chart: "Gráfico de cruces",
  profile_bell: "Ficha · campana",
  profile_timeline: "Ficha · línea en el tiempo",
  profile_band: "Ficha · franja con su significado",
  group_points: "Grupo · puntos sin nombres",
}

/**
 * Where each «Dónde se ve» choice lands (P30-IND-03; ClickUp 1dfd3mc4bgp,
 * second delivery: «quien arma un indicador entiende, antes de guardarlo,
 * cómo y dónde se va a ver»).
 */
export const displayPlaceWhere: Record<IndicatorDisplayPlace, string> = {
  profile_band: "Ficha del alumno, solapa Cruces: su franja con lo que significa.",
  profile_bar: "Ficha del alumno, solapa Cruces: dónde queda dentro del rango de su grupo.",
  profile_bell: "Ficha del alumno, solapa Cruces: su lugar en la campana de su grado y año.",
  profile_timeline: "Ficha del alumno, solapa Cruces: un punto por año lectivo.",
  group_band_bars: "Perfil del grupo: cuántos alumnos hay en cada franja, sin nombres.",
  group_points: "Perfil del grupo: un punto por alumno, sin nombres ni orden.",
  cross_chart: "Indicadores y cruces, Gráfico de cruces: se ofrece como eje. Solo Psicopedagogía y Dirección.",
}

export const operatorLabels: Record<CrossingOperator, string> = {
  band: "en la franja",
  level: "en el nivel de avance",
  below: "menor que",
  above: "mayor que",
}

const number = (value: number) => value.toLocaleString("es-UY", { maximumFractionDigits: 2 })

export function formatNumber(value: number): string {
  return number(value)
}

/** The grade rules of a subject datum, in the order the form offers them. */
export const gradeRuleLabels: Record<SubjectGradeRule, string> = {
  all: "Promedio de todas las calificaciones",
  all_except_category: "Promedio de todas menos una categoría",
  category_average: "Promedio de una categoría",
  latest: "Solo la última calificación",
  latest_of_category: "Solo la última de una categoría",
}

export const DEFAULT_GRADES: SubjectGrades = { rule: "all", category: null }

export function gradeRuleNeedsCategory(rule: SubjectGradeRule): boolean {
  return rule === "all_except_category" || rule === "category_average" || rule === "latest_of_category"
}

/**
 * Which grades a subject datum reads, as the reading shows it (PO answer of
 * 17/11): «promedio de las de tipo Oral del año».
 */
export function gradesText(grades: SubjectGrades | null | undefined): string {
  const { rule, category } = grades ?? DEFAULT_GRADES
  const type = category ? `«${assessmentTypeLabels[category]}»` : ""
  switch (rule) {
    case "all_except_category":
      return `promedio del año sin las de tipo ${type}`
    case "category_average":
      return `promedio del año de las de tipo ${type}`
    case "latest":
      return "solo la última calificación del año"
    case "latest_of_category":
      return `solo la última de tipo ${type} del año`
    default:
      return "promedio de todas las calificaciones del año"
  }
}

/**
 * «Screening · Comprensión lectora», as in P30-DAT-02. A subject used by an
 * indicator or a crossing also says which grades it reads.
 */
export function sourceLabel(type: SourceType, name: string | null, grades?: SubjectGrades | null): string {
  const label = `${sourceTypeLabels[type]} · ${name ?? "(ya no existe)"}`
  return type === "subject" && grades !== undefined ? `${label} (${gradesText(grades)})` : label
}

export function scaleText(scale: Scale | null, source?: Pick<DataSource, "number_coverage" | "level_coverage">): string {
  if (source && source.number_coverage === 0 && source.level_coverage > 0) return "Nivel de avance"
  if (!scale) return "Sin escala fija"
  return `${number(scale.min)} a ${number(scale.max)}`
}

/** «94 alumnos con dato», plus how the year is read. */
export function coverageText(source: DataSource): string {
  const count = `${source.coverage} ${source.coverage === 1 ? "alumno" : "alumnos"} con dato`
  if (source.type === "subject" && source.level_coverage > 0) {
    return source.number_coverage > 0
      ? `${count} (${source.level_coverage} por nivel de avance)`
      : `${count} · por nivel de avance`
  }
  if (source.taken_every_year === false && source.latest_year) return `${count} · última toma ${source.latest_year}`
  return count
}

/** The population a Z score was computed in, shown next to it (PO decision 4). */
export function populationText(population: Population): string {
  if (population.kind === "school") return `dentro de todo el colegio (${population.size})`
  if (population.kind === "group") {
    return `dentro de su grupo${population.label ? ` ${population.label}` : ""} (${population.size})`
  }
  return `dentro de ${population.label ?? "su grado"} y año lectivo (${population.size})`
}

/**
 * The rule of a reading as the student file shows it (P04-CRU-01: «Se
 * cumplió: Comprensión lectora en la franja «Inicial» y …»), from the
 * condition as the server presents it: the datum's name, a subject's grade
 * rule and a level's name.
 */
export function readingRuleText(
  conditions: {
    source: { type: SourceType; name: string | null; grades?: SubjectGrades | null }
    operator: CrossingOperator
    value: string | number
    value_label?: string | null
  }[],
): string {
  return conditions
    .map((condition) => {
      const label = sourceLabel(
        condition.source.type,
        condition.source.name,
        condition.source.type === "subject" ? (condition.source.grades ?? null) : undefined,
      )
      if (condition.operator === "band") return `${label} ${operatorLabels.band} «${condition.value}»`
      if (condition.operator === "level") {
        return `${label} ${operatorLabels.level} «${condition.value_label ?? condition.value}»`
      }
      return `${label} ${operatorLabels[condition.operator]} ${formatNumber(Number(condition.value))}`
    })
    .join(" y ")
}

/**
 * «3 alumnos de 5.°A · 1 de 5.°B» (PO decision 5): counts per group, never a
 * name.
 */
export function previewText(preview: CrossingPreview): string {
  if (preview.total === 0) return "Hoy no le aparece a ningún alumno"
  return preview.groups
    .map((group, index) => {
      const noun = index === 0 ? ` ${group.count === 1 ? "alumno" : "alumnos"}` : ""
      return `${group.count}${noun} de ${group.group_name}`
    })
    .join(" · ")
}
