import { api } from "@/lib/api"
import type { AssessmentType } from "@/types"
import type { ObjectiveCoverage } from "@/features/annual-plans/annualPlansApi"

/**
 * Data layer for «Mis clases» and «Mis evaluaciones» (ClickUp 1dfd3mc6fjv,
 * delivery 1): a teacher's accumulated classes and assessments, with filters.
 * Who may list them is decided by the server (ClassSessionPolicy::listOwn,
 * AssessmentPolicy::listOwn); the filter options come from the same response.
 */

interface NamedRef {
  id: number
  name: string
}

export interface MyWorkGroupRef extends NamedRef {
  /** The group's grade («generación»), if it has one. */
  grade: string | null
}

export interface MyClassRow {
  id: number
  title: string
  date: string
  status: "planned" | "delivered" | "cancelled"
  closing_result: ObjectiveCoverage | null
  group: MyWorkGroupRef | null
  subject: NamedRef | null
}

export interface MyAssessmentRow {
  id: number
  purpose: string | null
  type: AssessmentType
  administered_at: string | null
  group: MyWorkGroupRef | null
  subject: NamedRef | null
}

export interface MyWorkFilterOptions {
  groups: NamedRef[]
  grades: { id: number; label: string }[]
  subjects: NamedRef[]
}

export interface MyWorkPage<Row> {
  data: Row[]
  meta: { current_page: number; last_page: number; per_page: number; total: number }
  filters: MyWorkFilterOptions
}

export interface MyWorkFilters {
  group_id?: string
  school_grade_id?: string
  subject_id?: string
  status?: string
  type?: string
  page?: string
}

function params(filters: MyWorkFilters): Record<string, string> {
  return Object.fromEntries(Object.entries(filters).filter(([, value]) => value)) as Record<string, string>
}

export async function fetchMyClassSessions(filters: MyWorkFilters = {}): Promise<MyWorkPage<MyClassRow>> {
  const { data } = await api.get<MyWorkPage<MyClassRow>>("/api/v1/my-class-sessions", { params: params(filters) })
  return data
}

export async function fetchMyAssessments(filters: MyWorkFilters = {}): Promise<MyWorkPage<MyAssessmentRow>> {
  const { data } = await api.get<MyWorkPage<MyAssessmentRow>>("/api/v1/my-assessments", { params: params(filters) })
  return data
}

/** Where a teacher's class and assessment screens send them back to. */
export const MY_CLASSES_PATH = "/mis-clases"
export const MY_ASSESSMENTS_PATH = "/mis-evaluaciones"

/** Query flag on the group's assessments screen when opened from «Mis evaluaciones». */
export const FROM_MY_ASSESSMENTS = "mis-evaluaciones"

export function groupAssessmentsPath(groupId: number): string {
  return `/clases/${groupId}/evaluaciones?desde=${FROM_MY_ASSESSMENTS}`
}
