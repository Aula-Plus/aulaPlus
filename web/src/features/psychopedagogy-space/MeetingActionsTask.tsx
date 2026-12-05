import { useCallback, useEffect, useState } from "react"
import { Button } from "@/components/ui/button"
import { RequestErrorNotice } from "@/components/ui/request-error-notice"
import { SectionCard } from "@/components/ui/section-card"
import { describeRequestError, type RequestErrorInfo } from "@/lib/requestError"
import { formatShortDate } from "@/lib/utils"
import type { MyMeetingAction } from "@/types"
import { completeMeetingAction, fetchMyMeetingActions } from "./psychopedagogySpaceApi"

/**
 * The actions agreed in a meeting that were left to me (screen 10,
 * P10-DEC-08): each one is a task in my Inicio, with its deadline, until I
 * mark it done. Every role gets it — a teacher never enters the space but
 * does get the actions left to them; only the action's text and deadline and
 * the meeting's type and date reach them, never the rest of the sheet. If
 * they fail to load, the card shows the shared error notice with «Probar de
 * nuevo» (reloading only this list), so the Inicio's «!» always has a message.
 */
export function MeetingActionsTask({
  onCountChange,
}: {
  /** The Inicio's «Hoy» tab: the actions left, `null` loading, `"error"` failed. */
  onCountChange?: (count: number | null | "error") => void
} = {}) {
  const [actions, setActions] = useState<MyMeetingAction[] | null>(null)
  const [loadError, setLoadError] = useState<RequestErrorInfo | null>(null)
  const [attempt, setAttempt] = useState(0)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let cancelled = false
    fetchMyMeetingActions().then(
      (list) => {
        if (!cancelled) setActions(list)
      },
      (err: unknown) => {
        if (!cancelled) setLoadError(describeRequestError(err))
      },
    )
    return () => {
      cancelled = true
    }
  }, [attempt])

  const retry = useCallback(() => {
    setLoadError(null)
    setActions(null)
    setAttempt((value) => value + 1)
  }, [])

  async function markDone(action: MyMeetingAction) {
    setError(null)
    try {
      await completeMeetingAction(action.id)
      setActions((current) => (current ?? []).filter((item) => item.id !== action.id))
    } catch {
      setError("No pudimos marcarla hecha.")
    }
  }

  useEffect(() => {
    onCountChange?.(loadError ? "error" : actions === null ? null : actions.length)
  }, [loadError, actions, onCountChange])

  if (loadError) {
    return (
      <SectionCard title="Acciones de reuniones">
        <RequestErrorNotice error={loadError} onRetry={retry} />
      </SectionCard>
    )
  }

  if (!actions || actions.length === 0) return null

  return (
    <SectionCard title="Acciones de reuniones">
      <ul className="grid gap-2">
        {actions.map((action) => (
          <li key={action.id} className="flex flex-wrap items-center justify-between gap-3 rounded-md border p-3 text-sm">
            <div>
              <p className="font-medium">{action.description}</p>
              <p className="text-muted-foreground">
                Plazo: {formatShortDate(action.due_on)} · De la {action.meeting.sheet_type_name.toLowerCase()} del{" "}
                {formatShortDate(action.meeting.held_on)}
              </p>
            </div>
            <Button size="sm" variant="outline" onClick={() => void markDone(action)}>
              Marcar hecha
            </Button>
          </li>
        ))}
      </ul>
      {error && <p className="mt-2 text-sm text-destructive">{error}</p>}
    </SectionCard>
  )
}
