import { AxiosError, AxiosHeaders } from "axios"
import { afterEach, describe, expect, it, vi } from "vitest"
import { describeRequestError, requestErrorMessages } from "./requestError"

const config = { headers: new AxiosHeaders() }

function answered(status: number, data: unknown = {}): AxiosError {
  return new AxiosError(String(status), "ERR_BAD_RESPONSE", config, null, {
    status,
    statusText: String(status),
    headers: {},
    config,
    data,
  })
}

/** Axios gave up without a response (network down, server not answering, CORS…). */
function unanswered(): AxiosError {
  return new AxiosError("Network Error", "ERR_NETWORK", config, {})
}

function online(value: boolean) {
  vi.spyOn(window.navigator, "onLine", "get").mockReturnValue(value)
}

describe("describeRequestError", () => {
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it.each([
    [403, "forbidden"],
    [404, "not_found"],
    [413, "too_large"],
    [401, "session_expired"],
    [419, "session_expired"],
    [429, "rate_limited"],
    [500, "server"],
    [503, "server"],
    [418, "unknown"],
  ] as const)("classifies a %i as %s", (status, kind) => {
    expect(describeRequestError(answered(status))).toMatchObject({ kind, status })
  })

  it("classifies a 422 as validation and keeps the failed fields", () => {
    const info = describeRequestError(answered(422, { errors: { file: ["The file field must not be greater than 20480 kilobytes."] } }))

    expect(info.kind).toBe("validation")
    expect(info.fieldErrors).toEqual({ file: ["The file field must not be greater than 20480 kilobytes."] })
  })

  it("gives no failed fields when the 422 has none", () => {
    expect(describeRequestError(answered(422, "oops")).fieldErrors).toEqual({})
  })

  it("is offline when there was no answer and the browser has no connection", () => {
    online(false)

    expect(describeRequestError(unanswered())).toMatchObject({ kind: "offline", status: null })
  })

  it("is unreachable (our failure) when there was no answer but the browser is online", () => {
    online(true)

    expect(describeRequestError(unanswered())).toMatchObject({ kind: "unreachable", status: null })
  })

  it("is unknown when the error did not come from a request", () => {
    expect(describeRequestError(new Error("boom"))).toEqual({ kind: "unknown", status: null, fieldErrors: {} })
  })

  it("has a default Spanish text for every kind, without blaming the school for a 429", () => {
    expect(requestErrorMessages.offline).toBe("No hay conexión a internet. Revisá tu conexión y probá de nuevo.")
    expect(requestErrorMessages.unreachable).toBe("No pudimos comunicarnos con Aula+.")
    expect(requestErrorMessages.rate_limited).toBe("Se hicieron muchos pedidos seguidos. Probá de nuevo en un rato.")
    expect(requestErrorMessages.server).toBe("Algo falló de nuestro lado.")
  })
})
