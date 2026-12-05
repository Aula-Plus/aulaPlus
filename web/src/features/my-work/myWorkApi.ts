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

/** Spanish label of each class status (the filter and the badge). */
export const classStatusLabels: Record<MyClassRow["status"], string> = {
  planned: "Confirmada",
  delivered: "Dada",
  cancelled: "Cancelada",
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

/**
 * Delivery 2: the classes and assessments of a group (its profile) or of a
 * student (their profile), for Psicopedagogía and Dirección. The server
 * decides who may list them (ClassSessionPolicy::listSchoolWide,
 * AssessmentPolicy::listSchoolWide).
 */
export type WorkScope = { kind: "group"; id: number } | { kind: "student"; id: number }

function scopePath(scope: WorkScope): string {
  return scope.kind === "group" ? `/api/v1/groups/${scope.id}/work` : `/api/v1/students/${scope.id}/work`
}

export async function fetchScopedClassSessions(scope: WorkScope, filters: MyWorkFilters = {}): Promise<MyWorkPage<MyClassRow>> {
  const { data } = await api.get<MyWorkPage<MyClassRow>>(`${scopePath(scope)}/class-sessions`, { params: params(filters) })
  return data
}

export async function fetchScopedAssessments(scope: WorkScope, filters: MyWorkFilters = {}): Promise<MyWorkPage<MyAssessmentRow>> {
  const { data } = await api.get<MyWorkPage<MyAssessmentRow>>(`${scopePath(scope)}/assessments`, { params: params(filters) })
  return data
}

/** Where a teacher's class and assessment screens send them back to. */
export const MY_CLASSES_PATH = "/mis-clases"
export const MY_ASSESSMENTS_PATH = "/mis-evaluaciones"

/** «Nueva evaluación» tab of «Evaluaciones» (ClickUp 1dfd3mc6fjv, delivery 3). */
export const NEW_ASSESSMENT_PATH = "/nueva-evaluacion"

/**
 * Router state a list passes to the screen it opens, so «volver» comes back
 * to the same list with its filters and page (ClickUp 1dfd3mc6fjv, R2).
 */
export interface ListReturnState {
  from: string
}

/**
 * Where «volver» goes: the list (with its query string) the screen was opened
 * from, when it is the expected list; otherwise that list without filters.
 * Only an in-app path under `base` is accepted.
 */
export function returnPath(state: unknown, base: string): string {
  const from = (state as Partial<ListReturnState> | null)?.from
  if (typeof from !== "string") return base
  return from === base || from.startsWith(`${base}?`) ? from : base
}

/** Query flag on the group's assessments screen when opened from «Mis evaluaciones». */
export const FROM_MY_ASSESSMENTS = "mis-evaluaciones"

export function groupAssessmentsPath(groupId: number): string {
  return `/clases/${groupId}/evaluaciones?desde=${FROM_MY_ASSESSMENTS}`
}

/** Query value of `?ver=` in the group profile that opens its assessments list. */
export const WORK_VIEW_ASSESSMENTS = "evaluaciones"

/**
 * Where Psicopedagogía and Dirección go back to from a class or an assessment
 * (delivery 2): the list of the group's classes and assessments, in the
 * «Programa y cobertura» tab of its profile.
 */
export function groupWorkPath(groupId: number, kind: "classes" | "assessments" = "classes"): string {
  const base = `/clases/${groupId}/seguimiento?solapa=programa`
  return kind === "assessments" ? `${base}&ver=${WORK_VIEW_ASSESSMENTS}` : base
}
