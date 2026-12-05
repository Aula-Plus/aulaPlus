import { useCallback, useEffect, useState } from "react"
import { Link } from "react-router-dom"
import { Button } from "@/components/ui/button"
import { RequestErrorNotice } from "@/components/ui/request-error-notice"
import { SectionCard } from "@/components/ui/section-card"
import { describeRequestError, type RequestErrorInfo } from "@/lib/requestError"
import { canOpenAccommodationsInbox } from "@/lib/permissions"
import type { User } from "@/types"
import { fetchPendingAnnualReviews } from "./accommodationsPtpApi"

/**
 * Psychopedagogy's «Revisión anual» task in Inicio (P01-DEC-06, P06-DEC-04;
 * ClickUp 1dfd3mc4bgc): a single row with how many students with
 * accommodations in force still lack this school year's review, opening the
 * «Revisión anual» tab of «Ajustes y PTP». It is a projection of those
 * records (P01-DEC-02): with nothing pending, the row is not there. If it
 * fails to load, the card shows the shared error notice with «Probar de nuevo»
 * (reloading only this row), so the Inicio's «!» always has a message inside.
 */
export function AnnualReviewTask({
  user,
  onCountChange,
}: {
  user: User
  /** The Inicio's «Hoy» tab: 1 while the row is there, `null` loading, `"error"` failed. */
  onCountChange?: (count: number | null | "error") => void
}) {
  const allowed = canOpenAccommodationsInbox(user)
  const [count, setCount] = useState<number | null>(null)
  const [error, setError] = useState<RequestErrorInfo | null>(null)
  const [attempt, setAttempt] = useState(0)

  useEffect(() => {
    if (!allowed) return
    let cancelled = false
    fetchPendingAnnualReviews().then(
      (value) => {
        if (!cancelled) setCount(value)
      },
      (err: unknown) => {
        if (!cancelled) setError(describeRequestError(err))
      },
    )
    return () => {
      cancelled = true
    }
  }, [allowed, attempt])

  const retry = useCallback(() => {
    setError(null)
    setCount(null)
    setAttempt((value) => value + 1)
  }, [])

  useEffect(() => {
    onCountChange?.(!allowed ? 0 : error ? "error" : count === null ? null : count > 0 ? 1 : 0)
  }, [allowed, error, count, onCountChange])

  if (!allowed) return null

  if (error) {
    return (
      <SectionCard title="Tareas">
        <RequestErrorNotice error={error} onRetry={retry} />
      </SectionCard>
    )
  }

  if (!count) return null

  return (
    <SectionCard title="Tareas">
      <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border p-3 text-sm">
        <div>
          <p className="font-medium">
            Revisión anual: {count === 1 ? "1 alumno" : `${count} alumnos`}
          </p>
          <p className="text-muted-foreground">
            Tienen ajustes vigentes y no se marcó la revisión en el año lectivo.
          </p>
        </div>
        <Button asChild size="sm" variant="outline">
          <Link to="/ajustes-y-ptp?solapa=revision-anual">Abrir la revisión anual</Link>
        </Button>
      </div>
    </SectionCard>
  )
}
