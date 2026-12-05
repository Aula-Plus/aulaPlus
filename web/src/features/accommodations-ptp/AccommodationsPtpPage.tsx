import { useCallback, useEffect, useMemo, useRef, useState } from "react"
import { Link, useSearchParams } from "react-router-dom"
import { Plus } from "lucide-react"
import { Badge, type BadgeTone } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import { ConfirmDialog } from "@/components/ui/confirm-dialog"
import { Dialog, DialogContent, DialogHeader, DialogTitle } from "@/components/ui/dialog"
import { EmptyState } from "@/components/ui/empty-state"
import { Label } from "@/components/ui/label"
import { PageHeader } from "@/components/ui/page-header"
import { SectionCard } from "@/components/ui/section-card"
import { SingleSelect } from "@/components/ui/single-select"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table"
import { useAuth } from "@/features/auth/AuthContext"
import { fetchGroups } from "@/features/groups/groupsApi"
import { fetchStudents } from "@/features/students/studentsApi"
import { AccommodationFormDialog } from "@/features/tracking/AccommodationFormDialog"
import { ProposalItem } from "@/features/tracking/AccommodationProposalsSection"
import { describeAccommodationScope } from "@/features/tracking/accommodationScope"
import * as trackingApi from "@/features/tracking/trackingApi"
import { isDirector, isPsychopedagogue } from "@/lib/permissions"
import { NoAccessPage } from "@/pages/NoAccessPage"
import { getCurrentSchoolYear } from "@/lib/schoolYear"
import { formatShortDate } from "@/lib/utils"
import {
  accommodationCategoryLabels,
  accommodationInboxStatusLabels,
  type Accommodation,
  type AccommodationCategory,
  type AccommodationInboxRow,
  type AccommodationInboxStatus,
  type AnnualReviewRow,
  type Group,
  type InboxReportProposals,
  type Student,
} from "@/types"
import {
  fetchAccommodationInbox,
  fetchAnnualReviews,
  markAnnualReview,
  type AccommodationInbox,
  type InboxFilters,
  type InboxStudent,
  type InboxStudentsStatus,
} from "./accommodationsPtpApi"
import * as reportFiles from "@/features/reports/openReportFile"
import { PersonalProgramsTab } from "@/features/personal-programs/PersonalProgramsTab"

type Tab = "adjustments" | "ptp" | "annual-review"

const tabLabels: Record<Tab, string> = {
  adjustments: "Ajustes",
  ptp: "PTP/PEI",
  "annual-review": "Revisión anual",
}

/** `?solapa=` value of each tab: the Inicio task opens «Revisión anual» directly. */
const tabParams: Record<Tab, string> = {
  adjustments: "ajustes",
  ptp: "ptp-pei",
  "annual-review": "revision-anual",
}

const statusTone: Record<AccommodationInboxStatus, BadgeTone> = {
  in_force: "success",
  pending: "warning",
  returned: "info",
  rejected: "danger",
  inactive: "neutral",
}

const STATUS_ORDER: AccommodationInboxStatus[] = ["in_force", "pending", "returned", "rejected", "inactive"]
const CATEGORY_ORDER: AccommodationCategory[] = ["access", "content", "criteria"]

/**
 * Screen 06 «Ajustes y PTP» (ClickUp 1dfd3mc4bgc, first delivery): the place
 * where psychopedagogy registers, confirms and reviews every accommodation of
 * the school, instead of a sum of student files.
 *
 * Only psychopedagogy enters (P06-DEC-07). Teachers and direction get the
 * screen's own note pointing to where they see accommodations (P06-AJU-03/04);
 * the server answers 403 to them anyway (AccommodationPolicy::viewInbox).
 *
 * It has the «Ajustes» and «Revisión anual» tabs. Since delivery 3 (PA-144)
 * «Ajustes» shows «Te toca» on top (the open proposals and the reports with
 * accommodations to review) and, below, the accommodations in force per
 * student, which open on tap. Delivery 4 (PA-177) adds the «PTP/PEI» tab: the
 * PTP/PEI is the student's personal program, apart from the accommodations.
 * «Importar un informe» and «Lo que pasó al año nuevo» come in later
 * deliveries, as agreed in the task.
 */
