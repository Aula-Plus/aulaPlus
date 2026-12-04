import { render, screen, waitFor } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"

import { WorkListSection } from "./WorkListSection"
import * as myWorkApi from "./myWorkApi"
import type { MyAssessmentRow, MyClassRow, MyWorkPage } from "./myWorkApi"

const filters = {
  groups: [
    { id: 1, name: "5°A" },
    { id: 2, name: "4°A" },
  ],
  grades: [{ id: 9, label: "5.° de Primaria" }],
  subjects: [{ id: 3, name: "Matemática" }],
}

function page<Row>(rows: Row[], meta: Partial<MyWorkPage<Row>["meta"]> = {}): MyWorkPage<Row> {
  return { data: rows, meta: { current_page: 1, last_page: 1, per_page: 25, total: rows.length, ...meta }, filters }
}

const aClass: MyClassRow = {
  id: 77,
  title: "Comparar fracciones",
  date: "2026-11-18",
  status: "planned",
  closing_result: null,
  group: { id: 1, name: "5°A", grade: "5.° de Primaria" },
  subject: { id: 3, name: "Matemática" },
}

const anAssessment: MyAssessmentRow = {
  id: 10,
  purpose: "Unidad 1",
  type: "written",
  administered_at: "2026-09-10",
  group: { id: 1, name: "5°A", grade: "5.° de Primaria" },
  subject: { id: 3, name: "Matemática" },
}

afterEach(() => {
  vi.restoreAllMocks()
})

describe("WorkListSection", () => {
  it("lists a group's classes with subject and status filters only, each linking to its class", async () => {
    const fetch = vi.spyOn(myWorkApi, "fetchScopedClassSessions").mockResolvedValue(page([aClass]))
    const user = userEvent.setup()
    render(
      <MemoryRouter>
        <WorkListSection scope={{ kind: "group", id: 1 }} />
      </MemoryRouter>,
    )

    expect(await screen.findByRole("link", { name: "Comparar fracciones" })).toHaveAttribute("href", "/clase/77")
    expect(fetch).toHaveBeenLastCalledWith({ kind: "group", id: 1 }, {})
    // The group and its grade are fixed in a group's list.
    expect(screen.queryByLabelText("Grupo")).not.toBeInTheDocument()
    expect(screen.queryByLabelText("Generación")).not.toBeInTheDocument()

    await user.selectOptions(screen.getByLabelText("Materia"), "3")
    await waitFor(() => expect(fetch).toHaveBeenLastCalledWith({ kind: "group", id: 1 }, { subject_id: "3" }))
    await user.selectOptions(screen.getByLabelText("Estado"), "cancelled")
    await waitFor(() =>
      expect(fetch).toHaveBeenLastCalledWith({ kind: "group", id: 1 }, { subject_id: "3", status: "cancelled" }),
    )
  })

  it("switches to the assessments, which open the group's assessments without coming back to «Mis evaluaciones»", async () => {
    vi.spyOn(myWorkApi, "fetchScopedClassSessions").mockResolvedValue(page([aClass]))
    const fetchAssessments = vi.spyOn(myWorkApi, "fetchScopedAssessments").mockResolvedValue(page([anAssessment]))
    const user = userEvent.setup()
    render(
      <MemoryRouter>
        <WorkListSection scope={{ kind: "group", id: 1 }} />
      </MemoryRouter>,
    )

    await screen.findByRole("link", { name: "Comparar fracciones" })
    await user.click(screen.getByRole("button", { name: "Evaluaciones" }))

    expect(await screen.findByRole("link", { name: "Unidad 1" })).toHaveAttribute("href", "/clases/1/evaluaciones")
    await user.selectOptions(screen.getByLabelText("Tipo de evaluación"), "oral")
    await waitFor(() => expect(fetchAssessments).toHaveBeenLastCalledWith({ kind: "group", id: 1 }, { type: "oral" }))
  })

  it("opens on the assessments when asked to", async () => {
    vi.spyOn(myWorkApi, "fetchScopedAssessments").mockResolvedValue(page([anAssessment]))
    render(
      <MemoryRouter>
        <WorkListSection scope={{ kind: "group", id: 1 }} initialKind="assessments" />
      </MemoryRouter>,
    )

    expect(await screen.findByRole("link", { name: "Unidad 1" })).toBeInTheDocument()
    expect(screen.getByRole("button", { name: "Evaluaciones" })).toHaveAttribute("aria-pressed", "true")
  })

  it("filters a student's list by group and generación too, and pages through it", async () => {
    const fetch = vi
      .spyOn(myWorkApi, "fetchScopedClassSessions")
      .mockResolvedValue(page([aClass], { last_page: 2, total: 30 }))
    const user = userEvent.setup()
    render(
      <MemoryRouter>
        <WorkListSection scope={{ kind: "student", id: 5 }} />
      </MemoryRouter>,
    )

    await screen.findByText("Página 1 de 2 (30 clases)")
    await user.selectOptions(screen.getByLabelText("Grupo"), "2")
    await waitFor(() => expect(fetch).toHaveBeenLastCalledWith({ kind: "student", id: 5 }, { group_id: "2" }))
    await user.selectOptions(screen.getByLabelText("Generación"), "9")
    await waitFor(() =>
      expect(fetch).toHaveBeenLastCalledWith({ kind: "student", id: 5 }, { group_id: "2", school_grade_id: "9" }),
    )
    await user.click(screen.getByRole("button", { name: "Siguiente" }))
    await waitFor(() =>
      expect(fetch).toHaveBeenLastCalledWith(
        { kind: "student", id: 5 },
        { group_id: "2", school_grade_id: "9", page: "2" },
      ),
    )
  })

  it("says when there is nothing yet, and when the list can't load", async () => {
    vi.spyOn(myWorkApi, "fetchScopedClassSessions").mockResolvedValue(page([]))
    const { unmount } = render(
      <MemoryRouter>
        <WorkListSection scope={{ kind: "student", id: 5 }} />
      </MemoryRouter>,
    )
    expect(await screen.findByText("Todavía no hay clases de este alumno.")).toBeInTheDocument()
    unmount()

    vi.spyOn(myWorkApi, "fetchScopedAssessments").mockRejectedValue(new Error("boom"))
    render(
      <MemoryRouter>
        <WorkListSection scope={{ kind: "group", id: 1 }} initialKind="assessments" />
      </MemoryRouter>,
    )
    expect(await screen.findByRole("alert")).toHaveTextContent("No pudimos cargar las evaluaciones de este grupo.")
  })
})
