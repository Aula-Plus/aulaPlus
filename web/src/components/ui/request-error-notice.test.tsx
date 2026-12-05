import { render, screen } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter, Route, Routes } from "react-router-dom"
import { describe, expect, it, vi } from "vitest"
import type { RequestErrorInfo, RequestErrorKind } from "@/lib/requestError"
import { RequestErrorNotice } from "./request-error-notice"

function info(kind: RequestErrorKind): RequestErrorInfo {
  return { kind, status: null, fieldErrors: {} }
}

function renderNotice(props: Parameters<typeof RequestErrorNotice>[0], path = "/grupos/12/evaluaciones") {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <Routes>
        <Route path="*" element={<RequestErrorNotice {...props} />} />
      </Routes>
    </MemoryRouter>,
  )
}

describe("RequestErrorNotice", () => {
  it("shows the default text of the kind as an alert", () => {
    renderNotice({ error: info("rate_limited") })

    expect(screen.getByRole("alert")).toHaveTextContent("Se hicieron muchos pedidos seguidos. Probá de nuevo en un rato.")
  })

  it("lets the screen replace the text", () => {
    renderNotice({ error: info("forbidden"), message: "No tenés permiso para eliminar esta evaluación." })

    expect(screen.getByRole("alert")).toHaveTextContent("No tenés permiso para eliminar esta evaluación.")
  })

  it.each(["offline", "unreachable", "server", "session_expired"] as const)("offers «Probar de nuevo» for %s", async (kind) => {
    const onRetry = vi.fn()
    renderNotice({ error: info(kind), onRetry })

    await userEvent.click(screen.getByRole("button", { name: "Probar de nuevo" }))

    expect(onRetry).toHaveBeenCalledOnce()
  })

  it.each(["validation", "forbidden", "not_found", "too_large", "rate_limited", "unknown"] as const)(
    "does not offer «Probar de nuevo» for %s",
    (kind) => {
      renderNotice({ error: info(kind), onRetry: vi.fn() })

      expect(screen.queryByRole("button", { name: "Probar de nuevo" })).not.toBeInTheDocument()
    },
  )

  it("does not offer «Probar de nuevo» when the screen cannot retry", () => {
    renderNotice({ error: info("server") })

    expect(screen.queryByRole("button", { name: "Probar de nuevo" })).not.toBeInTheDocument()
  })

  it.each(["unreachable", "server"] as const)(
    "links to Ayuda in a new tab, with the current screen, for %s",
    (kind) => {
      renderNotice({ error: info(kind) })

      const link = screen.getByRole("link", { name: "Si sigue pasando, avisanos" })
      // A new tab: going to Ayuda never throws away what the person wrote here.
      expect(link).toHaveAttribute("target", "_blank")
      expect(link).toHaveAttribute("href", "/ayuda?desde=%2Fgrupos%2F12%2Fevaluaciones")
    },
  )

  it("says the session ended and offers to sign in again in another tab", () => {
    renderNotice({ error: info("session_expired"), onRetry: vi.fn() })

    expect(screen.getByRole("alert")).toHaveTextContent("Tu sesión se cerró.")
    const link = screen.getByRole("link", { name: "Volver a entrar (en otra pestaña)" })
    expect(link).toHaveAttribute("href", "/login")
    expect(link).toHaveAttribute("target", "_blank")
    expect(screen.getByRole("button", { name: "Probar de nuevo" })).toBeInTheDocument()
    expect(screen.queryByRole("link", { name: "Si sigue pasando, avisanos" })).not.toBeInTheDocument()
  })

  it.each(["offline", "forbidden", "validation", "rate_limited", "session_expired"] as const)("does not send %s to support", (kind) => {
    renderNotice({ error: info(kind) })

    expect(screen.queryByRole("link", { name: "Si sigue pasando, avisanos" })).not.toBeInTheDocument()
  })
})
