/**
 * What «Subir un recurso propio» accepts. Mirrors `MAX_KILOBYTES` and
 * `EXTENSIONS` of api/app/Http/Requests/Materials/StoreMaterialRequest.php:
 * change both together. The check on screen is only for the person's
 * experience; the server still decides.
 */
export const UPLOAD_MAX_MEGABYTES = 20
export const UPLOAD_MAX_BYTES = UPLOAD_MAX_MEGABYTES * 1024 * 1024
export const UPLOAD_EXTENSIONS = ["pdf", "docx", "pptx", "xlsx", "odt", "odp", "ods", "png", "jpg", "jpeg"]

/** For the input's `accept`. */
export const UPLOAD_ACCEPT = UPLOAD_EXTENSIONS.map((extension) => `.${extension}`).join(",")

/** OpenDocument is accepted but left out of the text on purpose (Tiago's decision). */
const ACCEPTED_TEXT = "Se aceptan PDF, Word, PowerPoint, Excel e imágenes PNG o JPG."

/** Size refusal when the weight is unknown or did not explain it (a server refusal). */
export const TOO_LARGE_MESSAGE = `El archivo pasa el máximo de ${UPLOAD_MAX_MEGABYTES} MB. Probá con uno más liviano o dividilo en partes.`

/** Type refusal when the extension looked fine but the server did not accept the file. */
export const NOT_ACCEPTED_MESSAGE = `Ese tipo de archivo no se puede subir. ${ACCEPTED_TEXT}`

function extensionOf(name: string): string | null {
  const dot = name.lastIndexOf(".")
  return dot > 0 && dot < name.length - 1 ? name.slice(dot + 1).toLowerCase() : null
}

/** Why the file can't be uploaded, or null when it looks fine. */
export function uploadFileProblem(file: File): string | null {
  if (file.size === 0) return "El archivo está vacío. Elegí otro archivo."
  const extension = extensionOf(file.name)
  if (extension === null) return NOT_ACCEPTED_MESSAGE
  if (!UPLOAD_EXTENSIONS.includes(extension)) {
    return `Los archivos .${extension} no se pueden subir. ${ACCEPTED_TEXT}`
  }
  if (file.size > UPLOAD_MAX_BYTES) {
    // One decimal, rounded up, so a file just over the limit never reads as «20 MB».
    const megabytes = (Math.ceil((file.size / (1024 * 1024)) * 10) / 10).toLocaleString("es-UY")
    return `El archivo pesa ${megabytes} MB y el máximo es ${UPLOAD_MAX_MEGABYTES} MB. Probá con uno más liviano o dividilo en partes.`
  }
  return null
}

/**
 * Spanish text for the server's refusal of the `file` field. Laravel's size
 * refusals («… kilobytes», «failed to upload» when PHP's own limit cuts the
 * upload) come in English; any other `file` refusal is about its type.
 */
export function serverFileMessage(messages: string[]): string {
  return messages.some((message) => /kilobytes|failed to upload/i.test(message))
    ? TOO_LARGE_MESSAGE
    : NOT_ACCEPTED_MESSAGE
}
