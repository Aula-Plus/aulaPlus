import { useCallback, useEffect, useState } from "react"
import { useParams, useSearchParams } from "react-router-dom"
import { Users } from "lucide-react"
import { useAuth } from "@/features/auth/AuthContext"
import { canManageScreeningTests, canRecalculateScreeningTestApplication, isSchoolWideStaff } from "@/lib/permissions"
import { EmptyState } from "@/components/ui/empty-state"
import { PageHeader } from "@/components/ui/page-header"
import { ClosedYearNotice } from "@/features/school-year/ClosedYearNotice"
import { RowLink } from "@/components/ui/row-link"
import { SectionCard } from "@/components/ui/section-card"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table"
import type { Comment, CommentCategory, GroupTracking } from "@/types"
import { CommentsPanel } from "./CommentsPanel"
import { GroupAccommodationsSummary } from "./GroupAccommodationsSummary"
import { GroupResourcesCard } from "@/features/resources/GroupResourcesCard"
import {
  GroupIndicatorsSection,
  groupHasCrossingsContent,
  useGroupIndicators,
} from "@/features/indicators/GroupIndicatorsSection"
import { GroupUpcomingSection } from "@/features/groups/GroupUpcomingSection"
import { WORK_VIEW_ASSESSMENTS } from "@/features/my-work/myWorkApi"
import { WorkListSection } from "@/features/my-work/WorkListSection"
import { GroupOpenAlerts } from "./GroupOpenAlerts"
import { GroupOverdueFollowUps } from "./GroupOverdueFollowUps"
import { GroupPerformanceChart } from "./GroupPerformanceChart"
import * as trackingApi from "./trackingApi"
import type { CommentInput } from "./trackingApi"
import { cn } from "@/lib/utils"

type TabKey =
  | "students"
  | "follow-up"
  | "comments"
  | "accommodations"
  | "program"
  | "evolution"
  | "crossings"
  | "resources"

// Screen 03 of the living document, with the blocks that exist today (ClickUp
// 1dfd3mc2wwy, Eitán 29/11/2026). «Programa y cobertura» shows «Próximas
// clases» and, for Psicopedagogía and Dirección, every class and assessment of
// the group with filters (ClickUp 1dfd3mc6fjv) until the coverage is built (Eitán 03/12; how the tab is arranged
// then is still to be decided). «Cruces» holds «Indicadores del grupo» and
// shows only when there is something in it (Eitán, 05/12, ClickUp
// 1dfd3mc4bgp). Anything new on this screen goes inside a tab.
const TABS: { key: TabKey; label: string; param: string }[] = [
  { key: "students", label: "Alumnos", param: "alumnos" },
  { key: "follow-up", label: "Seguimiento", param: "seguimiento" },
  { key: "comments", label: "Comentarios", param: "comentarios" },
  { key: "accommodations", label: "Ajustes activos", param: "ajustes" },
  { key: "program", label: "Programa y cobertura", param: "programa" },
  { key: "evolution", label: "Evolución", param: "evolucion" },
  { key: "crossings", label: "Cruces", param: "cruces" },
  { key: "resources", label: "Recursos disponibles", param: "recursos" },
]

/** The tab named in `?solapa=` (e.g. «Próximas clases» opens «programa»). */
function tabFromParam(param: string | null): TabKey {
  return TABS.find((item) => item.param === param)?.key ?? "students"
}

const SUPPORT_DOT_LABEL = "Tiene ajuste vigente, PTP o acompañante"

