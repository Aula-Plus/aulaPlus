import { useEffect, useState } from "react"
import { Link, useNavigate } from "react-router-dom"
import { Plus } from "lucide-react"
import { Button } from "@/components/ui/button"
import { EmptyState } from "@/components/ui/empty-state"
import { Label } from "@/components/ui/label"
import { SectionCard } from "@/components/ui/section-card"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table"
import { formatShortDate } from "@/lib/utils"
import {
  fetchPersonalPrograms,
  newPersonalProgramPath,
  personalProgramPath,
  personalProgramTypeLabels,
  type PersonalProgramList,
} from "./personalProgramsApi"

const SELECT_CLASS =
  "h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"

/**
 * «PTP/PEI del colegio» (P06-PTP-03; ClickUp 1dfd3mc4bgc delivery 4): the
 * PTP/PEI tab of «Ajustes y PTP/PEI», apart from the accommodations (PA-177).
 * Student, group, type, the parts per subject, «vigente desde» and the yearly
 * review, with a filter by generación. No end date. Psychopedagogy only (the
 * server answers 403 to anyone else).
 *
 * `pickStudent` opens the screen's student picker; the chosen student opens
 * the new PTP/PEI.
 */
export function PersonalProgramsTab({
  pickStudent,
}: {
  pickStudent: (onPick: (studentId: number) => void) => void
}) {
  const navigate = useNavigate()
  const [grade, setGrade] = useState("")
  const [list, setList] = useState<PersonalProgramList | null>(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    let active = true
    fetchPersonalPrograms(grade || undefined)
      .then((data) => {
        if (!active) return
        setError(false)
        setList(data)
      })
      .catch(() => active && setError(true))
    return () => {
      active = false
    }
  }, [grade])

  return (
    <SectionCard
      title="PTP/PEI del colegio"
      bare
      action={
        <Button type="button" size="sm" onClick={() => pickStudent((studentId) => navigate(newPersonalProgramPath(studentId)))}>
          <Plus aria-hidden="true" />
          Nuevo PTP/PEI
        </Button>
      }
    >
      <div className="grid gap-2 px-6 pb-4 sm:max-w-xs">
        <Label htmlFor="ptp-grade">Generación</Label>
        <select id="ptp-grade" className={SELECT_CLASS} value={grade} onChange={(event) => setGrade(event.target.value)}>
          <option value="">Todas</option>
          {list?.grades.map((option) => (
            <option key={option.id} value={option.id}>
              {option.label}
            </option>
          ))}
        </select>
      </div>

      {error ? (
        <p role="alert" className="px-6 pb-6 text-sm text-destructive">
          No pudimos cargar los PTP/PEI.
        </p>
      ) : !list ? (
        <p className="px-6 pb-6 text-sm text-muted-foreground">Cargando…</p>
      ) : list.rows.length === 0 ? (
        <div className="px-6 pb-6">
          <EmptyState message={grade ? "No hay PTP/PEI en esta generación." : "Todavía no hay PTP/PEI."} />
        </div>
      ) : (
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead className="pl-6">Alumno</TableHead>
              <TableHead>Grupo</TableHead>
              <TableHead>Tipo</TableHead>
              <TableHead>Partes por materia</TableHead>
              <TableHead>Vigente desde</TableHead>
              <TableHead>Revisión anual</TableHead>
              <TableHead className="pr-6">
                <span className="sr-only">Acción</span>
              </TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {list.rows.map((row) => (
              <TableRow key={row.id}>
                <TableCell className="pl-6 font-medium">{row.student.name}</TableCell>
                <TableCell>{row.group?.name ?? "Sin grupo"}</TableCell>
                <TableCell>{personalProgramTypeLabels[row.type]}</TableCell>
                <TableCell>
                  {row.parts.length === 0 ? "—" : row.parts.map((part) => part.subject.name ?? "Materia").join(" · ")}
                </TableCell>
                <TableCell>{formatShortDate(row.effective_from)}</TableCell>
                <TableCell>
                  {row.annual_review && row.annual_review.school_year === list.schoolYear
                    ? `${formatShortDate(row.annual_review.reviewed_on)}${row.annual_review.reviewed_by ? ` · ${row.annual_review.reviewed_by}` : ""}`
                    : `Sin revisión en ${list.schoolYear}`}
                </TableCell>
                <TableCell className="pr-6">
                  <Link className="text-primary underline-offset-2 hover:underline" to={personalProgramPath(row.id)}>
                    Abrir
                  </Link>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}
      <p className="px-6 pb-6 pt-2 text-xs text-muted-foreground">
        Un PTP/PEI no tiene fecha de fin: tiene «vigente desde» y una revisión por año lectivo.
      </p>
    </SectionCard>
  )
}
