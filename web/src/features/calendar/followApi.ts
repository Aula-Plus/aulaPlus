import { api } from "@/lib/api"

/**
 * «Seguir» (screen 21, PA-124, ClickUp 1dfd3mc56kp entrega 2): a class or an
 * assessment the person can already see joins their own calendar. The server
 * decides who may follow what (it never widens access).
 */
export type FollowTarget = { kind: "class"; id: number } | { kind: "assessment"; id: number }

function path(target: FollowTarget): string {
  return target.kind === "class"
    ? `/api/v1/class-sessions/${target.id}/follow`
    : `/api/v1/assessments/${target.id}/follow`
}

/** Follow (`true`) or stop following (`false`); resolves to the new state. */
export async function setFollowing(target: FollowTarget, follow: boolean): Promise<boolean> {
  const { data } = follow
    ? await api.put<{ data: { followed: boolean } }>(path(target))
    : await api.delete<{ data: { followed: boolean } }>(path(target))
  return data.data.followed
}
