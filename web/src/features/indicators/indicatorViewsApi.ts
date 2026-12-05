import { api } from "@/lib/api"
import type {
  CrossingOperator,
  IndicatorCalculation,
  IndicatorDisplayPlace,
  Population,
  Scale,
  SourceRef,
} from "./indicatorsApi"
import type { ScreeningColor } from "@/types"

/**
 * Where an indicator shows outside screen 30 (ClickUp 1dfd3mc4bgp, second
 * delivery): mirrors of `/students/{id}/indicators`, `/groups/{id}/indicators`
 * and `/crossings/matches`. The server decides what each viewer gets: a
 * teacher only receives indicators with «+ Docentes», and `crossings` comes
 * as `null` for them — the UI hiding things is never the boundary.
 */

export interface ShownBand {
  name: string
  color: ScreeningColor
  max: number | null
  meaning: string
}

export interface StudentIndicator {
  id: number
  name: string
  calculation: IndicatorCalculation
  display_places: IndicatorDisplayPlace[]
  school_year: number
  value: number | null
  band: ShownBand | null
  bands: ShownBand[]
  scale: Scale | null
  population: Population | null
  /** «Barra dentro del grupo»: the group's range, never anyone else's position. */
  group_range: { min: number; max: number; size: number; group_name: string } | null
  /** «Campana»: the student's population. */
  bell: { mean: number; sd: number; population: Population } | null
  /** «Línea en el tiempo»: one point per school year. */
  timeline: { year: number; value: number; band: string | null; band_color: ScreeningColor | null }[] | null
}

export interface ReadingCondition {
  source: SourceRef & { name: string | null }
  operator: CrossingOperator
  value: string | number
  /** The level's name, for a level condition. */
  value_label: string | null
}

export interface StudentReading {
  id: number
  name: string
  reading: string
  conditions: ReadingCondition[]
}

export interface StudentIndicators {
  indicators: StudentIndicator[]
  /** Null when the viewer may not see crossings (a teacher). */
  crossings: StudentReading[] | null
}

export interface GroupIndicator {
  id: number
  name: string
  calculation: IndicatorCalculation
  display_places: IndicatorDisplayPlace[]
  scale: Scale | null
  bands: (ShownBand & { count: number })[]
  group_size: number
  students_with_data: number
  /** Sorted by value; each with who it is, for hover and tap (R13). */
  points: { value: number; student_id: number; name: string }[] | null
}

export interface GroupIndicators {
  school_year: number
  indicators: GroupIndicator[]
  /** Only a count (no badge, no names); null for a teacher. */
  crossings: { students_count: number; readings: { id: number; name: string; count: number }[] } | null
}

export async function fetchStudentIndicators(studentId: number): Promise<StudentIndicators> {
  const { data } = await api.get<{ data: StudentIndicators }>(`/api/v1/students/${studentId}/indicators`)
  return data.data
}

export async function fetchGroupIndicators(groupId: number): Promise<GroupIndicators> {
  const { data } = await api.get<{ data: GroupIndicators }>(`/api/v1/groups/${groupId}/indicators`)
  return data.data
}

/** For the subtle badge in lists with names: how many crossings each student reaches. */
export async function fetchCrossingMatches(): Promise<Map<number, number>> {
  const { data } = await api.get<{ data: { student_id: number; count: number }[] }>("/api/v1/crossings/matches")
  return new Map(data.data.map((row) => [row.student_id, row.count]))
}
