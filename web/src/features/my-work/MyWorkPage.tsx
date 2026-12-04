import { useEffect, useState } from "react"
import { Link, useSearchParams } from "react-router-dom"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { EmptyState } from "@/components/ui/empty-state"
import { Label } from "@/components/ui/label"
import { PageHeader } from "@/components/ui/page-header"
import { SectionCard } from "@/components/ui/section-card"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table"
import { classPath, closingLabels } from "@/features/classes/classesApi"
import { formatShortDate } from "@/lib/utils"
import { assessmentTypeLabels, type AssessmentType } from "@/types"
import {
  fetchMyAssessments,
  fetchMyClassSessions,
  groupAssessmentsPath,
  type MyAssessmentRow,
  type MyClassRow,
  type MyWorkFilters,
  type MyWorkPage as MyWorkPageData,
} from "./myWorkApi"

const SELECT_CLASS =
  "h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"

const classStatusLabels: Record<MyClassRow["status"], string> = {
  planned: "Confirmada",
  delivered: "Dada",
  cancelled: "Cancelada",
}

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
 */
export function MyWorkPage({ kind }: { kind: Kind }) {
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

  return (
    <div className="grid gap-6">
      <PageHeader
        title={isClasses ? "Mis clases" : "Mis evaluaciones"}
        description={`Todas tus ${noun}, de todos tus grupos y de todos los años.`}
      />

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

      <SectionCard title={isClasses ? "Clases" : "Evaluaciones"} bare>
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
              <ClassesTable rows={page.data as MyClassRow[]} />
            ) : (
              <AssessmentsTable rows={page.data as MyAssessmentRow[]} />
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

function groupAndSubject(row: MyClassRow | MyAssessmentRow): string {
  const group = row.group ? [row.group.name, row.group.grade].filter(Boolean).join(" · ") : null
  return [row.subject?.name, group].filter(Boolean).join(" · ") || "—"
}

function ClassesTable({ rows }: { rows: MyClassRow[] }) {
  return (
    <Table>
      <TableHeader>
        <TableRow>
          <TableHead>Clase</TableHead>
          <TableHead>Materia y grupo</TableHead>
          <TableHead>Fecha</TableHead>
          <TableHead>Estado</TableHead>
        </TableRow>
      </TableHeader>
      <TableBody>
        {rows.map((row) => (
          <TableRow key={row.id}>
            <TableCell className="font-medium">
              <Link className="text-primary underline-offset-2 hover:underline" to={classPath(row.id)}>
                {row.title}
              </Link>
            </TableCell>
            <TableCell>{groupAndSubject(row)}</TableCell>
            <TableCell>{formatShortDate(row.date)}</TableCell>
            <TableCell>
              {row.status === "cancelled" ? (
                <Badge>Cancelada</Badge>
              ) : row.closing_result ? (
                <Badge tone="success">Cerrada · {closingLabels[row.closing_result]}</Badge>
              ) : (
                <Badge tone="info">{classStatusLabels[row.status]}</Badge>
              )}
            </TableCell>
          </TableRow>
        ))}
      </TableBody>
    </Table>
  )
}

function AssessmentsTable({ rows }: { rows: MyAssessmentRow[] }) {
  return (
    <Table>
      <TableHeader>
        <TableRow>
          <TableHead>Evaluación</TableHead>
          <TableHead>Tipo</TableHead>
          <TableHead>Materia y grupo</TableHead>
          <TableHead>Fecha</TableHead>
        </TableRow>
      </TableHeader>
      <TableBody>
        {rows.map((row) => (
          <TableRow key={row.id}>
            <TableCell className="font-medium">
              {row.group ? (
                <Link className="text-primary underline-offset-2 hover:underline" to={groupAssessmentsPath(row.group.id)}>
                  {row.purpose || assessmentTypeLabels[row.type as AssessmentType]}
                </Link>
              ) : (
                row.purpose || assessmentTypeLabels[row.type as AssessmentType]
              )}
            </TableCell>
            <TableCell>{assessmentTypeLabels[row.type as AssessmentType]}</TableCell>
            <TableCell>{groupAndSubject(row)}</TableCell>
            <TableCell>{formatShortDate(row.administered_at)}</TableCell>
          </TableRow>
        ))}
      </TableBody>
    </Table>
  )
}

function FilterSelect({
  id,
  label,
  value,
  onChange,
  options,
  all,
}: {
  id: string
  label: string
  value: string
  onChange: (value: string) => void
  options: { value: string; label: string }[]
  all: string
}) {
  return (
    <div className="grid gap-1.5">
      <Label htmlFor={id}>{label}</Label>
      <select id={id} className={SELECT_CLASS} value={value} onChange={(event) => onChange(event.target.value)}>
        <option value="">{all}</option>
        {options.map((option) => (
          <option key={option.value} value={option.value}>
            {option.label}
          </option>
        ))}
      </select>
    </div>
  )
}
