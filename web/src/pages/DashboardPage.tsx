import { useId, useRef, useState, type KeyboardEvent } from "react"
import { ChevronLeft, ChevronRight } from "lucide-react"
import { useAuth } from "@/features/auth/AuthContext"
import { AlertsSection } from "@/features/alerts/AlertsSection"
import { Button } from "@/components/ui/button"
import { PageHeader } from "@/components/ui/page-header"
import { FollowUpNotices } from "@/features/tracking/FollowUpNotices"
import { FollowUpsSectionView } from "@/features/tracking/FollowUpsSection"
import { useFollowUpsInbox } from "@/features/tracking/useFollowUpsInbox"
import { TodayInCalendar } from "@/features/calendar/TodayInCalendar"
import { AnnualReviewTask } from "@/features/accommodations-ptp/AnnualReviewTask"
import { MeetingActionsTask } from "@/features/psychopedagogy-space/MeetingActionsTask"
import { cn, formatLongDate } from "@/lib/utils"

/** A block's count: a number, `null` while it loads (no false 0), or `"error"`. */
type BlockCount = number | null | "error"

type Tab = "today" | "alerts" | "followUps"

const TABS: { id: Tab; label: string }[] = [
  { id: "today", label: "Hoy" },
  { id: "alerts", label: "Alertas" },
  { id: "followUps", label: "Seguimientos" },
]

/** Adds counts from several sources: one failure is enough for «!». */
function sum(...counts: BlockCount[]): BlockCount {
  if (counts.includes("error")) return "error"
  if (counts.includes(null)) return null
  return (counts as number[]).reduce((total, count) => total + count, 0)
}

function tabName(label: string, count: BlockCount): string {
  if (count === null) return label
  if (count === "error") return `${label}, no se pudo cargar`
  return `${label}, ${count === 1 ? "1 pendiente" : `${count} pendientes`}`
}

/**
 * Inicio (route `/`, documento vivo screen 01 «¿Qué tenés que hacer hoy?»;
 * ClickUp 1dfd3mc2wwz). One screen for the three roles: the alerts that reach
 * the user, each with its three ways out, and their pending follow-ups with
 * their deadline. Both lists come from the same records and endpoints as
 * «Alertas y seguimientos», so what each role sees is decided server-side and
 * a row leaves as soon as the alert or follow-up is resolved (P01-DEC-02).
 *
 * One block at a time (entrega I1, Eitán 03/12): tabs «Hoy · Alertas N ·
 * Seguimientos N», each with its number, ‹ › and the keyboard arrows to move
 * (stopping at both ends); it starts on «Hoy». The three panels stay mounted
 * and the inactive ones hidden, so each block loads once on entry and the
 * numbers are there from the start.
 *
 * «Hoy»: «Hoy en tu calendario» (P01-HOY-01, PA-089; ClickUp 1dfd3mc4bgh)
 * reads today's dates from the Calendar, and below it the loose tasks:
 * Psychopedagogy's single «Revisión anual: N alumnos» row (P01-DEC-06, ClickUp
 * 1dfd3mc4bgc) and the actions of a meeting left to the user (screen 10,
 * P10-DEC-08). Its number is dates plus tasks.
 *
 * «Alertas»: alerts and notices together (P01-DEC-03), the «Avisos» below the
 * alerts with «N avisos sin leer · Marcar todos como leídos» on top; its
 * number is open alerts plus unread notices. «Seguimientos» is only the work
 * with a deadline. The page owns the follow-ups/notices state so both blocks
 * share one load, and an alert's way out (which may link a follow-up) reloads it.
 */