export function AccommodationsPtpPage() {
  const { user } = useAuth()
  if (isPsychopedagogue(user)) return <AccommodationsPtpScreen />
  return <RoleNote director={isDirector(user)} />
}

/**
 * P06-AJU-03 / P06-AJU-04: the usual closed-door notice («Esta pantalla no
 * está disponible para tu cuenta» + «Volver al inicio») with one line per role
 * telling where it does see the accommodations (Eitán, 17/11), and how to
 * propose one: the teacher too since 1dfd3mc55zu, as Eitán asked. The teacher's
 * PTP/PEI line waits until the PTP/PEI exists.
 */
function RoleNote({ director }: { director: boolean }) {
  return (
    <NoAccessPage>
      {director
        ? "Los ajustes de cada alumno los ves completos en su ficha. Para proponer uno, usá «Proponer ajuste» en la ficha."
        : "Los ajustes de tus alumnos los ves en la ficha de cada uno y, agregados por tipo, en el perfil del grupo. Para proponer uno, usá «Proponer ajuste» en la ficha."}
    </NoAccessPage>
  )
}

function AccommodationsPtpScreen() {
  const [searchParams, setSearchParams] = useSearchParams()
  const tab: Tab =
    (Object.keys(tabParams) as Tab[]).find((key) => tabParams[key] === searchParams.get("solapa")) ?? "adjustments"
  // Bumped after any write from this screen, so both tabs refetch.
  const [refreshKey, setRefreshKey] = useState(0)
  const [pickingStudent, setPickingStudent] = useState(false)
  // «Nuevo PTP/PEI» reuses the student picker with its own next step.
  const [pickingFor, setPickingFor] = useState<((studentId: number) => void) | null>(null)
  const [newForStudent, setNewForStudent] = useState<number | null>(null)
  const refresh = useCallback(() => setRefreshKey((current) => current + 1), [])

  return (
    <div className="grid gap-6">
      <PageHeader
        title="Ajustes y PTP/PEI"
        description="Todos los ajustes razonables del colegio, en un solo lugar."
      >
        <Button type="button" onClick={() => setPickingStudent(true)}>
          <Plus aria-hidden="true" />
          Nuevo ajuste
        </Button>
      </PageHeader>

      <div role="tablist" aria-label="Solapas de Ajustes y PTP/PEI" className="flex flex-wrap gap-2">
        {(Object.keys(tabLabels) as Tab[]).map((key) => (
          <button
            key={key}
            type="button"
            role="tab"
            aria-selected={tab === key}
            onClick={() => setSearchParams({ solapa: tabParams[key] })}
            className={
              "rounded-md px-3 py-1.5 text-sm font-medium transition-colors " +
              (tab === key ? "bg-primary text-primary-foreground" : "bg-muted text-muted-foreground")
            }
          >
            {tabLabels[key]}
          </button>
        ))}
      </div>

      {tab === "adjustments" ? (
        <AdjustmentsTab refreshKey={refreshKey} onChanged={refresh} />
      ) : tab === "ptp" ? (
        <PersonalProgramsTab pickStudent={(onPick) => setPickingFor(() => onPick)} />
      ) : (
        <AnnualReviewTab refreshKey={refreshKey} />
      )}

      {pickingFor && (
        <StudentPickerDialog
          title="Nuevo PTP/PEI"
          onOpenChange={(open) => {
            if (!open) setPickingFor(null)
          }}
          onPick={(studentId) => {
            const next = pickingFor
            setPickingFor(null)
            next(studentId)
          }}
        />
      )}

      {pickingStudent && (
        <StudentPickerDialog
          onOpenChange={setPickingStudent}
          onPick={(studentId) => {
            setPickingStudent(false)
            setNewForStudent(studentId)
          }}
        />
      )}
      {newForStudent !== null && (
        <AccommodationFormDialog
          open
          onOpenChange={(open) => {
            if (!open) setNewForStudent(null)
          }}
          studentId={newForStudent}
          onSaved={refresh}
          withBarrier
        />
      )}
    </div>
  )
}

