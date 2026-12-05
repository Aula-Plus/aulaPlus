import { render, screen, waitFor } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter, Route, Routes, useLocation } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"
import { AuthContext, type AuthContextValue } from "@/features/auth/AuthContext"
import type { Role } from "@/types"

import { MyWorkPage } from "./MyWorkPage"
import * as myWorkApi from "./myWorkApi"
import type { MyAssessmentRow, MyClassRow, MyWorkPage as Page } from "./myWorkApi"

const filters = {
  groups: [
    { id: 1, name: "5°A" },
    { id: 2, name: "6°B" },
  ],
  grades: [{ id: 9, label: "5°" }],
  subjects: [{ id: 3, name: "Matemática" }],
}

function classesPage(rows: MyClassRow[], meta: Partial<Page<MyClassRow>["meta"]> = {}): Page<MyClassRow> {
  return { data: rows, meta: { current_page: 1, last_page: 1, per_page: 25, total: rows.length, ...meta }, filters }
}

const aClass: MyClassRow = {
  id: 77,
  title: "Comparar fracciones",
  date: "2026-11-18",
  status: "planned",
  closing_result: "full",
  group: { id: 1, name: "5°A", grade: "5°" },
  subject: { id: 3, name: "Matemática" },
}

const anAssessment: MyAssessmentRow = {
  id: 10,
  purpose: "Unidad 1",
  type: "written",
  administered_at: "2026-09-10",
  group: { id: 1, name: "5°A", grade: "5°" },
  subject: { id: 3, name: "Matemática" },
}

function renderAt(path: string, kind: "classes" | "assessments", role: Role = "teacher") {
  const value: AuthContextValue = {
    user: { id: 1, name: "Laura", email: "laura@escuela.test", roles: [role] },
    loading: false,
    login: vi.fn(),
    logout: vi.fn(),
  }
  return render(
    <AuthContext value={value}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path={path.split("?")[0]} element={<MyWorkPage kind={kind} />} />
          <Route path="/clase/:id" element={<ClassBackProbe />} />
        </Routes>
      </MemoryRouter>
    </AuthContext>,
  )
}

/** Stands in for the class screen: shows where its «volver» would go. */
function ClassBackProbe() {
  const location = useLocation()
  return <p>Volver a {myWorkApi.returnPath(location.state, myWorkApi.MY_CLASSES_PATH)}</p>
}

afterEach(() => {
  vi.restoreAllMocks()
})

