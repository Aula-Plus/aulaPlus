import { useState } from "react"
import { Button } from "@/components/ui/button"
import { setFollowing, type FollowTarget } from "./followApi"

/**
 * «Seguir» a class or an assessment (screen 21, PA-124, ClickUp 1dfd3mc56kp
 * entrega 2): it joins the person's own calendar, and «Dejar de seguir» takes
 * it out. Shown only where the person can already see what they follow.
 */
/** `followed` is the state on mount; the button keeps its own after each tap. */
export function FollowButton({ target, followed }: { target: FollowTarget; followed: boolean }) {
  const [current, setCurrent] = useState(followed)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function toggle() {
    setBusy(true)
    setError(null)
    try {
      setCurrent(await setFollowing(target, !current))
    } catch {
      setError(current ? "No pudimos dejar de seguirla." : "No pudimos seguirla.")
    } finally {
      setBusy(false)
    }
  }

  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      {current && <span className="text-xs text-muted-foreground">Está en tu calendario</span>}
      <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => void toggle()}>
        {current ? "Dejar de seguir" : "Seguir"}
      </Button>
      {error && (
        <span role="alert" className="text-xs text-destructive">
          {error}
        </span>
      )}
    </span>
  )
}