/** «Nuevo ajuste» starts by choosing the student it is for. */
function StudentPickerDialog({
  title = "Nuevo ajuste",
  onOpenChange,
  onPick,
}: {
  title?: string
  onOpenChange: (open: boolean) => void
  onPick: (studentId: number) => void
}) {
  const [students, setStudents] = useState<Student[] | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [selected, setSelected] = useState("")
  const currentYear = getCurrentSchoolYear()

  useEffect(() => {
    fetchStudents().then(
      (list) => {
        setStudents(list)
        setError(null)
      },
      () => setError("No pudimos cargar los alumnos."),
    )
  }, [])

  const options = useMemo(
    () =>
      (students ?? []).map((student) => {
        const group = student.groups.find((candidate) => candidate.school_year === currentYear)
        return {
          value: String(student.id),
          label: group ? `${student.full_name} — ${group.name}` : student.full_name,
        }
      }),
    [students, currentYear],
  )

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent className="max-w-md">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
        </DialogHeader>
        <div className="grid gap-2">
          <Label htmlFor="new-accommodation-student">¿Para qué alumno?</Label>
          {error ? (
            <p className="text-sm text-destructive">{error}</p>
          ) : (
            <SingleSelect
              id="new-accommodation-student"
              options={options}
              value={selected}
              onChange={setSelected}
              placeholder={students ? "Elegí un alumno" : "Cargando…"}
              searchPlaceholder="Buscar alumno…"
              disabled={!students}
            />
          )}
        </div>
        <div className="flex gap-2">
          <Button type="button" disabled={!selected} onClick={() => onPick(Number(selected))}>
            Seguir
          </Button>
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            Cancelar
          </Button>
        </div>
      </DialogContent>
    </Dialog>
  )
}

