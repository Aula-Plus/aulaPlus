import { useEffect, useState } from "react"
import { Link, Navigate, useParams } from "react-router-dom"
import { CalendarDays } from "lucide-react"
import { EmptyState } from "@/components/ui/empty-state"
import { RowLink } from "@/components/ui/row-link"
import { SectionCard } from "@/components/ui/section-card"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table"
import { FollowButton } from "@/features/calendar/FollowButton"
import { formatShortDate } from "@/lib/utils"
import { assessmentTypeLabels } from "@/types"
import { fetchGroupUpcoming, groupUpcomingPath, type GroupUpcoming } from "./upcomingApi"

/**
 * «Próximas clases y evaluaciones» of a group (screen 21, PA-124, ClickUp
 * 1dfd3mc56kp entrega 2): the classes and assessments of the next two weeks,
 * each with «Seguir» and its link. It lives in the «Programa y cobertura» tab
 * of the group profile, shown with only this until the coverage is built
 * (ClickUp 1dfd3mc2wwy, Eitán 03/12); it is how Psicopedagogía and Dirección
 * reach a class from the group profile and from the student profile. Not a
 * new list of every class: that place, with filters, is ClickUp 1dfd3mc6fjv.
 * The server lists only what the person can already see.
 */
export function GroupUpcomingSection({ groupId }: { groupId: number }) {
  const [upcoming, setUpcoming] = useState<GroupUpcoming | null>(null)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let active = true
    fetchGroupUpcoming(groupId)
      .then((data) => active && setUpcoming(data))
      .catch(() => active && setError("No pudimos cargar las próximas clases y evaluaciones."))
    return () => {
      active = false
    }
  }, [groupId])

  if (error) return <p className="text-sm text-destructive">{error}</p>
  if (!upcoming) return <p className="text-muted-foreground">Cargando…</p>

  return (
    <div className="grid gap-6">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-muted-foreground">
          {`Del ${formatShortDate(upcoming.from)} al ${formatShortDate(upcoming.until)}. Seguí una y queda en tu calendario.`}
        </p>
        <RowLink to={`/clases/${groupId}/evaluaciones`}>Todas las evaluaciones</RowLink>
      </div>

      <SectionCard title="Próximas clases" bare={upcoming.classes.length > 0}>
        {upcoming.classes.length === 0 ? (
          <EmptyState icon={CalendarDays} message="No hay clases en las próximas dos semanas." />
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead className="pl-6">Fecha</TableHead>
                <TableHead>Clase</TableHead>
                <TableHead className="pr-6" />
              </TableRow>
            </TableHeader>
            <TableBody>
              {upcoming.classes.map((item) => (
                <TableRow key={item.id}>
                  <TableCell className="pl-6 whitespace-nowrap">
                    {formatShortDate(item.date)}
                    {item.time && ` · ${item.time}`}
                  </TableCell>
                  <TableCell>
                    <Link className="text-primary underline-offset-4 hover:underline" to={`/clase/${item.id}`}>
                      {[item.subject?.name, item.title].filter(Boolean).join(" · ") || "Clase"}
                    </Link>
                  </TableCell>
                  <TableCell className="pr-6 text-right">
                    <FollowButton target={{ kind: "class", id: item.id }} followed={item.followed} />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </SectionCard>

      <SectionCard title="Próximas evaluaciones" bare={upcoming.assessments.length > 0}>
        {upcoming.assessments.length === 0 ? (
          <EmptyState icon={CalendarDays} message="No hay evaluaciones en las próximas dos semanas." />
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead className="pl-6">Fecha</TableHead>
                <TableHead>Evaluación</TableHead>
                <TableHead className="pr-6" />
              </TableRow>
            </TableHeader>
            <TableBody>
              {upcoming.assessments.map((item) => (
                <TableRow key={item.id}>
                  <TableCell className="pl-6 whitespace-nowrap">{formatShortDate(item.date)}</TableCell>
                  <TableCell>
                    {[assessmentTypeLabels[item.type], item.subject?.name].filter(Boolean).join(" · ")}
                  </TableCell>
                  <TableCell className="pr-6 text-right">
                    <FollowButton target={{ kind: "assessment", id: item.id }} followed={item.followed} />
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        )}
      </SectionCard>
    </div>
  )
}

/**
 * The old page of its own: it now opens the «Programa y cobertura» tab of the
 * same profile, so links already shared keep working.
 */
export function GroupUpcomingRedirect() {
  const { id } = useParams<{ id: string }>()
  return <Navigate to={groupUpcomingPath(Number(id))} replace />
}
