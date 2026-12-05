import { render, screen } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter } from "react-router-dom"
import { afterEach, describe, expect, it, vi } from "vitest"
import * as spaceApi from "./psychopedagogySpaceApi"
import { MeetingActionsTask } from "./MeetingActionsTask"

const action = {
  id: 3,
  description: "Confirmar con Lucía si el tiempo extendido alcanza",
  due_on: "2026-11-27",
  done: false,
  meeting: { sheet_type_name: "Reunión de profesores", held_on: "2026-11-18" },
}

function httpError(status: number) {
  return Object.assign(new Error(String(status)), { isAxiosError: true, response: { status, data: {} } })
}

describe("MeetingActionsTask", () => {
  afterEach(() => vi.restoreAllMocks())

  it("lists the actions left to me with their deadline and lets me mark one done", async () => {
    vi.spyOn(spaceApi, "fetchMyMeetingActions").mockResolvedValue([action])
    const complete = vi.spyOn(spaceApi, "completeMeetingAction").mockResolvedValue({ ...action, done: true })
    render(<MeetingActionsTask />)

    expect(await screen.findByText(action.description)).toBeInTheDocument()
    expect(screen.getByText(/Plazo: .*2026 · De la reunión de profesores/)).toBeInTheDocument()

    await userEvent.click(screen.getByRole("button", { name: "Marcar hecha" }))

    expect(complete).toHaveBeenCalledWith(3)
    expect(screen.queryByText(action.description)).not.toBeInTheDocument()
  })

  it("is not there when nothing is left to me", async () => {
    const fetch = vi.spyOn(spaceApi, "fetchMyMeetingActions").mockResolvedValue([])
    const { container } = render(<MeetingActionsTask />)
    await vi.waitFor(() => expect(fetch).toHaveBeenCalled())
    expect(container).toBeEmptyDOMElement()
  })

  it("reports how many actions are left, and one less when one is marked done", async () => {
    vi.spyOn(spaceApi, "fetchMyMeetingActions").mockResolvedValue([action, { ...action, id: 4 }])
    vi.spyOn(spaceApi, "completeMeetingAction").mockResolvedValue({ ...action, done: true })
    const onCountChange = vi.fn()
    render(<MeetingActionsTask onCountChange={onCountChange} />)

    expect(onCountChange).toHaveBeenCalledWith(null)
    await vi.waitFor(() => expect(onCountChange).toHaveBeenLastCalledWith(2))

    await userEvent.click(screen.getAllByRole("button", { name: "Marcar hecha" })[0])

    await vi.waitFor(() => expect(onCountChange).toHaveBeenLastCalledWith(1))
  })

  it("reports the error when the actions fail to load", async () => {
    vi.spyOn(spaceApi, "fetchMyMeetingActions").mockRejectedValue(new Error("boom"))
    const onCountChange = vi.fn()
    render(
      <MemoryRouter>
        <MeetingActionsTask onCountChange={onCountChange} />
      </MemoryRouter>,
    )

    await vi.waitFor(() => expect(onCountChange).toHaveBeenLastCalledWith("error"))
  })

  it("shows the shared error notice when the actions fail to load, and «Probar de nuevo» loads them again", async () => {
    const fetch = vi
      .spyOn(spaceApi, "fetchMyMeetingActions")
      .mockRejectedValueOnce(httpError(500))
      .mockResolvedValueOnce([action])
    const onCountChange = vi.fn()
    render(
      <MemoryRouter>
        <MeetingActionsTask onCountChange={onCountChange} />
      </MemoryRouter>,
    )

    expect(await screen.findByRole("heading", { name: "Acciones de reuniones" })).toBeInTheDocument()
    expect(screen.getByRole("alert")).toHaveTextContent("Algo falló de nuestro lado.")

    await userEvent.click(screen.getByRole("button", { name: "Probar de nuevo" }))

    expect(await screen.findByText(action.description)).toBeInTheDocument()
    expect(screen.queryByRole("alert")).not.toBeInTheDocument()
    expect(fetch).toHaveBeenCalledTimes(2)
    await vi.waitFor(() => expect(onCountChange).toHaveBeenLastCalledWith(1))
  })
})
