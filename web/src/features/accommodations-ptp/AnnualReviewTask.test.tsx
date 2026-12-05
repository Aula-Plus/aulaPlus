import { render, screen } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"
import type { Role } from "@/types"
import * as ptpApi from "./accommodationsPtpApi"
import { AnnualReviewTask } from "./AnnualReviewTask"

function httpError(status: number) {
  return Object.assign(new Error(String(status)), { isAxiosError: true, response: { status, data: {} } })
}

function renderTask(role: Role) {
  return render(
    <MemoryRouter>
      <AnnualReviewTask user={{ id: 1, name: "Laura", email: "l@escuela.test", roles: [role] }} />
    </MemoryRouter>,
  )
}

describe("AnnualReviewTask", () => {
  afterEach(() => vi.restoreAllMocks())

  it("shows psychopedagogy one row with how many reviews are missing, opening the tab", async () => {
    vi.spyOn(ptpApi, "fetchPendingAnnualReviews").mockResolvedValue(13)

    renderTask("psychopedagogue")

    expect(await screen.findByText("Revisión anual: 13 alumnos")).toBeInTheDocument()
    expect(screen.getByRole("link", { name: "Abrir la revisión anual" })).toHaveAttribute(
      "href",
      "/ajustes-y-ptp?solapa=revision-anual",
    )
  })

  it("is not there when nothing is pending, nor for other roles", async () => {
    const fetch = vi.spyOn(ptpApi, "fetchPendingAnnualReviews").mockResolvedValue(0)

    const { container } = renderTask("psychopedagogue")
    await vi.waitFor(() => expect(fetch).toHaveBeenCalled())
    expect(container).toBeEmptyDOMElement()

    fetch.mockClear()
    const other = renderTask("director")
    expect(other.container).toBeEmptyDOMElement()
    expect(fetch).not.toHaveBeenCalled()
  })

  it("reports one task while the row is there, none when it is not, and nothing while loading", async () => {
    vi.spyOn(ptpApi, "fetchPendingAnnualReviews").mockResolvedValue(13)
    const onCountChange = vi.fn()

    render(
      <MemoryRouter>
        <AnnualReviewTask user={{ id: 1, name: "Laura", email: "l@escuela.test", roles: ["psychopedagogue"] }} onCountChange={onCountChange} />
      </MemoryRouter>,
    )

    expect(onCountChange).toHaveBeenCalledWith(null)
    await vi.waitFor(() => expect(onCountChange).toHaveBeenLastCalledWith(1))
  })

  it("reports no task for roles without the review", () => {
    const onCountChange = vi.fn()

    render(
      <MemoryRouter>
        <AnnualReviewTask user={{ id: 1, name: "Ana", email: "a@escuela.test", roles: ["teacher"] }} onCountChange={onCountChange} />
      </MemoryRouter>,
    )

    expect(onCountChange).toHaveBeenLastCalledWith(0)
  })

  it("reports the error when the pending reviews fail to load", async () => {
    vi.spyOn(ptpApi, "fetchPendingAnnualReviews").mockRejectedValue(new Error("boom"))
    const onCountChange = vi.fn()

    render(
      <MemoryRouter>
        <AnnualReviewTask user={{ id: 1, name: "Laura", email: "l@escuela.test", roles: ["psychopedagogue"] }} onCountChange={onCountChange} />
      </MemoryRouter>,
    )

    await vi.waitFor(() => expect(onCountChange).toHaveBeenLastCalledWith("error"))
  })

  it("shows the shared error notice when the pending reviews fail to load, and «Probar de nuevo» loads them again", async () => {
    const fetch = vi
      .spyOn(ptpApi, "fetchPendingAnnualReviews")
      .mockRejectedValueOnce(httpError(500))
      .mockResolvedValueOnce(4)
    const onCountChange = vi.fn()

    render(
      <MemoryRouter>
        <AnnualReviewTask user={{ id: 1, name: "Laura", email: "l@escuela.test", roles: ["psychopedagogue"] }} onCountChange={onCountChange} />
      </MemoryRouter>,
    )

    expect(await screen.findByRole("alert")).toHaveTextContent("Algo falló de nuestro lado.")
    expect(screen.getByRole("heading", { name: "Tareas" })).toBeInTheDocument()

    await userEvent.click(screen.getByRole("button", { name: "Probar de nuevo" }))

    expect(await screen.findByText("Revisión anual: 4 alumnos")).toBeInTheDocument()
    expect(screen.queryByRole("alert")).not.toBeInTheDocument()
    expect(fetch).toHaveBeenCalledTimes(2)
    await vi.waitFor(() => expect(onCountChange).toHaveBeenLastCalledWith(1))
  })
})
