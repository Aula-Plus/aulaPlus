import { useEffect, useMemo, useState, type FormEvent } from "react"
import { useNavigate, useParams, useSearchParams } from "react-router-dom"
import { Button } from "@/components/ui/button"
import { Input } from "@/components/ui/input"
import { Label } from "@/components/ui/label"
import { PageHeader } from "@/components/ui/page-header"
import { RequestErrorNotice } from "@/components/ui/request-error-notice"
import { SectionCard } from "@/components/ui/section-card"
import { Textarea } from "@/components/ui/textarea"
import { useAuth } from "@/features/auth/AuthContext"
import { fetchStudent } from "@/features/students/studentsApi"
import { fetchSubjects } from "@/features/subjects/subjectsApi"
import { isPsychopedagogue } from "@/lib/permissions"
import { describeRequestError, type RequestErrorInfo } from "@/lib/requestError"
import { getCurrentSchoolYear } from "@/lib/schoolYear"
import type { Subject } from "@/types"
import {
  createPersonalProgram,
  fetchPersonalProgram,
  fetchStudentPersonalPrograms,
  personalProgramPath,
  personalProgramTypeHelp,
  personalProgramTypeLabels,
  updatePersonalProgram,
  type PersonalProgram,
  type PersonalProgramInput,
  type PersonalProgramType,
} from "./personalProgramsApi"

const SELECT_CLASS =
  "h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-60"

type GeneralField = "participants" | "strengths" | "prioritized_objectives" | "attendance_mode"
type PartField = "objectives" | "contents" | "strategies" | "achievement_indicator" | "teacher_notes"

/** P06-PTP-04, general part. */
const GENERAL_FIELDS: { key: GeneralField; label: string }[] = [
  { key: "participants", label: "Quiénes lo arman (Psicopedagogía, los docentes y, si participó, la familia)" },
  { key: "strengths", label: "Fortalezas y estilo de aprendizaje" },
  { key: "prioritized_objectives", label: "Objetivos priorizados del año" },
  { key: "attendance_mode", label: "Modalidad de cursado" },
]

/** P06-PTP-04 and PA-177 («objetivos, contenidos a dar»), one subject's part. */
const PART_FIELDS: { key: PartField; label: string }[] = [
  { key: "objectives", label: "Objetivos priorizados en la materia" },
  { key: "contents", label: "Contenidos a dar" },
  { key: "strategies", label: "Adecuación y estrategias" },
  { key: "achievement_indicator", label: "Indicador de logro" },
  { key: "teacher_notes", label: "Lo completa el docente: en qué momento del programa regular se ve y cómo se cruza con la clase" },
]

interface PartDraft {
  subjectId: number
  subjectName: string | null
  values: Record<PartField, string>
}

interface Draft {
  type: PersonalProgramType
  effectiveFrom: string
  coTeacherId: string
  general: Record<GeneralField, string>
  situationSummary: string
  parts: PartDraft[]
}

function emptyPart(subjectId: number, subjectName: string | null): PartDraft {
  return {
    subjectId,
    subjectName,
    values: { objectives: "", contents: "", strategies: "", achievement_indicator: "", teacher_notes: "" },
  }
}

function draftFrom(program: PersonalProgram): Draft {
  return {
    type: program.type,
    effectiveFrom: program.effective_from,
    coTeacherId: program.co_teacher ? String(program.co_teacher.id) : "",
    general: {
      participants: program.participants ?? "",
      strengths: program.strengths ?? "",
      prioritized_objectives: program.prioritized_objectives ?? "",
      attendance_mode: program.attendance_mode ?? "",
    },
    situationSummary: program.situation_summary ?? "",
    parts: program.parts.map((part) => ({
      subjectId: part.subject.id,
      subjectName: part.subject.name,
      values: {
        objectives: part.objectives ?? "",
        contents: part.contents ?? "",
        strategies: part.strategies ?? "",
        achievement_indicator: part.achievement_indicator ?? "",
        teacher_notes: part.teacher_notes ?? "",
      },
    })),
  }
}

const orNull = (value: string) => (value.trim() === "" ? null : value)

/**
 * One PTP/PEI (screen 06, ClickUp 1dfd3mc4bgc delivery 4, PA-177): a personal
 * program, separate from the accommodations — the general part and one part
 * per subject. `/ptp-pei/nuevo?alumno=ID` creates one (psychopedagogy,
 * choosing the co-responsible teacher); `/ptp-pei/:id` opens it.
 *
 * Psychopedagogy and the co-responsible teacher both edit it, with no
 * proposal step; each gets a notice of what the other edits. Direction reads
 * it. «Síntesis de la situación» is shown only when the server sends it
 * (psychopedagogy and direction): the teacher never receives it. UX only — the
 * server decides every access (PersonalProgramPolicy).
 */