function AdjustmentsTab({ refreshKey, onChanged }: { refreshKey: number; onChanged: () => void }) {
  const [status, setStatus] = useState("")
  const [groupId, setGroupId] = useState("")
  const [category, setCategory] = useState("")
  const [groups, setGroups] = useState<Group[]>([])
  const [inbox, setInbox] = useState<AccommodationInbox | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [version, setVersion] = useState(0)
  const [editing, setEditing] = useState<AccommodationInboxRow | null>(null)
  const [page, setPage] = useState(1)
  const [meta, setMeta] = useState<AccommodationInbox["meta"] | null>(null)
  // Only the latest request may update the list: a slower answer to an older
  // filter combination is dropped instead of overwriting the current one.
  const requestId = useRef(0)

  useEffect(() => {
    fetchGroups()
      .then(setGroups)
      .catch(() => setGroups([]))
  }, [])

  const load = useCallback(() => {
    const filters: InboxFilters = {
      ...(status ? { status: status as AccommodationInboxStatus } : {}),
      ...(groupId ? { group_id: Number(groupId) } : {}),
      ...(category ? { category: category as InboxFilters["category"] } : {}),
      ...(page > 1 ? { page } : {}),
    }
    const id = ++requestId.current
    fetchAccommodationInbox(filters).then(
      (inbox) => {
        if (id !== requestId.current) return
        setInbox(inbox)
        setMeta(inbox.meta)
        setVersion((current) => current + 1)
        setError(null)
      },
      () => {
        if (id !== requestId.current) return
        setError("No pudimos cargar los ajustes del colegio.")
      },
    )
  }, [status, groupId, category, page])

  useEffect(() => {
    return () => {
      // Drop any answer that arrives after the tab is gone.
      requestId.current += 1
    }
  }, [])

  function changeFilter(set: (value: string) => void) {
    return (value: string) => {
      set(value)
      setPage(1)
    }
  }

  useEffect(() => {
    load()
  }, [load, refreshKey])

  function changed() {
    onChanged()
  }

  const filtered = Boolean(status || groupId || category)

  return (
    <div className="grid gap-6">
      <SectionCard title="Filtros">
        <div className="grid gap-4 sm:grid-cols-3">
          <div className="grid gap-2">
            <Label htmlFor="inbox-status">Estado</Label>
            <SingleSelect
              id="inbox-status"
              options={[
                { value: "", label: "Todos" },
                ...STATUS_ORDER.map((value) => ({ value, label: accommodationInboxStatusLabels[value] })),
              ]}
              value={status}
              onChange={changeFilter(setStatus)}
              placeholder="Todos"
            />
          </div>
          <div className="grid gap-2">
            <Label htmlFor="inbox-group">Grupo</Label>
            <SingleSelect
              id="inbox-group"
              options={[
                { value: "", label: "Todos" },
                ...groups.map((group) => ({ value: String(group.id), label: group.name })),
              ]}
              value={groupId}
              onChange={changeFilter(setGroupId)}
              placeholder="Todos"
            />
          </div>
          <div className="grid gap-2">
            <Label htmlFor="inbox-category">Tipo de ajuste</Label>
            <SingleSelect
              id="inbox-category"
              options={[
                { value: "", label: "Todos" },
                ...CATEGORY_ORDER.map((value) => ({ value, label: accommodationCategoryLabels[value] })),
                { value: "none", label: "Sin tipo" },
              ]}
              value={category}
              onChange={changeFilter(setCategory)}
              placeholder="Todos"
            />
          </div>
        </div>
      </SectionCard>

      <SectionCard title="Te toca">
        {error ? (
          <p className="text-sm text-destructive">{error}</p>
        ) : !inbox ? (
          <p className="text-muted-foreground" role="status">
            Cargando…
          </p>
        ) : inbox.to_do.length === 0 && inbox.report_proposals.length === 0 ? (
          <EmptyState message={filtered ? "No hay nada pendiente con estos filtros." : "No tenés nada pendiente."} />
        ) : (
          <ul className="grid gap-3">
            {inbox.to_do.map((row) => (
              <ToDoCard
                key={`${row.id}:${version}`}
                row={row}
                onEdit={() => setEditing(row)}
                onChanged={changed}
                onStale={load}
              />
            ))}
            {inbox.report_proposals.map((report) => (
              <ReportRow key={`report-${report.report_id}`} report={report} />
            ))}
          </ul>
        )}
      </SectionCard>

      {inbox?.students_status && (
        <SectionCard title={studentsTitles[inbox.students_status]}>
          {inbox.students.length === 0 ? (
            <EmptyState message="No hay ajustes con estos filtros." />
          ) : (
            <ul className="grid gap-2">
              {inbox.students.map((entry) => (
                <StudentRow
                  key={`${entry.student.id}:${version}`}
                  entry={entry}
                  status={inbox.students_status as InboxStudentsStatus}
                  onEdit={setEditing}
                  onChanged={changed}
                />
              ))}
            </ul>
          )}
          {meta && meta.last_page > 1 && (
            <div className="mt-4 flex flex-wrap items-center justify-between gap-2 text-sm text-muted-foreground">
              <span>
                Página {meta.current_page} de {meta.last_page} ({meta.total}{" "}
                {meta.total === 1 ? "alumno" : "alumnos"})
              </span>
              <div className="flex gap-2">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setPage(Math.max(1, meta.current_page - 1))}
                  disabled={meta.current_page <= 1}
                >
                  Anterior
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setPage(Math.min(meta.last_page, meta.current_page + 1))}
                  disabled={meta.current_page >= meta.last_page}
                >
                  Siguiente
                </Button>
              </div>
            </div>
          )}
          <p className="mt-4 text-xs text-muted-foreground">
            Cada ajuste rige desde su fecha y se revisa una vez por año lectivo, en Revisión anual.
          </p>
        </SectionCard>
      )}

      {editing && (
        <AccommodationFormDialog
          open
          onOpenChange={(open) => {
            if (!open) setEditing(null)
          }}
          studentId={editing.student.id}
          accommodation={editing}
          onSaved={changed}
        />
      )}
    </div>
  )
}

function studentLine(student: { name: string }, group: { name: string } | null): string {
  return group ? `${student.name} · ${group.name}` : student.name
}

