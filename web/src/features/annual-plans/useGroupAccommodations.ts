import { useEffect, useState } from "react"

import type { UnitAccommodationType } from "./unitApi"

/**
 * Loads «Ajustes del grupo, por tipo» for «A mano» once per screen: `null`
 * while loading, `failed` when the request did not succeed.
 */
export function useGroupAccommodations(load: () => Promise<UnitAccommodationType[]>) {
  const [accommodations, setAccommodations] = useState<UnitAccommodationType[] | null>(null)
  const [failed, setFailed] = useState(false)

  useEffect(() => {
    let active = true
    load()
      .then((rows) => {
        if (!active) return
        setAccommodations(rows)
        setFailed(false)
      })
      .catch(() => {
        if (active) setFailed(true)
      })
    return () => {
      active = false
    }
  }, [load])

  return { accommodations, failed }
}
