import type { ReactNode } from "react"
import { Link, useLocation } from "react-router-dom"

import { Button } from "@/components/ui/button"
import { canRetry, isOurFailure, requestErrorMessages, type RequestErrorInfo } from "@/lib/requestError"
import { cn } from "@/lib/utils"

interface RequestErrorNoticeProps {
  error: RequestErrorInfo
  /** Replaces the default text of the error kind. */
  message?: ReactNode
  /** Repeats the same request; only offered when trying again can work. */
  onRetry?: () => void
  className?: string
}

/**
 * Notice for a failed request (see `lib/requestError.ts`). Offers «Probar de
 * nuevo» for a lost connection, an ended session or our failure, and the link
 * to «Ayuda y sugerencias» (default option «Algo no funciona») only for our
 * failure. Both links open in a new tab, so what the person wrote stays here.
 */
export function RequestErrorNotice({ error, message, onRetry, className }: RequestErrorNoticeProps) {
  const location = useLocation()

  return (
    <div role="alert" className={cn("flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-destructive", className)}>
      <span>{message ?? requestErrorMessages[error.kind]}</span>
      {error.kind === "session_expired" && (
        <a href="/login" target="_blank" rel="noreferrer" className="underline underline-offset-4">
          Volver a entrar (en otra pestaña)
        </a>
      )}
      {onRetry && canRetry(error.kind) && (
        <Button type="button" variant="outline" size="sm" onClick={onRetry}>
          Probar de nuevo
        </Button>
      )}
      {isOurFailure(error.kind) && (
        <Link
          to={`/ayuda?desde=${encodeURIComponent(location.pathname)}`}
          target="_blank"
          rel="noreferrer"
          className="underline underline-offset-4"
        >
          Si sigue pasando, avisanos
        </Link>
      )}
    </div>
  )
}
