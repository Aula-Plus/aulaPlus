import { api } from "@/lib/api"
import type {
  AccommodationCategory,
  AccommodationInboxRow,
  AccommodationInboxStatus,
  AnnualReviewRow,
  InboxReportProposals,
} from "@/types"

// «Ajustes y PTP» (screen 06, ClickUp 1dfd3mc4bgc). Psychopedagogy only: the
// server answers 403 to anyone else (AccommodationPolicy::viewInbox,
// StudentAnnualReviewPolicy).

export interface InboxFilters {
  status?: AccommodationInboxStatus
  group_id?: number
  category?: AccommodationCategory | "none"
  page?: number
}

/** What is listed per student below «Te toca»: in force by default. */
export type InboxStudentsStatus = Extract<AccommodationInboxStatus, "in_force" | "rejected" | "inactive">

/** One student of «Vigentes por alumno», with the accommodations listed. */
export interface InboxStudent {
  student: { id: number; name: string }
  group: { id: number; name: string } | null
  count: number
  accommodations: AccommodationInboxRow[]
}

/**
 * The inbox in two parts (PA-144, delivery 3): «Te toca» (the open proposals
 * and the reports with accommodations to review) and, below, the students
 * with their accommodations — in force, or rejected / switched off when the
 * status filter asks for them (`students_status`, null when it asks for an
 * open state).
 */
export interface AccommodationInbox {
  to_do: AccommodationInboxRow[]
  report_proposals: InboxReportProposals[]
  students_status: InboxStudentsStatus | null
  students: InboxStudent[]
  /** 25 students per page (AccommodationInboxController::PER_PAGE). */
  meta: { current_page: number; last_page: number; total: number }
}

export async function fetchAccommodationInbox(filters: InboxFilters = {}): Promise<AccommodationInbox> {
  const { data } = await api.get<AccommodationInbox>("/api/v1/accommodation-inbox", { params: filters })
  return data
}

export async function fetchAnnualReviews(): Promise<{ rows: AnnualReviewRow[]; schoolYear: number }> {
  const { data } = await api.get<{ data: AnnualReviewRow[]; meta: { school_year: number } }>(
    "/api/v1/annual-reviews",
  )
  return { rows: data.data, schoolYear: data.meta.school_year }
}

/** How many students still lack this year's review (the one Inicio row). */
export async function fetchPendingAnnualReviews(): Promise<number> {
  const { data } = await api.get<{ data: { count: number } }>("/api/v1/annual-reviews/pending")
  return data.data.count
}

export async function markAnnualReview(
  studentId: number,
): Promise<{ reviewed_on: string; reviewed_by_name: string | null; school_year: number }> {
  const { data } = await api.post<{
    data: { reviewed_on: string; reviewed_by_name: string | null; school_year: number }
  }>(`/api/v1/students/${studentId}/annual-review`)
  return data.data
}