const studentsTitles: Record<InboxStudentsStatus, string> = {
  in_force: "Vigentes por alumno",
  rejected: "Rechazados por alumno",
  inactive: "De baja por alumno",
}

const studentsNouns: Record<InboxStudentsStatus, [string, string]> = {
  in_force: ["ajuste", "ajustes"],
  rejected: ["rechazado", "rechazados"],
  inactive: ["de baja", "de baja"],
}

/**
 * A card of «Te toca» (PA-144): who proposed what for whom and why; the
 * detail, with Confirmar / Devolver / Rechazar, opens on «Revisar propuesta».
 */
function ToDoCard({
  row,
  onEdit,
  onChanged,
  onStale,
}: {
  row: AccommodationInboxRow
  onEdit: () => void
  onChanged: () => void
  onStale: () => void
}) {
  const [open, setOpen] = useState(false)
  const detailId = `to-do-${row.id}`

  return (
    <li className="grid gap-2 rounded-md border p-3 text-sm">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <p className="font-medium">{studentLine(row.student, row.group)}</p>
        <Badge tone={statusTone[row.inbox_status]}>{accommodationInboxStatusLabels[row.inbox_status]}</Badge>
      </div>
      <p>
        {row.proposed_by_name ? `${row.proposed_by_name} sugirió ` : "Se sugirió "}«{row.type}».
        {row.observation && <span className="text-muted-foreground"> {row.observation}</span>}
      </p>
      <div>
        <Button
          type="button"
          size="sm"
          variant="outline"
          aria-expanded={open}
          aria-controls={detailId}
          onClick={() => setOpen((current) => !current)}
        >
          {open ? "Cerrar" : "Revisar propuesta"}
        </Button>
      </div>
      {open && (
        <ul id={detailId}>
          <ProposalItem proposal={row} onEdit={onEdit} onStepDone={onChanged} onStale={onStale} />
        </ul>
      )}
    </li>
  )
}

/** A student of «Vigentes por alumno»: name, group and how many; opens on tap. */
function StudentRow({
  entry,
  status,
  onEdit,
  onChanged,
}: {
  entry: InboxStudent
  status: InboxStudentsStatus
  onEdit: (row: AccommodationInboxRow) => void
  onChanged: () => void
}) {
  const [open, setOpen] = useState(false)
  const [fileError, setFileError] = useState<string | null>(null)
  const [singular, plural] = studentsNouns[status]
  const listId = `inbox-student-${entry.student.id}`

  return (
    <li className="rounded-md border text-sm">
      <button
        type="button"
        className="flex w-full flex-wrap items-center justify-between gap-2 p-3 text-left hover:bg-muted/40"
        aria-expanded={open}
        aria-controls={listId}
        onClick={() => setOpen((current) => !current)}
      >
        <span className="font-medium">{studentLine(entry.student, entry.group)}</span>
        <span className="text-muted-foreground">
          {entry.count} {entry.count === 1 ? singular : plural}
        </span>
      </button>
      {open && (
        <div id={listId} className="grid gap-3 border-t p-3">
          <ul className="grid gap-3">
            {entry.accommodations.map((row) => (
              <InboxRow
                key={row.id}
                row={row}
                onEdit={() => onEdit(row)}
                onChanged={onChanged}
                onOpenReport={(reportId) => {
                  setFileError(null)
                  reportFiles.openReportFile(reportId, setFileError)
                }}
              />
            ))}
          </ul>
          {fileError && (
            <p role="alert" className="text-sm text-destructive">
              {fileError}
            </p>
          )}
          <div>
            <Button asChild size="sm" variant="ghost">
              <Link to={`/alumnos/${entry.student.id}/seguimiento`}>Abrir la ficha</Link>
            </Button>
          </div>
        </div>
      )}
    </li>
  )
}