describe("MyWorkPage", () => {
  it("lists the teacher's classes, each linking to its class, and filters by group and generación", async () => {
    const fetch = vi.spyOn(myWorkApi, "fetchMyClassSessions").mockResolvedValue(classesPage([aClass]))
    const user = userEvent.setup()
    renderAt("/mis-clases", "classes")

    expect(await screen.findByRole("link", { name: "Comparar fracciones" })).toHaveAttribute("href", "/clase/77")
    expect(screen.getByText("Cerrada · Todo")).toBeInTheDocument()
    expect(screen.getByText("Matemática · 5°A · 5°")).toBeInTheDocument()
    expect(fetch).toHaveBeenLastCalledWith({})

    await user.selectOptions(screen.getByLabelText("Grupo"), "2")
    await waitFor(() => expect(fetch).toHaveBeenLastCalledWith({ group_id: "2" }))

    await user.selectOptions(screen.getByLabelText("Generación"), "9")
    await waitFor(() => expect(fetch).toHaveBeenLastCalledWith({ group_id: "2", school_grade_id: "9" }))
  })

  it("reads the filters from the URL and pages through the list", async () => {
    const fetch = vi
      .spyOn(myWorkApi, "fetchMyClassSessions")
      .mockResolvedValue(classesPage([aClass], { last_page: 2, total: 30 }))
    const user = userEvent.setup()
    renderAt("/mis-clases?materia=3&estado=cancelled", "classes")

    await screen.findByText("Página 1 de 2 (30 clases)")
    expect(fetch).toHaveBeenLastCalledWith({ subject_id: "3", status: "cancelled" })

    await user.click(screen.getByRole("button", { name: "Siguiente" }))
    await waitFor(() => expect(fetch).toHaveBeenLastCalledWith({ subject_id: "3", status: "cancelled", page: "2" }))
  })

  it("says when nothing matches the filters", async () => {
    vi.spyOn(myWorkApi, "fetchMyClassSessions").mockResolvedValue(classesPage([]))
    renderAt("/mis-clases?grupo=1", "classes")

    expect(await screen.findByText("No hay clases con estos filtros.")).toBeInTheDocument()
  })

  it("lists the assessments with a type filter and links to the group's assessments, coming back here", async () => {
    const fetch = vi.spyOn(myWorkApi, "fetchMyAssessments").mockResolvedValue({
      data: [anAssessment],
      meta: { current_page: 1, last_page: 1, per_page: 25, total: 1 },
      filters,
    })
    const user = userEvent.setup()
    renderAt("/mis-evaluaciones", "assessments")

    expect(await screen.findByRole("link", { name: "Unidad 1" })).toHaveAttribute(
      "href",
      "/clases/1/evaluaciones?desde=mis-evaluaciones",
    )
    expect(screen.getByRole("heading", { level: 1, name: "Evaluaciones" })).toBeInTheDocument()
    expect(screen.getByRole("link", { name: "Mis evaluaciones" })).toHaveAttribute("aria-current", "page")
    expect(screen.getByRole("link", { name: "Nueva evaluación" })).toHaveAttribute("href", "/nueva-evaluacion")

    await user.selectOptions(screen.getByLabelText("Tipo de evaluación"), "oral")
    await waitFor(() => expect(fetch).toHaveBeenLastCalledWith({ type: "oral" }))
  })

  it("shows an error when the list can't load", async () => {
    vi.spyOn(myWorkApi, "fetchMyAssessments").mockRejectedValue(new Error("boom"))
    renderAt("/mis-evaluaciones", "assessments")

    expect(await screen.findByRole("alert")).toHaveTextContent("No pudimos cargar tus evaluaciones.")
  })

  it("is the «Mis clases» tab of «Clases», next to «Nueva clase» (delivery 3)", async () => {
    vi.spyOn(myWorkApi, "fetchMyClassSessions").mockResolvedValue(classesPage([aClass]))
    renderAt("/mis-clases", "classes")

    expect(await screen.findByRole("heading", { level: 1, name: "Clases" })).toBeInTheDocument()
    expect(screen.getByRole("link", { name: "Mis clases" })).toHaveAttribute("aria-current", "page")
    expect(screen.getByRole("link", { name: "Nueva clase" })).toHaveAttribute("href", "/nueva-clase")
  })

  it("opens a class so that «volver» comes back with the same filters and page (R2)", async () => {
    vi.spyOn(myWorkApi, "fetchMyClassSessions").mockResolvedValue(classesPage([aClass], { last_page: 2, total: 30 }))
    const user = userEvent.setup()
    renderAt("/mis-clases?grupo=1&pagina=2", "classes")

    await user.click(await screen.findByRole("link", { name: "Comparar fracciones" }))

    expect(await screen.findByText("Volver a /mis-clases?grupo=1&pagina=2")).toBeInTheDocument()
  })

  it.each(["psychopedagogue", "director"] as const)(
    "shows the usual «no disponible» screen to %s, without asking the server (R3)",
    (role) => {
      const classes = vi.spyOn(myWorkApi, "fetchMyClassSessions")
      const assessments = vi.spyOn(myWorkApi, "fetchMyAssessments")
      renderAt("/mis-clases", "classes", role)

      expect(
        screen.getByRole("heading", { level: 1, name: "Esta pantalla no está disponible para tu cuenta" }),
      ).toBeInTheDocument()
      expect(screen.queryByRole("alert")).not.toBeInTheDocument()
      expect(classes).not.toHaveBeenCalled()
      expect(assessments).not.toHaveBeenCalled()
    },
  )
})

describe("returnPath", () => {
  it("only goes back to the expected list", () => {
    expect(myWorkApi.returnPath({ from: "/mis-clases?grupo=1" }, "/mis-clases")).toBe("/mis-clases?grupo=1")
    expect(myWorkApi.returnPath({ from: "/mis-clases" }, "/mis-clases")).toBe("/mis-clases")
    expect(myWorkApi.returnPath({ from: "/usuarios" }, "/mis-clases")).toBe("/mis-clases")
    expect(myWorkApi.returnPath({ from: "/mis-clases-x" }, "/mis-clases")).toBe("/mis-clases")
    expect(myWorkApi.returnPath(null, "/mis-clases")).toBe("/mis-clases")
  })
})