export function DashboardPage() {
  const { user } = useAuth()
  const inbox = useFollowUpsInbox()
  const baseId = useId()
  const [active, setActive] = useState<Tab>("today")
  const tabRefs = useRef<Record<Tab, HTMLButtonElement | null>>({ today: null, alerts: null, followUps: null })
  const [calendarCount, setCalendarCount] = useState<BlockCount>(null)
  const [annualReviewCount, setAnnualReviewCount] = useState<BlockCount>(null)
  const [meetingActionsCount, setMeetingActionsCount] = useState<BlockCount>(null)
  const [alertsCount, setAlertsCount] = useState<BlockCount>(null)

  if (!user) return null

  const inboxCount = (count: number): BlockCount =>
    inbox.loadFailed ? "error" : inbox.followUps === null ? null : count
  const counts: Record<Tab, BlockCount> = {
    today: sum(calendarCount, annualReviewCount, meetingActionsCount),
    alerts: sum(alertsCount, inboxCount(inbox.notifications.length)),
    followUps: inboxCount(inbox.followUps?.length ?? 0),
  }

  const index = TABS.findIndex((tab) => tab.id === active)

  function select(next: number, focus = false) {
    const tab = TABS[Math.min(Math.max(next, 0), TABS.length - 1)].id
    setActive(tab)
    if (focus) tabRefs.current[tab]?.focus()
  }

  function onKeyDown(event: KeyboardEvent<HTMLDivElement>) {
    const target = { ArrowLeft: index - 1, ArrowRight: index + 1, Home: 0, End: TABS.length - 1 }[event.key]
    if (target === undefined) return
    event.preventDefault()
    select(target, true)
  }

  const tabId = (tab: Tab) => `${baseId}-tab-${tab}`
  const panelId = (tab: Tab) => `${baseId}-panel-${tab}`

  return (
    <div className="grid gap-6">
      <div className="grid gap-1">
        <p className="text-sm text-muted-foreground">Hola, {user.name}</p>
        <PageHeader title="¿Qué tenés que hacer hoy?" description={formatLongDate(new Date())} />
      </div>
      {/* The arrows hug the tabs (prototype B1); on a phone the three tabs fit
          and are tapped directly, so the arrows are not shown there. */}
      <div className="flex min-w-0 items-center gap-1 border-b">
        <Button
          type="button"
          variant="ghost"
          size="icon-sm"
          className="hidden sm:inline-flex"
          aria-label="Pestaña anterior"
          disabled={index === 0}
          onClick={() => select(index - 1)}
        >
          <ChevronLeft />
        </Button>
        <div
          role="tablist"
          aria-label="Bloques del Inicio"
          className="flex min-w-0 gap-1 overflow-x-auto"
          onKeyDown={onKeyDown}
        >
          {TABS.map((tab) => {
            const selected = tab.id === active
            const count = counts[tab.id]
            return (
              <button
                key={tab.id}
                ref={(element) => {
                  tabRefs.current[tab.id] = element
                }}
                type="button"
                role="tab"
                id={tabId(tab.id)}
                aria-selected={selected}
                aria-controls={panelId(tab.id)}
                aria-label={tabName(tab.label, count)}
                tabIndex={selected ? 0 : -1}
                onClick={() => setActive(tab.id)}
                className={cn(
                  "-mb-px flex shrink-0 items-center gap-2 border-b-2 px-2 py-2 text-sm font-medium sm:px-3",
                  selected
                    ? "border-primary text-foreground"
                    : "border-transparent text-muted-foreground hover:text-foreground",
                )}
              >
                {tab.label}
                {count !== null && (
                  <span
                    aria-hidden="true"
                    className={cn(
                      "rounded-full px-2 text-xs tabular-nums",
                      count === "error" ? "bg-destructive/10 text-destructive" : "bg-muted text-foreground",
                    )}
                  >
                    {count === "error" ? "!" : count}
                  </span>
                )}
              </button>
            )
          })}
        </div>
        <Button
          type="button"
          variant="ghost"
          size="icon-sm"
          className="hidden sm:inline-flex"
          aria-label="Pestaña siguiente"
          disabled={index === TABS.length - 1}
          onClick={() => select(index + 1)}
        >
          <ChevronRight />
        </Button>
      </div>
      <div
        role="tabpanel"
        id={panelId("today")}
        aria-labelledby={tabId("today")}
        hidden={active !== "today"}
        className="grid gap-6"
      >
        <TodayInCalendar user={user} onCountChange={setCalendarCount} />
        <AnnualReviewTask user={user} onCountChange={setAnnualReviewCount} />
        <MeetingActionsTask onCountChange={setMeetingActionsCount} />
      </div>
      <div role="tabpanel" id={panelId("alerts")} aria-labelledby={tabId("alerts")} hidden={active !== "alerts"}>
        <AlertsSection compact onAlertChanged={() => void inbox.reload()} onCountChange={setAlertsCount}>
          <FollowUpNotices inbox={inbox} showError showMarkAll />
        </AlertsSection>
      </div>
      <div
        role="tabpanel"
        id={panelId("followUps")}
        aria-labelledby={tabId("followUps")}
        hidden={active !== "followUps"}
      >
        <FollowUpsSectionView inbox={inbox} compact />
      </div>
    </div>
  )
}
