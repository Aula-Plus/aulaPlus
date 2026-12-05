import { Link } from "react-router-dom"
import { Badge } from "@/components/ui/badge"
import { Label } from "@/components/ui/label"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table"
import { classPath, closingLabels } from "@/features/classes/classesApi"
import { formatShortDate } from "@/lib/utils"
import { assessmentTypeLabels, type AssessmentType } from "@/types"
import {
  classStatusLabels,
  groupAssessmentsPath,
  type ListReturnState,
  type MyAssessmentRow,
  type MyClassRow,
} from "./myWorkApi"

/**
 * The tables and filter select shared by «Mis clases»/«Mis evaluaciones» and
 * the lists of a group and a student (ClickUp 1dfd3mc6fjv).
 */

const SELECT_CLASS =
  "h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"

function groupAndSubject(row: MyClassRow | MyAssessmentRow): string {
  const group = row.group ? [row.group.name, row.group.grade].filter(Boolean).join(" · ") : null
  return [row.subject?.name, group].filter(Boolean).join(" · ") || "—"
}

export function ClassesTable({ rows, linkState }: { rows: MyClassRow[]; linkState?: ListReturnState }) {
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
              <Link className="text-primary underline-offset-2 hover:underline" to={classPath(row.id)} state={linkState}>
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

export function AssessmentsTable({
  rows,
  assessmentHref = groupAssessmentsPath,
  linkState,
}: {
  rows: MyAssessmentRow[]
  /** Router state for the opened screen, so «volver» keeps this list's filters. */
  linkState?: ListReturnState
  /** Where an assessment opens: its group's assessments (there is no single-assessment screen yet). */
  assessmentHref?: (groupId: number) => string
}) {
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
                <Link className="text-primary underline-offset-2 hover:underline" to={assessmentHref(row.group.id)} state={linkState}>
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

export function FilterSelect({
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
