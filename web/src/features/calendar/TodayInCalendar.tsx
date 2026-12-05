import { useEffect, useId, useState } from "react"
import { Link, useNavigate } from "react-router-dom"
import { CalendarDays, ChevronRight } from "lucide-react"
import { EmptyState } from "@/components/ui/empty-state"
import { SectionCard } from "@/components/ui/section-card"
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table"
import { isPsychopedagogue, isTeacher } from "@/lib/permissions"
import { fetchUserPreferences, updateUserPreferences } from "@/features/preferences/preferencesApi"
import { type CalendarItem, type CalendarItemType, type User } from "@/types"
import { fetchCalendar } from "./calendarApi"
import { toDay } from "./calendarDates"
import { CalendarItemTopic } from "./CalendarItemTopic"
import { calendarItemLink, calendarItemTypeLabel, calendarItemWhat } from "./calendarItemText"

/**
 * Teachers: every date of their day except tasks/follow-ups, which keep their
 * own card below (P01-HOY-01).
 */
const TEACHER_TYPES: readonly CalendarItemType[] = [
  "class",
  "assessment",
  "meeting",
  "period_closing",
  "project_stage",
  "institutional",
]

/**
 * Psychopedagogy and Direction: meetings, closings and institutional events
 * (P01-HOY-01). Only Psychopedagogy gets the school's assessments of the day,
 * as a total («3 evaluaciones hoy») that opens the Calendar's list of today
 * filtered by assessments — no names, no grades here. Direction no longer gets
 * it (ClickUp 1dfd3mc4zpk, 13/11): it checks them from the Calendar.
 */
const STAFF_TYPES: readonly CalendarItemType[] = ["meeting", "period_closing", "institutional"]

/**
 * «Hoy en tu calendario» at the top of the Inicio (P01-HOY-01; PA-089; ClickUp
 * 1dfd3mc4bgh). It reads the same feed as the Calendar for today, so what each
 * role sees is decided server-side. A teacher gets Hora | Qué | Grupo | Salón
 * (a class without a time is listed without one); Psychopedagogy and Direction
 * get Hora | Qué | Dónde.
 */
