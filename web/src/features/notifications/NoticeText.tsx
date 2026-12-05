import { Link } from "react-router-dom"
import { formatShortDate } from "@/lib/utils"
import type { AppNotification } from "@/types"

/**
 * What one notice says, and the link to the screen where it is resolved
 * (screen 22: a notice says what happened and leads to where the role can see
 * it; it never names a diagnosis nor the content of a record). Shared by the
 * «Avisos» block of the Inicio / «Alertas y seguimientos» and by the
 * Notificaciones screen.
 *
 * `studentName` lets a caller that already knows the student (e.g. from its
 * pending follow-ups list) name them where the payload carries ids only.
 */
export function NoticeText({ notice, studentName }: { notice: AppNotification; studentName?: string | null }) {
  const data = notice.data
  switch (data.type) {
    case "calendar_event_invited":
      return (
        <span>
          {data.invited_by_name ?? "Alguien"} te sumó a «{data.title}» del {formatShortDate(data.date)}
          {data.time ? ` a las ${data.time}` : ""}. Ya está en tu calendario.{" "}
          <Link className="underline" to={`/calendario?vista=lista&desde=${data.date}&hasta=${data.date}`}>
            Ver en el calendario
          </Link>
        </span>
      )
    case "calendar_event_cancelled":
      return (
        <span>
          Se canceló «{data.title}» del {formatShortDate(data.date)}
          {data.time ? ` a las ${data.time}` : ""}
          {data.cancelled_by_name
            ? `: ${data.cancelled_by_name} ${data.event_type === "meeting" ? "lo canceló" : "lo borró"}`
            : ""}
          . Ya no está en tu calendario.
        </span>
      )
    case "calendar_event_uninvited":
      return (
        <span>
          {data.removed_by_name ?? "Alguien"} te sacó de «{data.title}» del {formatShortDate(data.date)}
          {data.time ? ` a las ${data.time}` : ""}. Ya no está en tu calendario.
        </span>
      )
    case "calendar_event_rescheduled":
      return (
        <span>
          Cambió «{data.title}»: ahora es el {formatShortDate(data.date)}
          {data.time ? ` a las ${data.time}` : ""}.{" "}
          <Link className="underline" to={`/calendario?vista=lista&desde=${data.date}&hasta=${data.date}`}>
            Ver en el calendario
          </Link>
        </span>
      )
    case "comment_shared":
      return (
        <span>
          Psicopedagogía te compartió un extracto
          {data.student_name ? ` sobre ${data.student_name}` : ""}.{" "}
          <Link className="underline" to={`/alumnos/${data.student_id}/seguimiento`}>
            Ver ficha del alumno
          </Link>
        </span>
      )
    case "personal_program_edited":
      return (
        <span>
          {data.edited_by_name ?? "Alguien"}{" "}
          {data.action === "created" ? "te sumó como corresponsable del PTP/PEI" : "editó el PTP/PEI"}
          {data.student_name ? ` de ${data.student_name}` : " de un alumno"}.{" "}
          <Link className="underline" to={`/ptp-pei/${data.personal_program_id}`}>
            Ver el PTP/PEI
          </Link>
        </span>
      )
    case "accommodation_confirmed":
      return (
        <span>
          Hay un ajuste nuevo vigente
          {data.student_name ? ` para ${data.student_name}` : " para un alumno de tu grupo"}.{" "}
          <Link className="underline" to={`/alumnos/${data.student_id}/seguimiento`}>
            Ver ajustes en la ficha
          </Link>
        </span>
      )
    case "alert_overdue":
      return (
        <span>
          Una alerta que tenés llegó a su fecha sin salida
          {data.due_date ? ` (plazo al ${formatShortDate(data.due_date)})` : ""}.{" "}
          <Link className="underline" to="/alertas">
            Ver alertas
          </Link>
        </span>
      )
    case "accommodation_proposal_returned":
      return (
        <span>
          Psicopedagogía te devolvió una propuesta de ajuste para corregir.{" "}
          <Link className="underline" to={`/alumnos/${data.student_id}/seguimiento`}>
            Ver ficha del alumno
          </Link>
        </span>
      )
    case "material_published":
      return (
        <span>
          Se agregó un material al catálogo del colegio.{" "}
          <Link
            className="underline"
            to={`/materiales?solapa=institucional&materia=${data.subject_id}&nivel=${data.school_grade_id ?? "none"}`}
          >
            Ver en Materiales
          </Link>
        </span>
      )
    case "material_removed":
      return (
        <span>
          Sacaron del catálogo tu material{data.material_title ? ` «${data.material_title}»` : ""}.
          {data.reason ? ` Motivo: ${data.reason}` : ""}{" "}
          <Link
            className="underline"
            to={`/materiales?materia=${data.subject_id}&nivel=${data.school_grade_id ?? "none"}`}
          >
            Ver en Materiales
          </Link>
        </span>
      )
    case "follow_up_assigned":
      return (
        <span>
          Te asignaron un seguimiento
          {studentName ? ` de ${studentName}` : ""} con fecha {formatShortDate(data.due_date)}.{" "}
          <Link className="underline" to={`/alumnos/${data.student_id}/seguimiento`}>
            Ver ficha del alumno
          </Link>
        </span>
      )
    case "meeting_sheet_fragment":
      return (
        <span>
          Te llegó una planilla de una reunión: lo que te corresponde ya está en la ficha
          {data.student_name ? ` de ${data.student_name}` : " del alumno"}.{" "}
          <Link className="underline" to={`/alumnos/${data.student_id}/seguimiento`}>
            Ver ficha del alumno
          </Link>
        </span>
      )
    case "meeting_action_assigned":
      return (
        <span>
          Te quedó una acción de una reunión, con plazo al {formatShortDate(data.due_date)}.{" "}
          <Link className="underline" to="/">
            Verla en Inicio
          </Link>
        </span>
      )
    default:
      return (
        <span>
          {data.type === "screening_design_changed"
            ? "Cambiaron las franjas"
            : "Dirección volvió atrás tu cambio en las franjas"}
          {data.screening_test_type_name ? ` del screening «${data.screening_test_type_name}»` : " de un screening"}.{" "}
          <Link className="underline" to={`/pruebas-de-sondeo/tipos?abrir=${data.screening_test_type_id}`}>
            Ver diseño
          </Link>
        </span>
      )
  }
}
