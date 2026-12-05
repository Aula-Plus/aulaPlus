import { api } from "@/lib/api"

/** A grade within a school year with two or more groups (screen 05). */
export interface ComparisonOption {
  school_grade_id: number
  school_grade: string | null
  school_year: number
  groups: { id: number; name: string }[]
}

export interface ComparedGroup {
  id: number
  name: string
  student_count: number
  /**
   * `average` is the mean of the numeric scores; null when the subject only
   * has scale-level results (Primaria): a level is never turned into a number.
   * `levels` counts those results by level, in the scale's order (empty
   * without level results). `school_average` is the mean through the school's
   * own equivalence, only when the school shows the number (PA-094).
   */
  subject_averages: {
    subject_id: number
    subject_name: string
    average: number | null
    results_count: number
    level_results_count: number
    levels: { name: string; count: number }[]
    school_average: number | null
  }[]
  accommodations_by_type: { type: string; category: string | null; student_count: number }[]
  screenings: {
    screening_test_type_id: number
    name: string
    application_date: string | null
    bands: { name: string; count: number }[]
  }[]
}

export interface GroupComparison {
  school_grade: string | null
  school_year: number
  groups: ComparedGroup[]
}

export async function fetchComparisonOptions(): Promise<ComparisonOption[]> {
  const { data } = await api.get<{ data: ComparisonOption[] }>("/api/v1/group-comparison/options")
  return data.data
}

export async function fetchGroupComparison(schoolGradeId: number, schoolYear: number): Promise<GroupComparison> {
  const { data } = await api.get<{ data: GroupComparison }>("/api/v1/group-comparison", {
    params: { school_grade_id: schoolGradeId, school_year: schoolYear },
  })
  return data.data
}