export function TodayInCalendar({
  user,
  onCountChange,
}: {
  user: User
  /**
   * The Inicio's «Hoy» tab number: the dates listed, `null` while loading,
   * `"error"` if they failed. Psychopedagogy's assessments total is a link,
   * not a date, so it does not count.
   */
  onCountChange?: (count: number | null | "error") => void
}) {
  const headingId = useId()
  const teacher = isTeacher(user)
  // ClickUp 1dfd3mc4zpk: the total is Psychopedagogy's, shown by default and
  // hidden per person («Ocultar»), the same preference as the Calendar's.
  const showsTotal = isPsychopedagogue(user)
  const [totalOn, setTotalOn] = useState<boolean | null>(null)
  const navigate = useNavigate()
  const [totalError, setTotalError] = useState<string | null>(null)
  const [items, setItems] = useState<CalendarItem[] | null>(null)
  const [assessmentsToday, setAssessmentsToday] = useState<number | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [today] = useState(() => toDay(new Date()))

  useEffect(() => {
    let active = true
    fetchCalendar(today, today, teacher ? TEACHER_TYPES : STAFF_TYPES)
      .then((loaded) => {
        if (active) setItems(loaded)
      })
      .catch(() => {
        if (active) setError("No pudimos cargar tu calendario de hoy.")
      })
    if (showsTotal) {
      fetchUserPreferences()
        .then((preferences) => {
          if (active) setTotalOn(preferences.show_today_assessments_total)
        })
        .catch(() => {
          if (active) setTotalOn(true)
        })
      fetchCalendar(today, today, ["assessment"])
        .then((loaded) => {
          if (active) setAssessmentsToday(loaded.length)
        })
        .catch(() => {
          if (active) setAssessmentsToday(null)
        })
    }
    return () => {
      active = false
    }
  }, [teacher, showsTotal, today])

  useEffect(() => {
    onCountChange?.(error ? "error" : items === null ? null : items.length)
  }, [error, items, onCountChange])

  async function switchTotal(on: boolean) {
    setTotalOn(on)
    setTotalError(null)
    try {
      const saved = await updateUserPreferences({ show_today_assessments_total: on })
      setTotalOn(saved.show_today_assessments_total)
    } catch {
      setTotalOn(!on)
      setTotalError("No pudimos guardar el cambio.")
    }
  }

  const totalShown = showsTotal && totalOn === true && assessmentsToday !== null && assessmentsToday > 0

  const assessmentsLink = `/calendario?vista=lista&desde=${today}&hasta=${today}&tipos=assessment`

  return (
    <section aria-labelledby={headingId} className="grid gap-6">
      <div>
        <h2 id={headingId} className="text-xl font-semibold">
          Hoy en tu calendario
        </h2>
      </div>
      {error ? (
        <p className="text-sm text-destructive">{error}</p>
      ) : (
        <SectionCard
          title="Eventos del día"
          headingLevel={3}
          bare
          action={
            <Link to="/calendario" className="text-sm text-primary underline-offset-4 hover:underline">
              Ver calendario
            </Link>
          }
        >
          {totalShown && (
            <p className="flex flex-wrap items-center gap-3 px-6 pb-2 text-sm">
              <Link to={assessmentsLink} className="font-medium text-primary underline-offset-4 hover:underline">
                {assessmentsToday === 1 ? "1 evaluación hoy" : `${assessmentsToday} evaluaciones hoy`}
              </Link>
              <button
                type="button"
                onClick={() => void switchTotal(false)}
                className="text-xs text-muted-foreground underline-offset-4 hover:underline"
              >
                Ocultar
              </button>
            </p>
          )}
          {showsTotal && totalOn === false && (
            <p className="px-6 pb-2 text-sm">
              <button
                type="button"
                onClick={() => void switchTotal(true)}
                className="text-xs text-muted-foreground underline-offset-4 hover:underline"
              >
                Mostrar las evaluaciones de hoy
              </button>
            </p>
          )}
          {totalError && (
            <p role="alert" className="px-6 pb-2 text-sm text-destructive">
              {totalError}
            </p>
          )}
          {items === null ? (
            <p className="px-6 text-muted-foreground">Cargando…</p>
          ) : items.length === 0 ? (
            <div className="px-6">
              <EmptyState
                icon={CalendarDays}
                message={
                  totalShown
                    ? "Fuera de eso, hoy no tenés nada más en tu calendario."
                    : "Hoy no hay nada en tu calendario."
                }
              />
            </div>
          ) : (
            <Table>
              {/* On a phone the table reads as a list: no column names, group and
                  room under «Qué», and the whole row opens the item (PA-139, N1). */}
              <TableHeader className="hidden sm:table-header-group">
                <TableRow>
                  <TableHead className="pl-6">Hora</TableHead>
                  <TableHead>Qué</TableHead>
                  {teacher ? (
                    <>
                      <TableHead className="hidden sm:table-cell">Grupo</TableHead>
                      <TableHead className="hidden sm:table-cell">Salón</TableHead>
                    </>
                  ) : (
                    <TableHead className="hidden sm:table-cell">Dónde</TableHead>
                  )}
                  <TableHead className="pr-6">
                    <span className="sr-only">Abrir</span>
                  </TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {items.map((item) => {
                  const link = calendarItemLink(item)
                  const where = (teacher ? [item.group?.name, item.place] : [item.place]).filter(Boolean).join(" · ")
                  return (
                    <TableRow
                      key={item.key}
                      className={link ? "cursor-pointer" : undefined}
                      onClick={(event) => {
                        // The whole row opens the item; a click on its own link already does.
                        if (link && !(event.target as HTMLElement).closest("a")) navigate(link)
                      }}
                    >
                      <TableCell className="pl-6 align-top tabular-nums sm:align-middle">{item.time ?? "—"}</TableCell>
                      <TableCell>
                        {link ? (
                          <Link to={link} className="font-medium underline-offset-4 hover:underline">
                            {calendarItemWhat(item)}
                          </Link>
                        ) : (
                          <span className="font-medium">{calendarItemWhat(item)}</span>
                        )}
                        <CalendarItemTopic item={item} />
                        {item.type !== "class" && (
                          <span className="ml-2 text-xs text-muted-foreground">{calendarItemTypeLabel(item)}</span>
                        )}
                        {where && <span className="block text-sm text-muted-foreground sm:hidden">{where}</span>}
                      </TableCell>
                      {teacher ? (
                        <>
                          <TableCell className="hidden sm:table-cell">{item.group?.name ?? "—"}</TableCell>
                          <TableCell className="hidden sm:table-cell">{item.place ?? "—"}</TableCell>
                        </>
                      ) : (
                        <TableCell className="hidden sm:table-cell">{item.place ?? "—"}</TableCell>
                      )}
                      <TableCell className="pr-6 text-right">
                        {link && (
                          <>
                            <Link
                              to={link}
                              tabIndex={-1}
                              className="hidden text-sm text-primary underline-offset-4 hover:underline sm:inline"
                            >
                              Abrir
                            </Link>
                            <ChevronRight aria-hidden="true" className="ml-auto size-4 text-muted-foreground sm:hidden" />
                          </>
                        )}
                      </TableCell>
                    </TableRow>
                  )
                })}
              </TableBody>
            </Table>
          )}
        </SectionCard>
      )}
    </section>
  )
}
