import type { ReactNode } from "react"
import { Link } from "react-router-dom"
import { Button } from "@/components/ui/button"

/**
 * A full-screen notice with a single way back home. Shared on purpose by
 * NotFoundPage and NoAccessPage (ClickUp 1dfd3mc3qj8): both are a closed door,
 * so they look the same. A screen may add one line under the title (e.g.
 * «Ajustes y PTP/PEI» tells each role where it does see accommodations).
 */
export function NoticeScreen({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <div className="flex flex-col items-center justify-center gap-4 py-16 text-center">
      <h1 className="text-2xl font-semibold">{title}</h1>
      {children && <p className="max-w-prose text-sm text-muted-foreground">{children}</p>}
      <Button asChild>
        <Link to="/">Volver al inicio</Link>
      </Button>
    </div>
  )
}
