import { useEffect, useState, type ReactNode } from "react"
import { Link } from "react-router-dom"
import { X } from "lucide-react"

import { Button } from "@/components/ui/button"
import { accommodationCategoryLabels } from "@/types"
import type { UnitAccommodationType } from "./unitApi"

/**
 * «A mano»: the group context in a side panel that opens and closes with a
 * button, without leaving the screen (Unidad, screen 13, and Programa anual,
 * screen 12 — PA-118). Starts with the accommodations by type; «Ver el
 * detalle por alumno» unfolds in the same panel. Only what the viewer already
 * sees in each student file is listed (server-side). Each screen passes its
 * «Recursos disponibles» block as `children`.
 */
export function AtHandPanel({
  accommodations,
  failed,
  intro,
  onClose,
  children,
}: {
  accommodations: UnitAccommodationType[] | null
  failed: boolean
  intro: string
  onClose: () => void
  children?: ReactNode
}) {
  const [detail, setDetail] = useState(false)

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => event.key === "Escape" && onClose()
    window.addEventListener("keydown", onKey)
    return () => window.removeEventListener("keydown", onKey)
  }, [onClose])

  return (
    <aside
      role="dialog"
      aria-label="A mano"
      className="fixed inset-y-0 right-0 z-40 flex w-full max-w-md flex-col gap-4 overflow-y-auto border-l bg-background p-4 shadow-lg"
    >
      <div className="flex items-center justify-between gap-2">
        <h2 className="text-lg font-semibold">A mano</h2>
        <Button size="icon" variant="ghost" onClick={onClose} aria-label="Cerrar «A mano»">
          <X aria-hidden="true" />
        </Button>
      </div>
      <p className="text-sm text-muted-foreground">{intro}</p>
      <section className="grid gap-2">
        <h3 className="font-medium">Ajustes del grupo, por tipo</h3>
        {failed ? (
          <p className="text-sm text-destructive">No pudimos cargar los ajustes del grupo.</p>
        ) : accommodations === null ? (
          <p className="text-sm text-muted-foreground">Cargando…</p>
        ) : accommodations.length === 0 ? (
          <p className="text-sm text-muted-foreground">El grupo no tiene ajustes activos.</p>
        ) : (
          <>
            <ul className="grid gap-2 text-sm">
              {accommodations.map((a) => (
                <li key={a.type} className="rounded-md border p-2">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="font-medium">{a.type}</span>
                    <span className="text-muted-foreground">
                      {a.student_count} {a.student_count === 1 ? "alumno" : "alumnos"}
                    </span>
                  </div>
                  {a.category && (
                    <span className="text-xs text-muted-foreground">{accommodationCategoryLabels[a.category]}</span>
                  )}
                  {detail && (
                    <ul className="mt-1 grid gap-0.5">
                      {a.students.map((s) => (
                        <li key={s.id}>
                          <Link className="text-primary underline-offset-2 hover:underline" to={`/alumnos/${s.id}/seguimiento`}>
                            {s.full_name}
                          </Link>
                        </li>
                      ))}
                    </ul>
                  )}
                </li>
              ))}
            </ul>
            <div>
              <Button size="sm" variant="outline" onClick={() => setDetail((d) => !d)} aria-expanded={detail}>
                {detail ? "Ocultar el detalle por alumno" : "Ver el detalle por alumno"}
              </Button>
            </div>
          </>
        )}
      </section>
      {children}
    </aside>
  )
}