function ReportRow({ report }: { report: InboxReportProposals }) {
  return (
    <li className="grid gap-2 rounded-md border p-3 text-sm">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <p className="font-medium">{studentLine(report.student, report.group)}</p>
          <p className="text-muted-foreground">
            Informe cargado el {formatShortDate(report.uploaded_on)} · ajustes por revisar
          </p>
        </div>
        <Badge tone="warning">Pendiente de confirmar</Badge>
      </div>
      <p className="text-muted-foreground">
        Aula+ interpretó{" "}
        {report.pending_count === 1 ? "1 ajuste posible" : `${report.pending_count} ajustes posibles`};
        ninguno quedó guardado todavía.
      </p>
      <div>
        <Button asChild size="sm" variant="outline">
          <Link to={`/alumnos/${report.student.id}/seguimiento`}>Revisar en la ficha</Link>
        </Button>
      </div>
    </li>
  )
}

/** The same body the form sends, switched off: «Dar de baja» from the inbox. */
function switchedOffInput(row: Accommodation, category: AccommodationCategory) {
  return {
    type: row.type,
    description: row.description ?? "",
    focus_area: row.focus_area ?? "",
    category,
    active: false,
    subject_ids: row.subjects.map((subject) => subject.id),
    assessment_types: row.assessment_types ?? [],
  }
}

function InboxRow({
  row,
  onEdit,
  onChanged,
  onOpenReport,
}: {
  row: AccommodationInboxRow
  onEdit: () => void
  onChanged: () => void
  onOpenReport: (reportId: number) => void
}) {
  const [switchingOff, setSwitchingOff] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function switchOff(category: AccommodationCategory) {
    setSwitchingOff(true)
    setError(null)
    try {
      await trackingApi.updateAccommodation(row.id, switchedOffInput(row, category))
      onChanged()
    } catch {
      setError("No pudimos dar de baja el ajuste.")
    } finally {
      setSwitchingOff(false)
    }
  }

  const meta = [
    describeAccommodationScope(row),
    // Without a linked barrier nothing is said (Eitán, 17/11).
    row.barriers.length > 0 ? `Barrera: ${row.barriers.map((barrier) => barrier.description).join(", ")}` : null,
    row.origin ? `Origen: ${row.origin}` : null,
    row.confirmed_by_name ? `Confirmó ${row.confirmed_by_name}` : null,
    row.inbox_status === "inactive" && row.deactivated_on
      ? `De baja desde el ${formatShortDate(row.deactivated_on)}`
      : null,
  ].filter(Boolean)

  return (
    <li className="grid gap-2 rounded-md bg-muted/30 p-3">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <div>
          <p className="font-medium">{row.type}</p>
          <Badge tone="neutral" className="mt-1">
            {row.category ? accommodationCategoryLabels[row.category] : "Sin tipo"}
          </Badge>
        </div>
        <Badge tone={statusTone[row.inbox_status]}>{accommodationInboxStatusLabels[row.inbox_status]}</Badge>
      </div>
      {row.description && <p>{row.description}</p>}
      <p className="text-muted-foreground">
        {meta.join(" · ")}
        {/* «el informe de origen si existe» (P06): the file opens through its
            own signed URL; ReportDocumentPolicy still decides. */}
        {row.origin_report_id !== null && (
          <Button
            type="button"
            size="sm"
            variant="link"
            className="h-auto px-1 py-0"
            onClick={() => onOpenReport(row.origin_report_id as number)}
          >
            Abrir informe
          </Button>
        )}
      </p>
      {row.inbox_status === "rejected" && row.review_note && (
        <p className="rounded-md bg-muted/50 p-2 whitespace-pre-wrap">
          <span className="font-medium">Motivo del rechazo:</span> {row.review_note}
        </p>
      )}
      {row.inbox_status !== "rejected" && (
        <div className="flex flex-wrap gap-2">
          <Button type="button" size="sm" variant="outline" onClick={onEdit}>
            Editar
          </Button>
          {row.inbox_status === "in_force" && row.category && (
            <ConfirmDialog
              trigger={
                <Button type="button" size="sm" variant="outline" disabled={switchingOff}>
                  Dar de baja
                </Button>
              }
              title="Dar de baja el ajuste"
              description={`«${row.type}» de ${row.student.name} deja de aplicarse desde hoy. Queda registrado quién y cuándo.`}
              confirmLabel="Dar de baja"
              isConfirming={switchingOff}
              onConfirm={() => void switchOff(row.category as AccommodationCategory)}
            />
          )}
        </div>
      )}
      {error && (
        <p role="alert" className="text-sm text-destructive">
          {error}
        </p>
      )}
    </li>
  )
}

