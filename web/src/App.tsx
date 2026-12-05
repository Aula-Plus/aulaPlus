import { BrowserRouter, Navigate, Route, Routes } from "react-router-dom"
import { AuthProvider } from "@/features/auth/AuthProvider"
import { ProtectedLayout } from "@/components/ProtectedLayout"
import { LoginPage } from "@/pages/LoginPage"
import { AcceptInvitationPage } from "@/features/auth/AcceptInvitationPage"
import { DashboardPage } from "@/pages/DashboardPage"
import { NotFoundPage } from "@/pages/NotFoundPage"
import { GroupsListPage } from "@/features/groups/GroupsListPage"
import { GroupFormPage } from "@/features/groups/GroupFormPage"
import { GroupUpcomingRedirect } from "@/features/groups/GroupUpcomingSection"
import { StudentsListPage } from "@/features/students/StudentsListPage"
import { StudentFormPage } from "@/features/students/StudentFormPage"
import { StudentTrackingPage } from "@/features/tracking/StudentTrackingPage"
import { StudentHistoryPage } from "@/features/tracking/StudentHistoryPage"
import { GroupTrackingPage } from "@/features/tracking/GroupTrackingPage"
import { LimitsPage } from "@/features/users/LimitsPage"
import { GradesVisibilityPage } from "@/features/tracking/GradesVisibilityPage"
import { OfficialScalesPage } from "@/features/official-scales/OfficialScalesPage"
import { SchoolYearPage } from "@/features/school-year/SchoolYearPage"
import { OnboardingPage } from "@/features/onboarding/OnboardingPage"
import { CommentSettingsPage } from "@/features/tracking/CommentSettingsPage"
import { SupportPage } from "@/features/support/SupportPage"
import { AdoptionDashboardPage } from "@/features/tracking/AdoptionDashboardPage"
import { AssessmentsPage } from "@/features/assessments/AssessmentsPage"
import { ScreeningTestDesignPage } from "@/features/screening-tests/ScreeningTestDesignPage"
import { ScreeningTestApplicationPage } from "@/features/screening-tests/ScreeningTestApplicationPage"
import { SubjectsPage } from "@/features/subjects/SubjectsPage"
import { MaterialsPage } from "@/features/materials/MaterialsPage"
import { SchoolStructurePage } from "@/features/school-structure/SchoolStructurePage"
import { UsersListPage } from "@/features/users/UsersListPage"
import { UserFormPage } from "@/features/users/UserFormPage"
import { AlertSettingsPage } from "@/features/alerts/AlertSettingsPage"
import { AlertsAndFollowUpsPage } from "@/features/alerts/AlertsAndFollowUpsPage"
import { AnnualPlansListPage } from "@/features/annual-plans/AnnualPlansListPage"
import { AnnualPlanPage } from "@/features/annual-plans/AnnualPlanPage"
import { UnitPage } from "@/features/annual-plans/UnitPage"
import { CalendarPage } from "@/features/calendar/CalendarPage"
import { GroupComparisonPage } from "@/features/group-comparison/GroupComparisonPage"
import { NotificationsPage } from "@/features/notifications/NotificationsPage"
import { AccommodationsPtpPage } from "@/features/accommodations-ptp/AccommodationsPtpPage"
import { IndicatorsPage } from "@/features/indicators/IndicatorsPage"
import { NewClassPage } from "@/features/classes/NewClassPage"
import { ClassProposalPage } from "@/features/classes/ClassProposalPage"
import { ClassPage } from "@/features/classes/ClassPage"
import { MyWorkPage } from "@/features/my-work/MyWorkPage"
import { PersonalProgramPage } from "@/features/personal-programs/PersonalProgramPage"
import { NewAssessmentPage } from "@/features/my-work/NewAssessmentPage"
import { PsychopedagogySpacePage } from "@/features/psychopedagogy-space/PsychopedagogySpacePage"

