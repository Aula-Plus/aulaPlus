import { render, screen, waitFor, within } from "@testing-library/react"
import userEvent from "@testing-library/user-event"
import { MemoryRouter } from "react-router-dom"
import { beforeEach, describe, expect, it, vi } from "vitest"
import type { MaterialRow } from "@/types"
import { MaterialsPage } from "./MaterialsPage"
import * as materialsApi from "./materialsApi"

vi.mock("./materialsApi")
vi.mock("@/features/auth/AuthContext", () => ({
  useAuth: () => ({ user: { id: 1, name: "Ana", email: "a@x.com", roles, school: { id: 1, name: "Colegio Modelo" } } }),
}))

let roles = ["teacher"]

const options = {
  subjects: [{ id: 3, name: "Matemática" }],
  grades: [{ id: 8, label: "5° de Primaria" }],
  groups: [{ id: 5, name: "5°A", grade_id: 8, subject_ids: [3] }],
}

function row(overrides: Partial<MaterialRow> = {}): MaterialRow {
  return {
    kind: "upload",
    id: 11,
    material_id: 11,
    assessment_id: null,
    title: "Fracciones equivalentes",
    type: "guide",
    tags: ["fracciones"],
    format: "pdf",
    group: { id: 5, name: "5°A" },
    owner_name: "Ana",
    is_mine: true,
    catalog_status: null,
    published_at: null,
    published_by_name: null,
    curricular_items: [],
    created_at: "2026-10-10T10:00:00Z",
    can: { publish: true, remove_from_catalog: false, delete: true },
    ...overrides,
  }
}

function page(data: MaterialRow[], current = 1, last = 1, total = data.length): materialsApi.MaterialsPage {
  return { data, meta: { current_page: current, last_page: last, total } }
}

function renderAt(path = "/materiales") {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <MaterialsPage />
    </MemoryRouter>,
  )
}

