import { api } from "@/lib/api"
import type { AssessmentType } from "@/types"

/**
 * «Próximas clases y evaluaciones» of a group (PA-124, ClickUp 1dfd3mc56kp
 * entrega 2): the next two weeks, to open each one and «Seguir» it. The
 * server lists only what the caller can already see.
 */
export interface UpcomingClass {
  id: number
  title: string | null
  subject: { id: number; name: string } | null
  date: string
  time: string | null
  followed: boolean
}

export interface UpcomingAssessment {
  id: number
  type: AssessmentType
  subject: { id: number; name: string } | null
  date: string
  followed: boolean
}

export interface GroupUpcoming {
  group: { id: number; name: string }
  from: string
  until: string
  classes: UpcomingClass[]
  assessments: UpcomingAssessment[]
}

/**
 * Path of the group's «Próximas clases y evaluaciones»: the «Programa y
 * cobertura» tab of the group profile (ClickUp 1dfd3mc2wwy, Eitán 03/12).
 */
export function groupUpcomingPath(groupId: number): string {
  return `/clases/${groupId}/seguimiento?solapa=programa`
}

export async function fetchGroupUpcoming(groupId: number): Promise<GroupUpcoming> {
  const { data } = await api.get<{ data: GroupUpcoming }>(`/api/v1/groups/${groupId}/upcoming`)
  return data.data
}