export function GroupTrackingPage() {
  const { id } = useParams<{ id: string }>()
  const groupId = Number(id)
  const { user } = useAuth()
  // Dirección reaches the applications too, to «Recalcular con el nivel actual».
  const canScreen = canManageScreeningTests(user) || canRecalculateScreeningTestApplication(user)
  // PA-141: Psicopedagogía and Dirección see a dot per name; a teacher sees
  // only the name and «Ver alumno» (the API omits the flag for them).
  const showSupportDot = isSchoolWideStaff(user)

  const [searchParams, setSearchParams] = useSearchParams()
  const indicators = useGroupIndicators(groupId)
  // Shown when it has something, or when loading it failed (so the failure is seen).
  const showCrossings = groupHasCrossingsContent(indicators.data) || (indicators.error !== null && indicators.data === null)
  const visibleTabs = TABS.filter((item) => item.key !== "crossings" || showCrossings)
  const requestedTab = tabFromParam(searchParams.get("solapa"))
  const tab = requestedTab === "crossings" && !showCrossings ? "students" : requestedTab
  const [tracking, setTracking] = useState<GroupTracking | null>(null)
  const [comments, setComments] = useState<Comment[] | null>(null)
  const [categories, setCategories] = useState<CommentCategory[]>([])
  const [error, setError] = useState<string | null>(null)

  function selectTab(key: TabKey) {
    const param = TABS.find((item) => item.key === key)?.param ?? "alumnos"
    setSearchParams(
      (current) => {
        const next = new URLSearchParams(current)
        next.set("solapa", param)
        return next
      },
      { replace: true },
    )
  }

  const loadTracking = useCallback(() => {
    return trackingApi
      .fetchGroupTracking(groupId)
      .then((data) => setTracking(data))
      .catch(() => setError("No pudimos cargar el perfil del grupo."))
  }, [groupId])

  const loadComments = useCallback(() => {
    return trackingApi
      .fetchGroupComments(groupId)
      .then((data) => setComments(data))
      .catch(() => setComments([]))
  }, [groupId])

  useEffect(() => {
    loadTracking()
    loadComments()
    trackingApi
      .fetchCommentCategories()
      .then(setCategories)
      .catch(() => setCategories([]))
  }, [loadTracking, loadComments])

  async function handleCreateComment(input: CommentInput) {
    await trackingApi.createGroupComment(groupId, input)
    await loadComments()
  }

  if (error) {
    return <p className="text-sm text-destructive">{error}</p>
  }

  if (!tracking) {
    return <p className="text-muted-foreground">Cargando…</p>
  }

  const { group } = tracking

  return (
    <div className="grid gap-6">
      <PageHeader backTo="/clases" backLabel="Volver a grupos" title={`Perfil del grupo — ${group.name}`}>
        {/* A shortcut to the «Programa y cobertura» tab of this same profile,
            never a page of its own (ClickUp 1dfd3mc2wwy, Eitán 03/12). */}
        <button
          type="button"
          className="text-sm font-medium text-primary underline-offset-4 hover:underline"
          onClick={() => selectTab("program")}
        >
          Próximas clases
        </button>
        <RowLink to={`/clases/${group.id}/evaluaciones`}>Evaluaciones</RowLink>
        {canScreen && <RowLink to={`/clases/${group.id}/pruebas-de-sondeo`}>Screenings</RowLink>}
      </PageHeader>

      <ClosedYearNotice group={group} />

      <div role="tablist" aria-label="Secciones del grupo" className="flex flex-wrap gap-1 border-b">
        {visibleTabs.map((item) => (
          <button
            key={item.key}
            type="button"
            role="tab"
            id={`tab-${item.key}`}
            aria-selected={tab === item.key}
            aria-controls={`panel-${item.key}`}
            onClick={() => selectTab(item.key)}
            className={cn(
              "-mb-px border-b-2 px-3 py-2 text-sm font-medium",
              tab === item.key
                ? "border-primary text-foreground"
                : "border-transparent text-muted-foreground hover:text-foreground",
            )}
          >
            {item.label}
          </button>
        ))}
      </div>

      <div role="tabpanel" id={`panel-${tab}`} aria-labelledby={`tab-${tab}`} className="grid gap-6">
        {tab === "students" && (
          <SectionCard title="Alumnos" bare={tracking.students.length > 0}>
            {tracking.students.length === 0 ? (
              <EmptyState icon={Users} message="El grupo no tiene alumnos." />
            ) : (
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead className="pl-6">Nombre</TableHead>
                    <TableHead className="pr-6" />
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {tracking.students.map((student) => (
                    <TableRow key={student.id}>
                      <TableCell className="pl-6 font-medium">
                        <span className="inline-flex items-center gap-2">
                          {student.full_name}
                          {/* PA-141: a dot with no number nor text, explained on hover. */}
                          {showSupportDot && student.has_support && (
                            <span
                              role="img"
                              aria-label={SUPPORT_DOT_LABEL}
                              title={SUPPORT_DOT_LABEL}
                              className="inline-block size-2 rounded-full bg-primary"
                            />
                          )}
                        </span>
                      </TableCell>
                      <TableCell className="pr-6 text-right">
                        <RowLink to={`/alumnos/${student.id}/seguimiento`}>Ver alumno</RowLink>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            )}
          </SectionCard>
        )}

        {tab === "follow-up" && (
          <>
            <GroupOpenAlerts
              groupId={group.id}
              studentNames={Object.fromEntries(tracking.students.map((s) => [s.id, s.full_name]))}
            />

            <GroupOverdueFollowUps groupId={group.id} />
          </>
        )}

        {tab === "comments" && (
          <CommentsPanel
            comments={comments ?? []}
            onCreate={handleCreateComment}
            title="Comentarios del grupo"
            categories={categories}
          />
        )}

        {tab === "accommodations" && <GroupAccommodationsSummary groupId={group.id} />}

        {tab === "program" && (
          <>
            <GroupUpcomingSection groupId={group.id} />
            {/* Every class and assessment of the group, with filters, for
                Psicopedagogía and Dirección (ClickUp 1dfd3mc6fjv, delivery 2).
                A teacher has «Mis clases» and «Mis evaluaciones» instead. */}
            {isSchoolWideStaff(user) && (
              <WorkListSection
                scope={{ kind: "group", id: group.id }}
                initialKind={searchParams.get("ver") === WORK_VIEW_ASSESSMENTS ? "assessments" : "classes"}
              />
            )}
          </>
        )}

        {tab === "crossings" && (
          <GroupIndicatorsSection data={indicators.data} error={indicators.error} onRetry={indicators.retry} />
        )}

        {tab === "evolution" && <GroupPerformanceChart groupId={group.id} studentCount={tracking.students.length} />}

        {/* Always there, also empty: the teacher has where to load the first resource (Eitán, 03/12). */}
        {tab === "resources" && <GroupResourcesCard groupId={group.id} />}
      </div>
    </div>
  )
}
