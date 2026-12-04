import { render, screen } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter, Route, Routes, useLocation } from "react-router-dom"
import { describe, expect, it, vi } from "vitest"
import type { RequestErrorInfo, RequestErrorKind } from "@/lib/requestError"
import { RequestErrorNotice } from "./request-error-notice"

function info(kind: RequestErrorKind): RequestErrorInfo {
  return { kind, status: null, fieldErrors: {} }
}

function HelpPage() {
  const location = useLocation()
  return <p>Ayuda desde {(location.state as { from?: string } | null)?.from}</p>
}

function renderNotice(props: Parameters<typeof RequestErrorNotice>[0], path = "/grupos/12/evaluaciones") {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <Routes>
        <Route path="/ayuda" element={<HelpPage />} />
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

  it.each(["offline", "unreachable", "server"] as const)("offers «Probar de nuevo» for %s", async (kind) => {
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

  it.each(["unreachable", "server"] as const)("links to Ayuda with the current screen for %s", async (kind) => {
    renderNotice({ error: info(kind) })

    await userEvent.click(screen.getByRole("link", { name: "Si sigue pasando, avisanos" }))

    expect(screen.getByText("Ayuda desde /grupos/12/evaluaciones")).toBeInTheDocument()
  })

  it.each(["offline", "forbidden", "validation", "rate_limited"] as const)("does not send %s to support", (kind) => {
    renderNotice({ error: info(kind) })

    expect(screen.queryByRole("link", { name: "Si sigue pasando, avisanos" })).not.toBeInTheDocument()
  })
})