describe("MaterialsPage", () => {
  beforeEach(() => {
    vi.clearAllMocks()
    roles = ["teacher"]
    vi.mocked(materialsApi.fetchMaterialOptions).mockResolvedValue(options)
    vi.mocked(materialsApi.fetchMaterials).mockResolvedValue(page([row()]))
    vi.mocked(materialsApi.fetchProgramItems).mockResolvedValue([])
  })

  it("shows nothing until both subject and grade are chosen (hard prefilter)", async () => {
    renderAt()
    expect(await screen.findByText("Elegí una materia y un nivel para ver los materiales.")).toBeInTheDocument()

    await userEvent.selectOptions(await screen.findByLabelText("Materia"), "3")
    expect(materialsApi.fetchMaterials).not.toHaveBeenCalled()
    await userEvent.selectOptions(screen.getByLabelText("Nivel"), "8")

    expect(await screen.findByText("Fracciones equivalentes")).toBeInTheDocument()
    expect(materialsApi.fetchMaterials).toHaveBeenCalledWith("generated", 3, 8)
    expect(screen.getByText("Solo tuyo")).toBeInTheDocument()
  })

  it("needs «Revisé que no tenga datos de alumnos» before publishing a file", async () => {
    vi.mocked(materialsApi.publishMaterial).mockResolvedValue(row({ catalog_status: "published" }))
    renderAt("/materiales?materia=3&nivel=8")
    await screen.findByText("Fracciones equivalentes")

    await userEvent.click(screen.getByRole("button", { name: "Proponer al catálogo" }))
    const dialog = await screen.findByRole("dialog")
    const publish = within(dialog).getByRole("button", { name: "Publicar" })
    expect(publish).toBeDisabled()

    await userEvent.click(within(dialog).getByLabelText("Revisé que no tenga datos de alumnos."))
    await userEvent.click(publish)

    await waitFor(() => expect(materialsApi.publishMaterial).toHaveBeenCalledWith(11))
  })

  it("opens the catalog for everyone and lets Psicopedagogía take a material out", async () => {
    roles = ["psychopedagogue"]
    vi.mocked(materialsApi.fetchMaterials).mockResolvedValue(
      page([
        row({
          group: null,
          is_mine: false,
          catalog_status: "published",
          published_by_name: "Ana",
          can: { publish: false, remove_from_catalog: true, delete: false },
        }),
      ]),
    )
    vi.mocked(materialsApi.removeFromCatalog).mockResolvedValue(row({ catalog_status: "removed" }))
    renderAt("/materiales?materia=3&nivel=8&solapa=institucional")

    expect(await screen.findByText("Catálogo institucional — Matemática, 5° de Primaria")).toBeInTheDocument()
    expect(materialsApi.fetchMaterials).toHaveBeenCalledWith("catalog", 3, 8)

    await userEvent.click(screen.getByRole("button", { name: "Sacar del catálogo" }))
    const dialog = await screen.findByRole("dialog")
    await userEvent.click(within(dialog).getByRole("button", { name: "Sacar del catálogo" }))
    await waitFor(() => expect(materialsApi.removeFromCatalog).toHaveBeenCalledWith(11, null))
  })

  it("sends the optional «Motivo» when taking a material out of the catalog", async () => {
    roles = ["director"]
    vi.mocked(materialsApi.fetchMaterials).mockResolvedValue(
      page([
        row({
          group: null,
          is_mine: false,
          catalog_status: "published",
          can: { publish: false, remove_from_catalog: true, delete: false },
        }),
      ]),
    )
    vi.mocked(materialsApi.removeFromCatalog).mockResolvedValue(row({ catalog_status: "removed" }))
    renderAt("/materiales?materia=3&nivel=8&solapa=institucional")
    await screen.findByText("Fracciones equivalentes")

    await userEvent.click(screen.getByRole("button", { name: "Sacar del catálogo" }))
    const dialog = await screen.findByRole("dialog")
    expect(within(dialog).getByText(/recibe un aviso/)).toBeInTheDocument()
    const reason = within(dialog).getByLabelText("Motivo (opcional)")
    expect(reason).toHaveAttribute("maxLength", "500")
    await userEvent.type(reason, "  Ya hay una guía igual.  ")
    expect(within(dialog).getByText("26 de 500 caracteres")).toBeInTheDocument()
    await userEvent.click(within(dialog).getByRole("button", { name: "Sacar del catálogo" }))

    await waitFor(() => expect(materialsApi.removeFromCatalog).toHaveBeenCalledWith(11, "Ya hay una guía igual."))
  })

  it("keeps the pages loaded with «Ver más» after an action", async () => {
    roles = ["psychopedagogue"]
    const second = row({
      id: 12,
      material_id: 12,
      title: "Guía de decimales",
      group: null,
      is_mine: false,
      catalog_status: "published",
      can: { publish: false, remove_from_catalog: true, delete: false },
    })
    vi.mocked(materialsApi.fetchMaterials).mockImplementation(async (_tab, _subject, _grade, pageNumber) =>
      pageNumber === 2 ? page([second], 2, 2, 51) : page([row({ group: null, is_mine: false })], 1, 2, 51),
    )
    vi.mocked(materialsApi.removeFromCatalog).mockResolvedValue(second)
    renderAt("/materiales?materia=3&nivel=8&solapa=institucional")
    await screen.findByText("Fracciones equivalentes")
    await userEvent.click(screen.getByRole("button", { name: "Ver más (1 de 51)" }))
    await screen.findByText("Guía de decimales")

    await userEvent.click(screen.getByRole("button", { name: "Sacar del catálogo" }))
    await userEvent.click(within(await screen.findByRole("dialog")).getByRole("button", { name: "Sacar del catálogo" }))

    await waitFor(() => expect(materialsApi.removeFromCatalog).toHaveBeenCalledWith(12, null))
    await waitFor(() => expect(materialsApi.fetchMaterials).toHaveBeenCalledTimes(4))
    expect(screen.getByText("Fracciones equivalentes")).toBeInTheDocument()
    expect(screen.getByText("Guía de decimales")).toBeInTheDocument()
  })

  it("loads the next page with «Ver más»", async () => {
    vi.mocked(materialsApi.fetchMaterials)
      .mockResolvedValueOnce(page([row()], 1, 2, 51))
      .mockResolvedValueOnce(page([row({ id: 12, material_id: 12, title: "Guía de decimales" })], 2, 2, 51))
    renderAt("/materiales?materia=3&nivel=8")
    await screen.findByText("Fracciones equivalentes")

    await userEvent.click(screen.getByRole("button", { name: "Ver más (1 de 51)" }))

    expect(await screen.findByText("Guía de decimales")).toBeInTheDocument()
    expect(screen.getByText("Fracciones equivalentes")).toBeInTheDocument()
    expect(materialsApi.fetchMaterials).toHaveBeenLastCalledWith("generated", 3, 8, 2)
    expect(screen.queryByRole("button", { name: /Ver más/ })).not.toBeInTheDocument()
  })

  it("shows the server's reason when an action is refused", async () => {
    vi.mocked(materialsApi.deleteMaterial).mockRejectedValue({
      response: { status: 403, data: { message: "Este material no es tuyo." } },
    })
    renderAt("/materiales?materia=3&nivel=8")
    await screen.findByText("Fracciones equivalentes")

    await userEvent.click(screen.getByRole("button", { name: "Eliminar" }))
    const dialog = await screen.findByRole("dialog")
    await userEvent.click(within(dialog).getByRole("button", { name: "Eliminar" }))

    expect(await screen.findByText("Este material no es tuyo.")).toBeInTheDocument()
  })

  it("does not offer Dirección an upload", async () => {
    roles = ["director"]
    renderAt()
    await screen.findByText("Elegí una materia y un nivel para ver los materiales.")
    expect(screen.queryByRole("button", { name: /Subir un recurso propio/ })).not.toBeInTheDocument()
  })

  it("uploads a material with the title help and says when the program has no elements", async () => {
    vi.mocked(materialsApi.uploadMaterial).mockResolvedValue(row())
    renderAt("/materiales?materia=3&nivel=8")
    await userEvent.click(await screen.findByRole("button", { name: /Subir un recurso propio/ }))

    expect(
      screen.getByText("Ponele palabras clave sobre los contenidos de este material para que sea fácil de ubicar."),
    ).toBeInTheDocument()
    expect(
      await screen.findByText("Todavía no hay elementos del programa cargados para esta materia."),
    ).toBeInTheDocument()

    const file = new File(["%PDF-1.4"], "guia.pdf", { type: "application/pdf" })
    await userEvent.upload(screen.getByLabelText("Archivo"), file)
    await userEvent.type(screen.getByLabelText("Título"), "Fracciones equivalentes")
    await userEvent.type(screen.getByLabelText("Etiquetas"), "fracciones, 5°")
    await userEvent.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

    await waitFor(() =>
      expect(materialsApi.uploadMaterial).toHaveBeenCalledWith(
        expect.objectContaining({
          groupId: 5,
          subjectId: 3,
          title: "Fracciones equivalentes",
          tags: ["fracciones", "5°"],
          publish: false,
        }),
      ),
    )
  })

  describe("when the upload fails", () => {
    const user = userEvent.setup({ applyAccept: false })

    async function fillUpload(file: File) {
      renderAt("/materiales?materia=3&nivel=8")
      await user.click(await screen.findByRole("button", { name: /Subir un recurso propio/ }))
      await screen.findByText("Todavía no hay elementos del programa cargados para esta materia.")
      await user.upload(screen.getByLabelText("Archivo"), file)
      await user.type(screen.getByLabelText("Título"), "Fracciones equivalentes")
    }

    function pdf(megabytes = 0): File {
      const file = new File(["%PDF-1.4"], "guia.pdf", { type: "application/pdf" })
      if (megabytes > 0) Object.defineProperty(file, "size", { value: megabytes * 1024 * 1024 })
      return file
    }

    function failure(status: number, data: unknown = {}) {
      return Object.assign(new Error(String(status)), { isAxiosError: true, response: { status, data } })
    }

    it("rejects a file over 20 MB without calling the server, under the Archivo field", async () => {
      await fillUpload(pdf(21))
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(
        screen.getByText("El archivo pesa 21 MB y el máximo es 20 MB. Probá con uno más liviano o dividilo en partes."),
      ).toBeInTheDocument()
      expect(screen.getByLabelText("Archivo")).toHaveAttribute("aria-invalid", "true")
      expect(materialsApi.uploadMaterial).not.toHaveBeenCalled()
    })

    it("says a file just over the limit weighs more than 20 MB (one decimal, rounded up)", async () => {
      const file = pdf()
      Object.defineProperty(file, "size", { value: 20 * 1024 * 1024 + 1 })
      await fillUpload(file)
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(
        screen.getByText("El archivo pesa 20,1 MB y el máximo es 20 MB. Probá con uno más liviano o dividilo en partes."),
      ).toBeInTheDocument()
      expect(materialsApi.uploadMaterial).not.toHaveBeenCalled()
    })

    it("says an empty file is empty, not that its type is wrong", async () => {
      await fillUpload(new File([], "vacio.pdf", { type: "application/pdf" }))
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(screen.getByText("El archivo está vacío. Elegí otro archivo.")).toBeInTheDocument()
      expect(materialsApi.uploadMaterial).not.toHaveBeenCalled()
    })

    it("never shows the server's own text: an English 404 reads in Spanish", async () => {
      vi.mocked(materialsApi.uploadMaterial).mockRejectedValue(
        failure(404, { message: "The route api/v1/materials could not be found." }),
      )
      await fillUpload(pdf())
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(await screen.findByRole("alert")).toHaveTextContent("Eso ya no está disponible. Recargá la página.")
      expect(screen.queryByText(/could not be found/)).not.toBeInTheDocument()
    })

    it("names the field in Spanish when the server refuses another field in English", async () => {
      vi.mocked(materialsApi.uploadMaterial).mockRejectedValue(
        failure(422, { errors: { title: ["The title field must not be greater than 200 characters."] } }),
      )
      await fillUpload(pdf())
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(await screen.findByText("Escribí un título de hasta 200 caracteres.")).toBeInTheDocument()
      expect(screen.queryByText(/must not be greater/)).not.toBeInTheDocument()
    })

    it("says the session ended (419), offers to sign in again in another tab and keeps what was filled", async () => {
      vi.mocked(materialsApi.uploadMaterial).mockRejectedValueOnce(failure(419, { message: "CSRF token mismatch." }))
      await fillUpload(pdf())
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(await screen.findByRole("alert")).toHaveTextContent("Tu sesión se cerró.")
      expect(screen.queryByText(/CSRF/)).not.toBeInTheDocument()
      expect(screen.getByRole("link", { name: "Volver a entrar (en otra pestaña)" })).toHaveAttribute("target", "_blank")
      expect(screen.getByRole("button", { name: "Probar de nuevo" })).toBeInTheDocument()
      expect(screen.getByLabelText("Título")).toHaveValue("Fracciones equivalentes")
    })

    it("rejects a type that is not accepted, naming its extension", async () => {
      await fillUpload(new File(["PK"], "trabajos.ZIP", { type: "application/zip" }))
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(
        screen.getByText(
          "Los archivos .zip no se pueden subir. Se aceptan PDF, Word, PowerPoint, Excel e imágenes PNG o JPG.",
        ),
      ).toBeInTheDocument()
      expect(materialsApi.uploadMaterial).not.toHaveBeenCalled()
    })

    it("rejects a file without an extension", async () => {
      await fillUpload(new File(["x"], "notas", { type: "" }))
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(
        screen.getByText(
          "Ese tipo de archivo no se puede subir. Se aceptan PDF, Word, PowerPoint, Excel e imágenes PNG o JPG.",
        ),
      ).toBeInTheDocument()
      expect(materialsApi.uploadMaterial).not.toHaveBeenCalled()
    })

    it("shows the server's English size refusal in Spanish under the Archivo field", async () => {
      vi.mocked(materialsApi.uploadMaterial).mockRejectedValue(
        failure(422, { errors: { file: ["The file field must not be greater than 20480 kilobytes."] } }),
      )
      await fillUpload(pdf())
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(
        await screen.findByText("El archivo pasa el máximo de 20 MB. Probá con uno más liviano o dividilo en partes."),
      ).toBeInTheDocument()
      expect(screen.queryByText(/kilobytes/)).not.toBeInTheDocument()
      expect(screen.getByLabelText("Archivo")).toHaveAttribute("aria-invalid", "true")
    })

    it("shows a 413 with the same size text", async () => {
      vi.mocked(materialsApi.uploadMaterial).mockRejectedValue(failure(413))
      await fillUpload(pdf())
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(
        await screen.findByText("El archivo pasa el máximo de 20 MB. Probá con uno más liviano o dividilo en partes."),
      ).toBeInTheDocument()
    })

    it("tells who to ask when there is no permission, without «Probar de nuevo»", async () => {
      vi.mocked(materialsApi.uploadMaterial).mockRejectedValue(failure(403, { message: "This action is unauthorized." }))
      await fillUpload(pdf())
      await user.click(screen.getByRole("button", { name: "Guardar en mis materiales" }))

      expect(await screen.findByRole("alert")).toHaveTextContent(
        "No tenés permiso para subir materiales a ese grupo y materia. Si deberías poder, pedíselo a Dirección.",
      )
      expect(screen.queryByRole("button", { name: "Probar de nuevo" })).not.toBeInTheDocument()
    })

    it("offers «Probar de nuevo» on our failure, repeating the same save and keeping what was filled", async () => {
      vi.mocked(materialsApi.uploadMaterial).mockRejectedValueOnce(failure(500)).mockResolvedValueOnce(row())
      await fillUpload(pdf())
      await user.click(screen.getByLabelText(/Revisé que no tenga datos de alumnos/))
      await user.click(screen.getByRole("button", { name: "Guardar y proponer al catálogo" }))

      expect(await screen.findByText("Algo falló de nuestro lado.")).toBeInTheDocument()
      expect(screen.getByRole("link", { name: "Si sigue pasando, avisanos" })).toBeInTheDocument()
      expect(screen.getByLabelText("Título")).toHaveValue("Fracciones equivalentes")
      expect(screen.getByLabelText("Grupo")).toHaveValue("5")

      await user.click(screen.getByRole("button", { name: "Probar de nuevo" }))

      await waitFor(() => expect(materialsApi.uploadMaterial).toHaveBeenCalledTimes(2))
      expect(materialsApi.uploadMaterial).toHaveBeenLastCalledWith(
        expect.objectContaining({ title: "Fracciones equivalentes", publish: true }),
      )
    })
  })
})