export function PersonalProgramPage() {
  const { id } = useParams()
  const [params] = useSearchParams()
  if (id === undefined || id === "nuevo") {
    return <NewPersonalProgram studentId={Number(params.get("alumno"))} />
  }
  return <ExistingPersonalProgram id={Number(id)} />
}

function NewPersonalProgram({ studentId }: { studentId: number }) {
  const [student, setStudent] = useState<{ name: string; group: string | null } | null>(null)
  const [options, setOptions] = useState<{ id: number; name: string }[]>([])
  const [allowed, setAllowed] = useState<boolean | null>(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    if (!studentId) {
      setError(true)
      return
    }
    let active = true
    Promise.all([fetchStudent(studentId), fetchStudentPersonalPrograms(studentId)])
      .then(([found, programs]) => {
        if (!active) return
        const year = getCurrentSchoolYear()
        setStudent({
          name: found.full_name,
          group: found.groups.find((group) => group.school_year === year)?.name ?? null,
        })
        setOptions(programs.co_teacher_options)
        setAllowed(programs.can_create)
      })
      .catch(() => active && setError(true))
    return () => {
      active = false
    }
  }, [studentId])

  if (error) return <p role="alert" className="text-sm text-destructive">No pudimos cargar el alumno.</p>
  if (!student || allowed === null) return <p className="text-muted-foreground">Cargando…</p>
  if (!allowed) {
    return <p role="alert" className="text-sm text-destructive">Un PTP/PEI lo crea Psicopedagogía.</p>
  }

  return (
    <PersonalProgramForm
      title={`Nuevo PTP/PEI · ${student.name}`}
      subtitle={student.group}
      studentId={studentId}
      program={null}
      coTeacherOptions={options}
    />
  )
}

function ExistingPersonalProgram({ id }: { id: number }) {
  const [program, setProgram] = useState<PersonalProgram | null>(null)
  const [error, setError] = useState<RequestErrorInfo | null>(null)

  useEffect(() => {
    let active = true
    fetchPersonalProgram(id)
      .then((data) => active && setProgram(data))
      .catch((err) => active && setError(describeRequestError(err)))
    return () => {
      active = false
    }
  }, [id])

  if (error) {
    return (
      <p role="alert" className="text-sm text-destructive">
        {error.kind === "forbidden" || error.kind === "not_found"
          ? "Este PTP/PEI no está disponible para tu cuenta."
          : "No pudimos cargar el PTP/PEI."}
      </p>
    )
  }
  if (!program) return <p className="text-muted-foreground">Cargando…</p>

  return (
    <PersonalProgramForm
      title={`PTP/PEI · ${program.student.name}`}
      subtitle={program.group?.name ?? null}
      studentId={program.student.id}
      program={program}
      coTeacherOptions={program.co_teacher_options}
      onSaved={setProgram}
    />
  )
}

