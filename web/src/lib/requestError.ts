import { isAxiosError } from "axios"

/**
 * Shared way to tell a person what went wrong with a request ("Errores en
 * pantalla", docs/ARCHITECTURE.md).
 *
 * How to use it on a screen:
 *  1. In the `catch`, call `describeRequestError(err)` and keep the result in
 *     state. Never clear what was on screen because of an error.
 *  2. `validation` (422): mark the failed fields with a Spanish text of your
 *     own (`fieldErrors` keeps the server's keys; its messages may be English).
 *  3. Anything else: render `<RequestErrorNotice error={info} onRetry={…} />`
 *     (`components/ui/request-error-notice.tsx`). Pass `message` to replace the
 *     default text when the screen can say something more precise (e.g. what
 *     the person has no permission for). The notice decides on its own whether
 *     to offer «Probar de nuevo» and the link to «Ayuda y sugerencias».
 *
 * The person's own errors (validation, forbidden, not_found, too_large) tell
 * them what to do, never send them to support. Never show the server's own
 * text: it may be in English. `session_expired` (401/419) offers to sign in
 * again in another tab and then «Probar de nuevo», so nothing written is lost. `offline` is the person's
 * connection; `unreachable` (online but Aula+ didn't answer) and `server` are
 * ours.
 */
export type RequestErrorKind =
  | "validation"
  | "forbidden"
  | "not_found"
  | "too_large"
  | "session_expired"
  | "rate_limited"
  | "server"
  | "offline"
  | "unreachable"
  | "unknown"

export interface RequestErrorInfo {
  kind: RequestErrorKind
  /** HTTP status, or null when there was no answer. */
  status: number | null
  /** Failed fields of a 422, keyed as the server sent them. */
  fieldErrors: Record<string, string[]>
}

/**
 * Default Spanish texts; a screen may replace them with a more precise one.
 * When the notice offers «Probar de nuevo», the text does not repeat it.
 */
export const requestErrorMessages: Record<RequestErrorKind, string> = {
  validation: "Revisá los datos marcados.",
  forbidden: "No tenés permiso para hacer esto. Si deberías poder, pedíselo a Dirección.",
  not_found: "Eso ya no está disponible. Recargá la página.",
  too_large: "Lo que mandaste es demasiado grande.",
  session_expired: "Tu sesión se cerró.",
  rate_limited: "Se hicieron muchos pedidos seguidos. Probá de nuevo en un rato.",
  server: "Algo falló de nuestro lado.",
  offline: "No hay conexión a internet. Revisá tu conexión y probá de nuevo.",
  unreachable: "No pudimos comunicarnos con Aula+.",
  unknown: "No pudimos completar el pedido. Probá de nuevo.",
}

/** Kinds where trying again the same request can work. */
export function canRetry(kind: RequestErrorKind): boolean {
  return kind === "offline" || kind === "unreachable" || kind === "server" || kind === "session_expired"
}

/** Kinds that are our failure, so the person may want to tell us. */
export function isOurFailure(kind: RequestErrorKind): boolean {
  return kind === "unreachable" || kind === "server"
}

function kindForStatus(status: number): RequestErrorKind {
  if (status === 422) return "validation"
  if (status === 403) return "forbidden"
  if (status === 404) return "not_found"
  if (status === 413) return "too_large"
  // 401: not signed in anymore; 419: Laravel's CSRF check failed, which is what
  // a session that ended looks like to a form that was already open.
  if (status === 401 || status === 419) return "session_expired"
  if (status === 429) return "rate_limited"
  if (status >= 500) return "server"
  return "unknown"
}

export function describeRequestError(err: unknown): RequestErrorInfo {
  if (!isAxiosError(err)) return { kind: "unknown", status: null, fieldErrors: {} }

  const status = err.response?.status
  if (status === undefined) {
    const kind = typeof navigator !== "undefined" && navigator.onLine === false ? "offline" : "unreachable"
    return { kind, status: null, fieldErrors: {} }
  }

  const data = err.response?.data as { errors?: unknown } | undefined
  const errors = data && typeof data === "object" && data.errors && typeof data.errors === "object" ? data.errors : {}
  return { kind: kindForStatus(status), status, fieldErrors: errors as Record<string, string[]> }
}