function App() {
  return (
    <AuthProvider>
      <BrowserRouter>
        <Routes>
          <Route path="/login" element={<LoginPage />} />
          <Route path="/aceptar-invitacion" element={<AcceptInvitationPage />} />
          <Route
            path="/"
            element={
              <ProtectedLayout>
                <DashboardPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/clases"
            element={
              <ProtectedLayout>
                <GroupsListPage />
              </ProtectedLayout>
            }
          >
            <Route path="nueva" element={<GroupFormPage />} />
            <Route path=":id" element={<GroupFormPage />} />
          </Route>
          <Route
            path="/alumnos"
            element={
              <ProtectedLayout>
                <StudentsListPage />
              </ProtectedLayout>
            }
          >
            <Route path="nuevo" element={<StudentFormPage />} />
            <Route path=":id" element={<StudentFormPage />} />
          </Route>
          <Route
            path="/alumnos/:id/seguimiento"
            element={
              <ProtectedLayout>
                <StudentTrackingPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/alumnos/:id/historial"
            element={
              <ProtectedLayout>
                <StudentHistoryPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/ajustes/comentarios"
            element={
              <ProtectedLayout>
                <CommentSettingsPage />
              </ProtectedLayout>
            }
          />
          {/* «Mis seguimientos» is now part of «Alertas y seguimientos». */}
          <Route path="/mis-seguimientos" element={<Navigate to="/alertas" replace />} />
          <Route
            path="/clases/:id/seguimiento"
            element={
              <ProtectedLayout>
                <GroupTrackingPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/clases/:id/proximas"
            element={
              <ProtectedLayout>
                <GroupUpcomingRedirect />
              </ProtectedLayout>
            }
          />
          <Route
            path="/clases/:id/evaluaciones"
            element={
              <ProtectedLayout>
                <AssessmentsPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/clases/:id/pruebas-de-sondeo"
            element={
              <ProtectedLayout>
                <ScreeningTestApplicationPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/pruebas-de-sondeo/tipos"
            element={
              <ProtectedLayout>
                <ScreeningTestDesignPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/colegio"
            element={
              <ProtectedLayout>
                <SchoolStructurePage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/programa-anual"
            element={
              <ProtectedLayout>
                <AnnualPlansListPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/programa-anual/:id"
            element={
              <ProtectedLayout>
                <AnnualPlanPage />
              </ProtectedLayout>
            }
          />
          {/* Screens 14 «Nueva clase» and 15 «Propuesta de clase» (ClickUp 86e3jujh0).
              «/clases» is the groups list, so a class lives under «/clase». */}
          <Route
            path="/nueva-clase"
            element={
              <ProtectedLayout>
                <NewClassPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/propuesta-de-clase/:id"
            element={
              <ProtectedLayout>
                <ClassProposalPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/clase/:id"
            element={
              <ProtectedLayout>
                <ClassPage />
              </ProtectedLayout>
            }
          />
          {/* «Mis clases» and «Mis evaluaciones» (ClickUp 1dfd3mc6fjv): a
              teacher's accumulated classes and assessments, with filters. */}
          <Route
            path="/mis-clases"
            element={
              <ProtectedLayout>
                <MyWorkPage kind="classes" />
              </ProtectedLayout>
            }
          />
          <Route
            path="/mis-evaluaciones"
            element={
              <ProtectedLayout>
                <MyWorkPage kind="assessments" />
              </ProtectedLayout>
            }
          />
          {/* A PTP/PEI (ClickUp 1dfd3mc4bgc delivery 4): new, or one to open. */}
          <Route
            path="/ptp-pei/:id"
            element={
              <ProtectedLayout>
                <PersonalProgramPage />
              </ProtectedLayout>
            }
          />
          {/* «Nueva evaluación», the second tab of «Evaluaciones» (delivery 3). */}
          <Route
            path="/nueva-evaluacion"
            element={
              <ProtectedLayout>
                <NewAssessmentPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/materiales"
            element={
              <ProtectedLayout>
                <MaterialsPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/unidades/:id"
            element={
              <ProtectedLayout>
                <UnitPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/materias"
            element={
              <ProtectedLayout>
                <SubjectsPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/usuarios"
            element={
              <ProtectedLayout>
                <UsersListPage />
              </ProtectedLayout>
            }
          >
            <Route path="nueva" element={<UserFormPage />} />
            <Route path=":id" element={<UserFormPage />} />
          </Route>
          <Route
            path="/usuarios/limites"
            element={
              <ProtectedLayout>
                <LimitsPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/ajustes/calificaciones"
            element={
              <ProtectedLayout>
                <GradesVisibilityPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/administracion/evaluacion-y-juicios"
            element={
              <ProtectedLayout>
                <OfficialScalesPage />
              </ProtectedLayout>
            }
          />
          {/* Año y calendario (screen 26): direction closes and opens the year. */}
          <Route
            path="/administracion/ano-y-calendario"
            element={
              <ProtectedLayout>
                <SchoolYearPage />
              </ProtectedLayout>
            }
          />
          {/* Puesta en marcha (screen 29): direction reads the onboarding record. */}
          <Route
            path="/administracion/puesta-en-marcha"
            element={
              <ProtectedLayout>
                <OnboardingPage />
              </ProtectedLayout>
            }
          />
          <Route path="/ajustes/notas" element={<Navigate to="/ajustes/calificaciones" replace />} />
          <Route
            path="/ajustes/informes-ia"
            element={<Navigate to="/usuarios/limites" replace />}
          />
          <Route
            path="/alertas"
            element={
              <ProtectedLayout>
                <AlertsAndFollowUpsPage />
              </ProtectedLayout>
            }
          />
          {/* Indicadores y cruces (screen 30): Psicopedagogía y Dirección. */}
          <Route
            path="/indicadores-y-cruces"
            element={
              <ProtectedLayout>
                <IndicatorsPage />
              </ProtectedLayout>
            }
          />
          {/* Comparativa por año de cursada (screen 05): Psicopedagogía y Dirección. */}
          <Route
            path="/comparativa"
            element={
              <ProtectedLayout>
                <GroupComparisonPage />
              </ProtectedLayout>
            }
          />
          {/* Espacio de psicopedagogía (screen 10): Psicopedagogía, and Dirección with its limited view. */}
          <Route
            path="/espacio-psicopedagogia"
            element={
              <ProtectedLayout>
                <PsychopedagogySpacePage />
              </ProtectedLayout>
            }
          />
          {/* Ajustes y PTP (screen 06): psychopedagogy's inbox; other roles get its note. */}
          <Route
            path="/ajustes-y-ptp"
            element={
              <ProtectedLayout>
                <AccommodationsPtpPage />
              </ProtectedLayout>
            }
          />
          {/* Notificaciones (screen 22): every role's own notice history. */}
          <Route
            path="/notificaciones"
            element={
              <ProtectedLayout>
                <NotificationsPage />
              </ProtectedLayout>
            }
          />
          {/* Calendario (screen 21) and the teacher's private «Mis horarios» tab. */}
          {["/calendario", "/calendario/mis-horarios"].map((path) => (
            <Route
              key={path}
              path={path}
              element={
                <ProtectedLayout>
                  <CalendarPage />
                </ProtectedLayout>
              }
            />
          ))}
          <Route
            path="/configuracion/alertas"
            element={
              <ProtectedLayout>
                <AlertSettingsPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/adopcion"
            element={
              <ProtectedLayout>
                <AdoptionDashboardPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="/ayuda"
            element={
              <ProtectedLayout>
                <SupportPage />
              </ProtectedLayout>
            }
          />
          <Route
            path="*"
            element={
              <ProtectedLayout>
                <NotFoundPage />
              </ProtectedLayout>
            }
          />
        </Routes>
      </BrowserRouter>
    </AuthProvider>
  )
}

export default App
