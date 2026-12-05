import { useEffect, useState } from "react"
import { useLocation, useSearchParams } from "react-router-dom"
import { Button } from "@/components/ui/button"
import { EmptyState } from "@/components/ui/empty-state"
import { PageHeader } from "@/components/ui/page-header"
import { SectionCard } from "@/components/ui/section-card"
import { useAuth } from "@/features/auth/AuthContext"
import { canListOwnWork } from "@/lib/permissions"
import { NoAccessPage } from "@/pages/NoAccessPage"
import { assessmentTypeLabels } from "@/types"
import {
  classStatusLabels,
  fetchMyAssessments,
  fetchMyClassSessions,
  type MyAssessmentRow,
  type MyClassRow,
  type MyWorkFilters,
  type MyWorkPage as MyWorkPageData,
  type ListReturnState,
} from "./myWorkApi"
import { AssessmentsTable, ClassesTable, FilterSelect } from "./workTables"
import { WorkTabs } from "./WorkTabs"

type Kind = "classes" | "assessments"

/** URL query key (Spanish, visible to the user) → API filter. */
const PARAMS: { key: string; filter: keyof MyWorkFilters }[] = [
  { key: "grupo", filter: "group_id" },
  { key: "generacion", filter: "school_grade_id" },
  { key: "materia", filter: "subject_id" },
  { key: "estado", filter: "status" },
  { key: "tipo", filter: "type" },
  { key: "pagina", filter: "page" },
]

/**
 * «Mis clases» and «Mis evaluaciones» (ClickUp 1dfd3mc6fjv, delivery 1): the
 * teacher's own classes and assessments, accumulated, with filters by group,
 * generación (the group's grade), subject and the class status or assessment
 * type. The filters live in the URL so «volver» from a class keeps them.
 *
 * Delivery 3: it is the «Mis clases» / «Mis evaluaciones» tab of the
 * teacher's «Clases» / «Evaluaciones» entry. Any other role that types the
 * address gets the usual «no disponible» screen (PA-119), never an error —
 * the server would answer 403 anyway (ClassSessionPolicy::listOwn).
 */
export function MyWorkPage({ kind }: { kind: Kind }) {
  const { user } = useAuth()
  if (!canListOwnWork(user)) return <NoAccessPage />
  return <MyWorkList kind={kind} />
}

function MyWorkList({ kind }: { kind: Kind }) {
  const location = useLocation()
  const [params, setParams] = useSearchParams()
  const [page, setPage] = useState<MyWorkPageData<MyClassRow> | MyWorkPageData<MyAssessmentRow> | null>(null)
  const [error, setError] = useState(false)

  const filters: MyWorkFilters = {}
  for (const { key, filter } of PARAMS) {
    const value = params.get(key)
    if (value) filters[filter] = value
  }
  const query = JSON.stringify(filters)

  useEffect(() => {
    let active = true
    const current = JSON.parse(query) as MyWorkFilters
    const request = kind === "classes" ? fetchMyClassSessions(current) : fetchMyAssessments(current)
    request
      .then((data) => {
        if (!active) return
        setError(false)
        setPage(data)
      })
      .catch(() => active && setError(true))
    return () => {
      active = false
    }
  }, [kind, query])

  function setParam(key: string, value: string) {
    const next = new URLSearchParams(params)
    if (value) next.set(key, value)
    else next.delete(key)
    if (key !== "pagina") next.delete("pagina")
    setParams(next, { replace: true })
  }

  const isClasses = kind === "classes"
  const noun = isClasses ? "clases" : "evaluaciones"
  const options = page?.filters
  const filtered = PARAMS.some(({ key }) => key !== "pagina" && params.get(key))
  // What a class or an assessment opened from here goes back to: this list,
  // with its filters and page (R2).
  const back: ListReturnState = { from: `${location.pathname}${location.search}` }

  return (
    <div className="grid gap-6">
      <PageHeader
        title={isClasses ? "Clases" : "Evaluaciones"}
        description={`Todas tus ${noun}, de todos tus grupos y de todos los años.`}
      />
      <WorkTabs section={kind} active="list" />

      <SectionCard title="Filtrar">
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <FilterSelect
            id="my-work-group"
            label="Grupo"
            value={params.get("grupo") ?? ""}
            onChange={(value) => setParam("grupo", value)}
            options={options?.groups.map((group) => ({ value: String(group.id), label: group.name })) ?? []}
            all="Todos los grupos"
          />
          <FilterSelect
            id="my-work-grade"
            label="Generación"
            value={params.get("generacion") ?? ""}
            onChange={(value) => setParam("generacion", value)}
            options={options?.grades.map((grade) => ({ value: String(grade.id), label: grade.label })) ?? []}
            all="Todas las generaciones"
          />
          <FilterSelect
            id="my-work-subject"
            label="Materia"
            value={params.get("materia") ?? ""}
            onChange={(value) => setParam("materia", value)}
            options={options?.subjects.map((subject) => ({ value: String(subject.id), label: subject.name })) ?? []}
            all="Todas las materias"
          />
          {isClasses ? (
            <FilterSelect
              id="my-work-status"
              label="Estado"
              value={params.get("estado") ?? ""}
              onChange={(value) => setParam("estado", value)}
              options={Object.entries(classStatusLabels).map(([value, label]) => ({ value, label }))}
              all="Todos los estados"
            />
          ) : (
            <FilterSelect
              id="my-work-type"
              label="Tipo de evaluación"
              value={params.get("tipo") ?? ""}
              onChange={(value) => setParam("tipo", value)}
              options={Object.entries(assessmentTypeLabels).map(([value, label]) => ({ value, label }))}
              all="Todos los tipos"
            />
          )}
        </div>
      </SectionCard>

      <SectionCard title={isClasses ? "Listado de clases" : "Listado de evaluaciones"} bare>
        {error ? (
          <p role="alert" className="px-6 pb-6 text-sm text-destructive">
            No pudimos cargar tus {noun}.
          </p>
        ) : !page ? (
          <p className="px-6 pb-6 text-sm text-muted-foreground">Cargando…</p>
        ) : page.data.length === 0 ? (
          <div className="px-6 pb-6">
            <EmptyState
              message={filtered ? `No hay ${noun} con estos filtros.` : `Todavía no tenés ${noun}.`}
            />
          </div>
        ) : (
          <>
            {isClasses ? (
              <ClassesTable rows={page.data as MyClassRow[]} linkState={back} />
            ) : (
              <AssessmentsTable rows={page.data as MyAssessmentRow[]} linkState={back} />
            )}
            <div className="flex flex-wrap items-center justify-between gap-2 px-6 pb-6 pt-4 text-sm text-muted-foreground">
              <span>
                Página {page.meta.current_page} de {page.meta.last_page} ({page.meta.total} {noun})
              </span>
              {page.meta.last_page > 1 && (
                <div className="flex gap-2">
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => setParam("pagina", String(page.meta.current_page - 1))}
                    disabled={page.meta.current_page <= 1}
                  >
                    Anterior
                  </Button>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => setParam("pagina", String(page.meta.current_page + 1))}
                    disabled={page.meta.current_page >= page.meta.last_page}
                  >
                    Siguiente
                  </Button>
                </div>
              )}
            </div>
          </>
        )}
      </SectionCard>
    </div>
  )
}
