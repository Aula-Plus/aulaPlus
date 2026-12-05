import { useEffect, useState } from "react"
import { Button } from "@/components/ui/button"
import { EmptyState } from "@/components/ui/empty-state"
import { SectionCard } from "@/components/ui/section-card"
import { cn } from "@/lib/utils"
import { assessmentTypeLabels } from "@/types"
import {
  classStatusLabels,
  fetchScopedAssessments,
  fetchScopedClassSessions,
  type MyAssessmentRow,
  type MyClassRow,
  type MyWorkFilters,
  type MyWorkPage,
  type WorkScope,
} from "./myWorkApi"
import { AssessmentsTable, ClassesTable, FilterSelect } from "./workTables"

type Kind = "classes" | "assessments"

/**
 * The classes and assessments of a group (in the «Programa y cobertura» tab of
 * its profile) or of a student (in their profile), with filters (ClickUp
 * 1dfd3mc6fjv, delivery 2). Psicopedagogía and Dirección only read them; the
 * server decides who may list (ClassSessionPolicy::listSchoolWide,
 * AssessmentPolicy::listSchoolWide). A group's list has no group or
 * «generación» filter: both are fixed. A student's list keeps them, since the
 * student may have been in several groups.
 */
export function WorkListSection({ scope, initialKind = "classes" }: { scope: WorkScope; initialKind?: Kind }) {
  const [kind, setKind] = useState<Kind>(initialKind)
  const [filters, setFilters] = useState<MyWorkFilters>({})
  const [page, setPage] = useState<MyWorkPage<MyClassRow> | MyWorkPage<MyAssessmentRow> | null>(null)
  const [error, setError] = useState(false)

  const query = JSON.stringify(filters)
  const scopeKey = `${scope.kind}:${scope.id}`

  useEffect(() => {
    let active = true
    const current = JSON.parse(query) as MyWorkFilters
    const [scopeKind, scopeId] = scopeKey.split(":")
    const target: WorkScope = { kind: scopeKind as WorkScope["kind"], id: Number(scopeId) }
    const request = kind === "classes" ? fetchScopedClassSessions(target, current) : fetchScopedAssessments(target, current)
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
  }, [kind, query, scopeKey])

  function setFilter(key: keyof MyWorkFilters, value: string) {
    setFilters((current) => {
      const next: MyWorkFilters = { ...current, [key]: value || undefined }
      if (key !== "page") delete next.page
      return next
    })
  }

  function selectKind(next: Kind) {
    if (next === kind) return
    setKind(next)
    setFilters({})
  }

  const isClasses = kind === "classes"
  const noun = isClasses ? "clases" : "evaluaciones"
  const options = page?.filters
  const filtered = Object.entries(filters).some(([key, value]) => key !== "page" && value)
  const owner = scope.kind === "group" ? "de este grupo" : "de este alumno"
  const prefix = `work-${scope.kind}`

  return (
    <SectionCard title="Clases y evaluaciones" bare>
      <div className="grid gap-4 px-6 pb-4">
        {/* Says what this list is, apart from «Evaluaciones recientes» on the
            student's profile (ClickUp 1dfd3mc6fjv, F7). */}
        <p className="text-sm text-muted-foreground">
          {scope.kind === "student"
            ? "Todas las clases y evaluaciones de los grupos en que estuvo, de cualquier año, con filtros."
            : "Todas las clases y evaluaciones de este grupo, con filtros."}
        </p>
        <div role="group" aria-label="Qué ver" className="flex flex-wrap gap-1">
          {(["classes", "assessments"] as const).map((option) => (
            <Button
              key={option}
              type="button"
              size="sm"
              variant={kind === option ? "default" : "outline"}
              aria-pressed={kind === option}
              onClick={() => selectKind(option)}
            >
              {option === "classes" ? "Clases" : "Evaluaciones"}
            </Button>
          ))}
        </div>

        <div className={cn("grid gap-3 sm:grid-cols-2", scope.kind === "student" && "lg:grid-cols-4")}>
          {scope.kind === "student" && (
            <>
              <FilterSelect
                id={`${prefix}-group`}
                label="Grupo"
                value={filters.group_id ?? ""}
                onChange={(value) => setFilter("group_id", value)}
                options={options?.groups.map((group) => ({ value: String(group.id), label: group.name })) ?? []}
                all="Todos los grupos"
              />
              <FilterSelect
                id={`${prefix}-grade`}
                label="Generación"
                value={filters.school_grade_id ?? ""}
                onChange={(value) => setFilter("school_grade_id", value)}
                options={options?.grades.map((grade) => ({ value: String(grade.id), label: grade.label })) ?? []}
                all="Todas las generaciones"
              />
            </>
          )}
          <FilterSelect
            id={`${prefix}-subject`}
            label="Materia"
            value={filters.subject_id ?? ""}
            onChange={(value) => setFilter("subject_id", value)}
            options={options?.subjects.map((subject) => ({ value: String(subject.id), label: subject.name })) ?? []}
            all="Todas las materias"
          />
          {isClasses ? (
            <FilterSelect
              id={`${prefix}-status`}
              label="Estado"
              value={filters.status ?? ""}
              onChange={(value) => setFilter("status", value)}
              options={Object.entries(classStatusLabels).map(([value, label]) => ({ value, label }))}
              all="Todos los estados"
            />
          ) : (
            <FilterSelect
              id={`${prefix}-type`}
              label="Tipo de evaluación"
              value={filters.type ?? ""}
              onChange={(value) => setFilter("type", value)}
              options={Object.entries(assessmentTypeLabels).map(([value, label]) => ({ value, label }))}
              all="Todos los tipos"
            />
          )}
        </div>
      </div>

      {error ? (
        <p role="alert" className="px-6 pb-6 text-sm text-destructive">
          No pudimos cargar las {noun} {owner}.
        </p>
      ) : !page ? (
        <p className="px-6 pb-6 text-sm text-muted-foreground">Cargando…</p>
      ) : page.data.length === 0 ? (
        <div className="px-6 pb-6">
          <EmptyState message={filtered ? `No hay ${noun} con estos filtros.` : `Todavía no hay ${noun} ${owner}.`} />
        </div>
      ) : (
        <>
          {isClasses ? (
            <ClassesTable rows={page.data as MyClassRow[]} />
          ) : (
            <AssessmentsTable rows={page.data as MyAssessmentRow[]} assessmentHref={(groupId) => `/clases/${groupId}/evaluaciones`} />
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
                  onClick={() => setFilter("page", String(page.meta.current_page - 1))}
                  disabled={page.meta.current_page <= 1}
                >
                  Anterior
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setFilter("page", String(page.meta.current_page + 1))}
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
  )
}
