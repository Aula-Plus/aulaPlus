import { api } from "@/lib/api"

/**
 * PTP/PEI as the student's personal program (screen 06, ClickUp 1dfd3mc4bgc
 * delivery 4, PA-177). Who may list, read, create and edit is decided by the
 * server (PersonalProgramPolicy); `situation_summary` is absent from the JSON
 * for a teacher (field-level, CLAUDE.md rule 11).
 */

export type PersonalProgramType = "support" | "enrichment"

export const personalProgramTypeLabels: Record<PersonalProgramType, string> = {
  support: "Apoyo",
  enrichment: "Enriquecimiento curricular",
}

/** P06-PTP-05: what each type means. */
export const personalProgramTypeHelp: Record<PersonalProgramType, string> = {
  support:
    "Ajusta cómo el alumno llega al objetivo del programa, o le da objetivos propios en una materia.",
  enrichment: "Amplía el objetivo: el alumno va más allá de lo que el programa pide para su grado.",
}

interface Ref {
  id: number
  name: string
}

export interface PersonalProgramRow {
  id: number
  student: Ref
  group: Ref | null
  type: PersonalProgramType
  parts: { id: number; subject: { id: number; name: string | null } }[]
  effective_from: string
  annual_review: { school_year: number; reviewed_on: string | null; reviewed_by: string | null } | null
}

export interface PersonalProgramList {
  rows: PersonalProgramRow[]
  grades: { id: number; label: string }[]
  schoolYear: number
}

export interface PersonalProgramPart {
  id?: number
  subject: { id: number; name: string | null }
  objectives: string | null
  contents: string | null
  strategies: string | null
  achievement_indicator: string | null
  teacher_notes: string | null
}

export interface PersonalProgram {
  id: number
  student: { id: number; name: string }
  group: Ref | null
  type: PersonalProgramType
  effective_from: string
  co_teacher: Ref | null
  participants: string | null
  strengths: string | null
  prioritized_objectives: string | null
  attendance_mode: string | null
  /** Absent for a teacher. */
  situation_summary?: string | null
  parts: PersonalProgramPart[]
  can: { update: boolean; manage: boolean; edit_situation_summary: boolean }
  co_teacher_options: Ref[]
  updated_at: string | null
}

export interface StudentPersonalPrograms {
  data: {
    id: number
    type: PersonalProgramType
    effective_from: string
    co_teacher: Ref | null
    subjects: string[]
    can_update: boolean
  }[]
  can_create: boolean
  co_teacher_options: Ref[]
}

export type PartInput = { subject_id: number } & Partial<
  Pick<PersonalProgramPart, "objectives" | "contents" | "strategies" | "achievement_indicator" | "teacher_notes">
>

export interface PersonalProgramInput {
  student_id?: number
  type?: PersonalProgramType
  effective_from?: string
  co_teacher_id?: number
  participants?: string | null
  strengths?: string | null
  prioritized_objectives?: string | null
  attendance_mode?: string | null
  situation_summary?: string | null
  parts?: PartInput[]
}

export async function fetchPersonalPrograms(schoolGradeId?: string): Promise<PersonalProgramList> {
  const { data } = await api.get<{
    data: PersonalProgramRow[]
    filters: { grades: { id: number; label: string }[] }
    school_year: number
  }>("/api/v1/personal-programs", { params: schoolGradeId ? { school_grade_id: schoolGradeId } : {} })
  return { rows: data.data, grades: data.filters.grades, schoolYear: data.school_year }
}

export async function fetchStudentPersonalPrograms(studentId: number): Promise<StudentPersonalPrograms> {
  const { data } = await api.get<StudentPersonalPrograms>(`/api/v1/students/${studentId}/personal-programs`)
  return data
}

export async function fetchPersonalProgram(id: number): Promise<PersonalProgram> {
  const { data } = await api.get<{ data: PersonalProgram }>(`/api/v1/personal-programs/${id}`)
  return data.data
}

export async function createPersonalProgram(input: PersonalProgramInput): Promise<PersonalProgram> {
  const { data } = await api.post<{ data: PersonalProgram }>("/api/v1/personal-programs", input)
  return data.data
}

export async function updatePersonalProgram(id: number, input: PersonalProgramInput): Promise<PersonalProgram> {
  const { data } = await api.patch<{ data: PersonalProgram }>(`/api/v1/personal-programs/${id}`, input)
  return data.data
}

export function personalProgramPath(id: number): string {
  return `/ptp-pei/${id}`
}

export function newPersonalProgramPath(studentId: number): string {
  return `/ptp-pei/nuevo?alumno=${studentId}`
}