function PersonalProgramForm({
  title,
  subtitle,
  studentId,
  program,
  coTeacherOptions,
  onSaved,
}: {
  title: string
  subtitle: string | null
  studentId: number
  program: PersonalProgram | null
  coTeacherOptions: { id: number; name: string }[]
  onSaved?: (program: PersonalProgram) => void
}) {
  const { user } = useAuth()
  const navigate = useNavigate()
  const creating = program === null
  const canEdit = creating || program.can.update
  const canManage = creating || program.can.manage
  const showSummary = creating || program.situation_summary !== undefined
  const canEditSummary = creating || program.can.edit_situation_summary
  const [draft, setDraft] = useState<Draft>(() =>
    program
      ? draftFrom(program)
      : {
          type: "support",
          effectiveFrom: new Date().toISOString().slice(0, 10),
          coTeacherId: "",
          general: { participants: "", strengths: "", prioritized_objectives: "", attendance_mode: "" },
          situationSummary: "",
          parts: [],
        },
  )
  const [subjects, setSubjects] = useState<Subject[]>([])
  const [newSubject, setNewSubject] = useState("")
  const [saving, setSaving] = useState(false)
  const [saved, setSaved] = useState(false)
  const [error, setError] = useState<RequestErrorInfo | null>(null)

  useEffect(() => {
    if (!canEdit) return
    let active = true
    fetchSubjects()
      .then((list) => active && setSubjects(list))
      .catch(() => undefined)
    return () => {
      active = false
    }
  }, [canEdit])

  const coTeachers = useMemo(() => {
    const list = [...coTeacherOptions]
    if (program?.co_teacher && !list.some((teacher) => teacher.id === program.co_teacher?.id)) {
      list.unshift(program.co_teacher)
    }
    return list
  }, [coTeacherOptions, program])
  const freeSubjects = subjects.filter((subject) => !draft.parts.some((part) => part.subjectId === subject.id))

  function update(change: Partial<Draft>) {
    setSaved(false)
    setDraft((current) => ({ ...current, ...change }))
  }

  function updatePart(subjectId: number, field: PartField, value: string) {
    setSaved(false)
    setDraft((current) => ({
      ...current,
      parts: current.parts.map((part) =>
        part.subjectId === subjectId ? { ...part, values: { ...part.values, [field]: value } } : part,
      ),
    }))
  }

  function addPart() {
    const subject = subjects.find((candidate) => String(candidate.id) === newSubject)
    if (!subject) return
    update({ parts: [...draft.parts, emptyPart(subject.id, subject.name)] })
    setNewSubject("")
  }

  async function submit(event: FormEvent) {
    event.preventDefault()
    setSaving(true)
    setError(null)
    const input: PersonalProgramInput = {
      participants: orNull(draft.general.participants),
      strengths: orNull(draft.general.strengths),
      prioritized_objectives: orNull(draft.general.prioritized_objectives),
      attendance_mode: orNull(draft.general.attendance_mode),
      parts: draft.parts.map((part) => ({
        subject_id: part.subjectId,
        objectives: orNull(part.values.objectives),
        contents: orNull(part.values.contents),
        strategies: orNull(part.values.strategies),
        achievement_indicator: orNull(part.values.achievement_indicator),
        teacher_notes: orNull(part.values.teacher_notes),
      })),
    }
    if (canManage) {
      input.type = draft.type
      input.effective_from = draft.effectiveFrom
      if (draft.coTeacherId) input.co_teacher_id = Number(draft.coTeacherId)
    }
    if (canEditSummary) input.situation_summary = orNull(draft.situationSummary)
    try {
      if (creating) {
        const created = await createPersonalProgram({ ...input, student_id: studentId })
        navigate(personalProgramPath(created.id), { replace: true })
      } else {
        const updated = await updatePersonalProgram(program.id, input)
        setSaved(true)
        onSaved?.(updated)
      }
    } catch (err) {
      setError(describeRequestError(err))
    } finally {
      setSaving(false)
    }
  }

  const fieldError = (key: string) => error?.fieldErrors[key]?.[0]
  const back = isPsychopedagogue(user)
    ? { to: "/ajustes-y-ptp?solapa=ptp-pei", label: "PTP/PEI del colegio" }
    : { to: `/alumnos/${studentId}/seguimiento`, label: "Ficha del alumno" }

  return (
    <form className="grid gap-6" onSubmit={submit} noValidate>
      <PageHeader
        backTo={back.to}
        backLabel={back.label}
        title={title}
        description={
          subtitle
            ? `${subtitle} · Un programa personal del alumno, aparte de sus ajustes.`
            : "Un programa personal del alumno, aparte de sus ajustes."
        }
      />

      <SectionCard title="Parte general">
        <div className="grid gap-4">
          <div className="grid gap-4 sm:grid-cols-3">
            <div className="grid gap-2">
              <Label htmlFor="ptp-type">Tipo</Label>
              <select
                id="ptp-type"
                className={SELECT_CLASS}
                value={draft.type}
                disabled={!canManage}
                onChange={(event) => update({ type: event.target.value as PersonalProgramType })}
              >
                {(Object.keys(personalProgramTypeLabels) as PersonalProgramType[]).map((type) => (
                  <option key={type} value={type}>
                    {personalProgramTypeLabels[type]}
                  </option>
                ))}
              </select>
              <p className="text-xs text-muted-foreground">{personalProgramTypeHelp[draft.type]}</p>
            </div>
            <div className="grid content-start gap-2">
              <Label htmlFor="ptp-from">Vigente desde</Label>
              <Input
                id="ptp-from"
                type="date"
                value={draft.effectiveFrom}
                disabled={!canManage}
                onChange={(event) => update({ effectiveFrom: event.target.value })}
              />
              {fieldError("effective_from") && <p className="text-sm text-destructive">{fieldError("effective_from")}</p>}
            </div>
            <div className="grid content-start gap-2">
              <Label htmlFor="ptp-teacher">Docente corresponsable</Label>
              <select
                id="ptp-teacher"
                className={SELECT_CLASS}
                value={draft.coTeacherId}
                disabled={!canManage}
                onChange={(event) => update({ coTeacherId: event.target.value })}
              >
                <option value="">Elegí un docente</option>
                {coTeachers.map((teacher) => (
                  <option key={teacher.id} value={teacher.id}>
                    {teacher.name}
                  </option>
                ))}
              </select>
              {fieldError("co_teacher_id") && <p className="text-sm text-destructive">{fieldError("co_teacher_id")}</p>}
            </div>
          </div>
          <p className="text-xs text-muted-foreground">
            Sin fecha de fin: tiene «vigente desde» y una revisión por año lectivo. Psicopedagogía y el docente
            corresponsable lo editan, y a cada uno le llega un aviso de lo que edita el otro.
          </p>
          {GENERAL_FIELDS.map((field) => (
            <div key={field.key} className="grid gap-2">
              <Label htmlFor={`ptp-${field.key}`}>{field.label}</Label>
              <Textarea
                id={`ptp-${field.key}`}
                rows={3}
                value={draft.general[field.key]}
                readOnly={!canEdit}
                onChange={(event) => update({ general: { ...draft.general, [field.key]: event.target.value } })}
              />
              {fieldError(field.key) && <p className="text-sm text-destructive">{fieldError(field.key)}</p>}
            </div>
          ))}
        </div>
      </SectionCard>

      {showSummary && (
        <SectionCard title="Síntesis de la situación">
          <div className="grid gap-2">
            <p className="text-xs text-muted-foreground">La ven solo Psicopedagogía y Dirección.</p>
            <Label htmlFor="ptp-summary" className="sr-only">
              Síntesis de la situación
            </Label>
            <Textarea
              id="ptp-summary"
              rows={4}
              value={draft.situationSummary}
              readOnly={!canEditSummary}
              onChange={(event) => update({ situationSummary: event.target.value })}
            />
          </div>
        </SectionCard>
      )}

      <SectionCard title="Partes por materia">
        <div className="grid gap-6">
          {draft.parts.length === 0 && (
            <p className="text-sm text-muted-foreground">Todavía no tiene partes por materia.</p>
          )}
          {draft.parts.map((part) => (
            <fieldset key={part.subjectId} className="grid gap-3 rounded-md border p-4">
              <legend className="px-1 text-sm font-semibold">{part.subjectName ?? "Materia"}</legend>
              {PART_FIELDS.map((field) => (
                <div key={field.key} className="grid gap-2">
                  <Label htmlFor={`ptp-part-${part.subjectId}-${field.key}`}>{field.label}</Label>
                  <Textarea
                    id={`ptp-part-${part.subjectId}-${field.key}`}
                    rows={2}
                    value={part.values[field.key]}
                    readOnly={!canEdit}
                    onChange={(event) => updatePart(part.subjectId, field.key, event.target.value)}
                  />
                </div>
              ))}
              {canEdit && (
                <div>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => update({ parts: draft.parts.filter((other) => other.subjectId !== part.subjectId) })}
                  >
                    Quitar la parte de {part.subjectName ?? "esta materia"}
                  </Button>
                </div>
              )}
            </fieldset>
          ))}
          {canEdit && (
            <div className="flex flex-wrap items-end gap-2">
              <div className="grid min-w-56 gap-2">
                <Label htmlFor="ptp-new-subject">Sumar una parte por materia</Label>
                <select
                  id="ptp-new-subject"
                  className={SELECT_CLASS}
                  value={newSubject}
                  onChange={(event) => setNewSubject(event.target.value)}
                >
                  <option value="">Elegí una materia</option>
                  {freeSubjects.map((subject) => (
                    <option key={subject.id} value={subject.id}>
                      {subject.name}
                    </option>
                  ))}
                </select>
              </div>
              <Button type="button" variant="outline" disabled={!newSubject} onClick={addPart}>
                Sumar
              </Button>
            </div>
          )}
        </div>
      </SectionCard>

      {error && error.kind !== "validation" && <RequestErrorNotice error={error} />}
      {error?.kind === "validation" && (
        <p role="alert" className="text-sm text-destructive">
          Revisá los campos marcados.
        </p>
      )}
      {canEdit && (
        <div className="flex items-center gap-3">
          <Button type="submit" disabled={saving}>
            {creating ? "Crear PTP/PEI" : "Guardar cambios"}
          </Button>
          {saved && (
            <span role="status" className="text-sm text-muted-foreground">
              Guardado.
            </span>
          )}
        </div>
      )}
    </form>
  )
}