function AnnualReviewTab({ refreshKey }: { refreshKey: number }) {
  const [rows, setRows] = useState<AnnualReviewRow[] | null>(null)
  const [schoolYear, setSchoolYear] = useState<number | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [marking, setMarking] = useState<number | null>(null)
  const [markError, setMarkError] = useState<string | null>(null)

  useEffect(() => {
    fetchAnnualReviews().then(
      (result) => {
        setRows(result.rows)
        setSchoolYear(result.schoolYear)
        setError(null)
      },
      () => setError("No pudimos cargar la revisión anual."),
    )
  }, [refreshKey])

  async function mark(studentId: number) {
    setMarking(studentId)
    setMarkError(null)
    try {
      const review = await markAnnualReview(studentId)
      setRows(
        (current) =>
          current?.map((row) =>
            row.student.id === studentId
              ? { ...row, last_review: review, reviewed_this_year: true }
              : row,
          ) ?? null,
      )
    } catch {
      setMarkError("No pudimos marcar la revisión.")
    } finally {
      setMarking(null)
    }
  }

  return (
    <SectionCard title={schoolYear ? `Revisión anual ${schoolYear}` : "Revisión anual"}>
      {error ? (
        <p className="text-sm text-destructive">{error}</p>
      ) : !rows ? (
        <p className="text-muted-foreground" role="status">
          Cargando…
        </p>
      ) : rows.length === 0 ? (
        <EmptyState message="No hay alumnos con ajustes vigentes ni PTP/PEI." />
      ) : (
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Alumno</TableHead>
              <TableHead>Grupo</TableHead>
              <TableHead>Tiene</TableHead>
              <TableHead>Última revisión</TableHead>
              <TableHead>
                <span className="sr-only">Acción</span>
              </TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((row) => (
              <TableRow key={row.student.id}>
                <TableCell>
                  <Link className="underline-offset-2 hover:underline" to={`/alumnos/${row.student.id}/seguimiento`}>
                    {row.student.name}
                  </Link>
                </TableCell>
                <TableCell>{row.group?.name ?? "Sin grupo"}</TableCell>
                <TableCell>
                  {[
                    (row.personal_programs_count ?? 0) > 0 ? "PTP/PEI" : null,
                    row.accommodations_in_force_count === 0
                      ? null
                      : row.accommodations_in_force_count === 1
                        ? "1 ajuste"
                        : `${row.accommodations_in_force_count} ajustes`,
                  ]
                    .filter(Boolean)
                    .join(" · ")}
                </TableCell>
                <TableCell>
                  {row.last_review
                    ? row.reviewed_this_year
                      ? `${formatShortDate(row.last_review.reviewed_on)}${row.last_review.reviewed_by_name ? ` · ${row.last_review.reviewed_by_name}` : ""}`
                      : `Última: ${formatShortDate(row.last_review.reviewed_on)}`
                    : "Nunca"}
                </TableCell>
                <TableCell>
                  {!row.reviewed_this_year && (
                    <Button
                      type="button"
                      size="sm"
                      variant="outline"
                      disabled={marking === row.student.id}
                      onClick={() => void mark(row.student.id)}
                    >
                      Marcar revisado hoy
                    </Button>
                  )}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}
      {markError && (
        <p role="alert" className="mt-2 text-sm text-destructive">
          {markError}
        </p>
      )}
      <p className="mt-4 text-xs text-muted-foreground">
        Nada se da de baja solo. Cuando un alumno con PTP/PEI o ajustes vigentes no tiene la revisión marcada en
        el año lectivo, aparece como tarea en tu Inicio, y desaparece cuando se marca.
      </p>
    </SectionCard>
  )
}
