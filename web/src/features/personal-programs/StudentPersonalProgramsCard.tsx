import { useEffect, useState } from "react"
import { Link } from "react-router-dom"
import { Button } from "@/components/ui/button"
import { SectionCard } from "@/components/ui/section-card"
import { formatShortDate } from "@/lib/utils"
import {
  fetchStudentPersonalPrograms,
  newPersonalProgramPath,
  personalProgramPath,
  personalProgramTypeLabels,
  type StudentPersonalPrograms,
} from "./personalProgramsApi"

/**
 * The student's PTP/PEI in their file (ClickUp 1dfd3mc4bgc delivery 4), apart
 * from the accommodations (PA-177). The server lists only those the caller
 * may open: psychopedagogy and direction see every one, a teacher the ones
 * they are co-responsible for — and edits them from here. Nothing is shown to
 * a caller with none to open and nothing to create.
 */
export function StudentPersonalProgramsCard({ studentId }: { studentId: number }) {
  const [state, setState] = useState<StudentPersonalPrograms | null>(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    let active = true
    fetchStudentPersonalPrograms(studentId)
      .then((data) => active && setState(data))
      .catch(() => active && setError(true))
    return () => {
      active = false
    }
  }, [studentId])

  if (error) {
    return (
      <SectionCard title="PTP/PEI">
        <p role="alert" className="text-sm text-destructive">
          No pudimos cargar el PTP/PEI.
        </p>
      </SectionCard>
    )
  }
  if (!state || (state.data.length === 0 && !state.can_create)) return null

  return (
    <SectionCard
      title="PTP/PEI"
      action={
        state.can_create ? (
          <Button asChild size="sm" variant="outline">
            <Link to={newPersonalProgramPath(studentId)}>Nuevo PTP/PEI</Link>
          </Button>
        ) : undefined
      }
    >
      {state.data.length === 0 ? (
        <p className="text-sm text-muted-foreground">No tiene PTP/PEI.</p>
      ) : (
        <ul className="grid gap-2">
          {state.data.map((program) => (
            <li key={program.id} className="flex flex-wrap items-center justify-between gap-3 rounded-md border p-3 text-sm">
              <span>
                <span className="font-medium">{personalProgramTypeLabels[program.type]}</span>
                {" · vigente desde "}
                {formatShortDate(program.effective_from)}
                {program.subjects.length > 0 && ` · ${program.subjects.join(", ")}`}
                {program.co_teacher && ` · con ${program.co_teacher.name}`}
              </span>
              <Link className="text-primary underline-offset-2 hover:underline" to={personalProgramPath(program.id)}>
                {program.can_update ? "Abrir y editar" : "Abrir"}
              </Link>
            </li>
          ))}
        </ul>
      )}
    </SectionCard>
  )
}
