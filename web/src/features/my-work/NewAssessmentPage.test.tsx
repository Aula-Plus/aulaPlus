import { render, screen } from "@testing-library/react"
import { MemoryRouter } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"
import { AuthContext, type AuthContextValue } from "@/features/auth/AuthContext"
import * as groupsApi from "@/features/groups/groupsApi"
import type { Group, Role } from "@/types"
import { NewAssessmentPage } from "./NewAssessmentPage"

function group(id: number, name: string, extra: Partial<Group> = {}): Group {
  return {
    id,
    name,
    level: null,
    education_level: null,
    school_grade: { id: 5, key: "5", label: "5.° de Primaria" },
    school_year: 2026,
    group_profile: null,
    related_documents: null,
    teachers: [],
    ...extra,
  } as Group
}

function renderPage(role: Role) {
  const value: AuthContextValue = {
    user: { id: 1, name: "Laura", email: "laura@escuela.test", roles: [role] },
    loading: false,
    login: vi.fn(),
    logout: vi.fn(),
  }
  return render(
    <AuthContext value={value}>
      <MemoryRouter initialEntries={["/nueva-evaluacion"]}>
        <NewAssessmentPage />
      </MemoryRouter>
    </AuthContext>,
  )
}

afterEach(() => {
  vi.restoreAllMocks()
})

describe("NewAssessmentPage", () => {
  it("is the «Nueva evaluación» tab and leads to each of the teacher's groups, leaving out read-only ones", async () => {
    vi.spyOn(groupsApi, "fetchGroups").mockResolvedValue([
      group(1, "5°A"),
      group(2, "4°B 2025", { read_only: true }),
    ])
    renderPage("teacher")

    expect(screen.getByRole("heading", { level: 1, name: "Evaluaciones" })).toBeInTheDocument()
    expect(screen.getByRole("link", { name: "Nueva evaluación" })).toHaveAttribute("aria-current", "page")
    expect(screen.getByRole("link", { name: "Mis evaluaciones" })).toHaveAttribute("href", "/mis-evaluaciones")

    expect(await screen.findByRole("link", { name: /5°A/ })).toHaveAttribute(
      "href",
      "/clases/1/evaluaciones?desde=mis-evaluaciones",
    )
    expect(screen.queryByRole("link", { name: /4°B 2025/ })).not.toBeInTheDocument()
  })

  it("says when the groups can't load", async () => {
    vi.spyOn(groupsApi, "fetchGroups").mockRejectedValue(new Error("boom"))
    renderPage("teacher")

    expect(await screen.findByRole("alert")).toHaveTextContent("No pudimos cargar tus grupos.")
  })

  it.each(["psychopedagogue", "director"] as const)("shows the «no disponible» screen to %s", (role) => {
    const fetch = vi.spyOn(groupsApi, "fetchGroups")
    renderPage(role)

    expect(
      screen.getByRole("heading", { level: 1, name: "Esta pantalla no está disponible para tu cuenta" }),
    ).toBeInTheDocument()
    expect(fetch).not.toHaveBeenCalled()
  })
})
