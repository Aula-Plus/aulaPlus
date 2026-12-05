import { Button } from "@/components/ui/button"
import { RequestErrorNotice } from "@/components/ui/request-error-notice"
import { SectionCard } from "@/components/ui/section-card"
import { NoticeText } from "@/features/notifications/NoticeText"
import { NOTIFICATIONS_LIST_LIMIT } from "./scheduledFollowUpsApi"
import type { FollowUpsInbox } from "./useFollowUpsInbox"

/**
 * «Avisos»: follow-ups assigned to the caller, alerts they have that reached
 * their deadline without a way out («Llegó a su fecha sin salida»), shared
 * extracts, returned proposals, new accommodations in force and screening
 * design changes. A notice is read
 * and dismissed — it is not a new alert and asks for nothing. Renders nothing
 * when there are none.
 *
 * `showError`: the Inicio shows a failed «Marcar como leída» here, next to the notice;
 * «Mis seguimientos» shows it at the top of its section. In the Inicio a
 * failed load of the notices also shows here, with the shared error notice and
 * «Probar de nuevo», so the «!» of the «Alertas» tab always has a message.
 *
 * `showMarkAll`: the Inicio heads the list with «N avisos sin leer · Marcar
 * todos como leídos» (ClickUp 1dfd3mc2wwz, Eitán 5/12; Notificaciones keeps
 * «Marcar todas como leídas»). The server lists at most
 * NOTIFICATIONS_LIST_LIMIT, so a full list reads «50+».
 */
export function FollowUpNotices({
  inbox,
  showError = false,
  showMarkAll = false,
}: {
  inbox: FollowUpsInbox
  showError?: boolean
  showMarkAll?: boolean
}) {
  const { notifications, followUps, dismiss, dismissAll } = inbox
  if (showError && inbox.loadFailed && inbox.loadErrorInfo) {
    return (
      <SectionCard title="Avisos" headingLevel={3}>
        <RequestErrorNotice error={inbox.loadErrorInfo} onRetry={() => void inbox.reload()} />
      </SectionCard>
    )
  }
  if (notifications.length === 0) return null

  // Notices carry ids only; the student's name comes from the pending list.
  const studentNameByFollowUp = new Map(
    (followUps ?? []).map((followUp) => [followUp.id, followUp.student?.full_name]),
  )

  return (
    <SectionCard title="Avisos" headingLevel={3}>
      {showMarkAll && (
        <p className="mb-2 flex flex-wrap items-center gap-2 text-sm">
          <span>{unreadLabel(notifications.length)}</span>
          <span aria-hidden="true">·</span>
          <button
            type="button"
            onClick={() => void dismissAll()}
            className="text-primary underline-offset-4 hover:underline"
          >
            Marcar todos como leídos
          </button>
        </p>
      )}
      {showError && inbox.noticeError && <p className="mb-2 text-sm text-destructive">{inbox.noticeError}</p>}
      <ul className="grid gap-2">
        {notifications.map((notice) => (
          <li key={notice.id} className="flex items-center justify-between gap-3 rounded-md border p-3 text-sm">
            <NoticeText
              notice={notice}
              studentName={
                notice.data.type === "follow_up_assigned"
                  ? studentNameByFollowUp.get(notice.data.follow_up_id)
                  : undefined
              }
            />
            <Button type="button" size="sm" variant="outline" onClick={() => dismiss(notice.id)}>
              Marcar como leída
            </Button>
          </li>
        ))}
      </ul>
    </SectionCard>
  )
}

function unreadLabel(count: number): string {
  if (count >= NOTIFICATIONS_LIST_LIMIT) return `${NOTIFICATIONS_LIST_LIMIT}+ avisos sin leer`
  return count === 1 ? "1 aviso sin leer" : `${count} avisos sin leer`
}
