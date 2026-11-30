import { render, screen } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { afterEach, describe, expect, it, vi } from "vitest"

import { FollowButton } from "./FollowButton"
import * as followApi from "./followApi"

describe("FollowButton («Seguir», ClickUp 1dfd3mc56kp)", () => {
  afterEach(() => vi.restoreAllMocks())

  it("follows a class and then stops following it", async () => {
    const spy = vi.spyOn(followApi, "setFollowing").mockImplementation(async (_target, follow) => follow)
    render(<FollowButton target={{ kind: "class", id: 77 }} followed={false} />)

    await userEvent.click(screen.getByRole("button", { name: "Seguir" }))
    expect(spy).toHaveBeenLastCalledWith({ kind: "class", id: 77 }, true)
    expect(await screen.findByText("Está en tu calendario")).toBeInTheDocument()

    await userEvent.click(screen.getByRole("button", { name: "Dejar de seguir" }))
    expect(spy).toHaveBeenLastCalledWith({ kind: "class", id: 77 }, false)
    expect(await screen.findByRole("button", { name: "Seguir" })).toBeInTheDocument()
    expect(screen.queryByText("Está en tu calendario")).not.toBeInTheDocument()
  })

  it("keeps the state and says so when the server refuses", async () => {
    vi.spyOn(followApi, "setFollowing").mockRejectedValue(new Error("403"))
    render(<FollowButton target={{ kind: "assessment", id: 5 }} followed={false} />)

    await userEvent.click(screen.getByRole("button", { name: "Seguir" }))
    expect(await screen.findByRole("alert")).toHaveTextContent("No pudimos seguirla.")
    expect(screen.getByRole("button", { name: "Seguir" })).toBeInTheDocument()
  })
})
