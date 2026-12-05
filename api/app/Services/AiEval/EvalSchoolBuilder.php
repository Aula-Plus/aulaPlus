<?php

namespace App\Services\AiEval;

use App\Enums\AccommodationCategory;
use App\Enums\AnepPrimaryBody;
use App\Enums\AnepSecondaryBody;
use App\Enums\Role;
use App\Models\Accommodation;
use App\Models\AnnualPlan;
use App\Models\Barrier;
use App\Models\CurricularFramework;
use App\Models\EducationLevel;
use App\Models\Group;
use App\Models\School;
use App\Models\SchoolGrade;
use App\Models\Student;
use App\Models\Subject;
use App\Models\TherapeuticCompanion;
use App\Models\Unit;
use App\Models\User;
use App\Services\DemoSchool\SchoolDataEraser;
use App\Services\SchoolYears\SchoolYearCalendar;
use App\Support\SchoolTime;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds the fictitious school the AI model evaluation runs in (ClickUp
 * 1dfd3mc6exg, «los 14 casos»): the groups, subjects, unit and
 * accommodations the cases need, with one teacher who teaches every subject.
 *
 * Every name is made up here — never real data (Eitán, 29/11: the cases run
 * only with fictitious data). Same approach as DemoSchoolBuilder: no factory
 * or Faker, so it runs where dev dependencies are not installed.
 *
 * It only ever wipes the school with SLUG, and only when that school carries
 * NAME (it built it); any other school with that slug makes it refuse.
 */
class EvalSchoolBuilder
{
    public const SLUG = 'eval-ia';

    public const NAME = 'Colegio de evaluación IA (ficticio)';

    /**
     * Groups of the cases: name, level, grade key, programs besides the ANEP
     * regime, subject keys, students.
     */
    public const GROUPS = [
        '5a' => ['name' => '5.°A', 'level' => 'Primaria', 'grade' => 'primary_5', 'frameworks' => [], 'subjects' => ['mat', 'cn', 'len'], 'students' => 12],
        '5b' => ['name' => '5.°B', 'level' => 'Primaria', 'grade' => 'primary_5', 'frameworks' => [], 'subjects' => ['mat'], 'students' => 11],
        '1a' => ['name' => '1.°A', 'level' => 'Primaria', 'grade' => 'primary_1', 'frameworks' => [], 'subjects' => ['len'], 'students' => 10],
        'i5' => ['name' => 'Nivel 5', 'level' => 'Inicial', 'grade' => 'initial_5', 'frameworks' => [], 'subjects' => ['nat'], 'students' => 9],
        '7cb' => ['name' => '7.° CB', 'level' => 'Secundaria', 'grade' => 'grade_7', 'frameworks' => [], 'subjects' => ['ast', 'mat'], 'students' => 12],
        '8cb' => ['name' => '8.° CB', 'level' => 'Secundaria', 'grade' => 'grade_8', 'frameworks' => ['IB MYP'], 'subjects' => ['iys'], 'students' => 11],
        '9cb' => ['name' => '9.° CB', 'level' => 'Secundaria', 'grade' => 'grade_9', 'frameworks' => [], 'subjects' => ['care'], 'students' => 10],
        '1ems' => ['name' => '1.° EMS', 'level' => 'Secundaria', 'grade' => 'upper_secondary_1', 'frameworks' => ['IGCSE'], 'subjects' => ['fis', 'his'], 'students' => 12],
        '3ems' => ['name' => '3.° EMS', 'level' => 'Secundaria', 'grade' => 'upper_secondary_3', 'frameworks' => [], 'subjects' => ['mat'], 'students' => 8],
    ];

    /**
     * Subject key => name and a short fictitious program excerpt (what
     * BuildProposalContext::subjectProgram() sends as «school_program_pdf»).
     * `ast` and `care` are the school's own subjects: no program.
     */
    public const SUBJECTS = [
        'mat' => ['name' => 'Matemática', 'program' => "Números racionales: fracciones y decimales; equivalencia, comparación y ubicación en la recta numérica.\nOperaciones con naturales y fracciones; cálculo mental y estimación.\nFunciones: lectura de gráficas y modelos de crecimiento (exponencial en Bachillerato).\nResolución de problemas en contextos cotidianos y comunicación del procedimiento."],
        'cn' => ['name' => 'Ciencias Naturales', 'program' => "Estados de la materia y sus cambios: evaporación, condensación, solidificación y fusión.\nEl ciclo del agua en la naturaleza.\nIndagación: formular preguntas, observar, registrar y comunicar resultados."],
        'len' => ['name' => 'Lengua', 'program' => "Conciencia fonológica y lectura inicial: sílabas directas con m, p, s (primer grado).\nLectura y escritura de textos expositivos: idea principal, paratextos, organización en párrafos.\nOralidad: exposición breve ante el grupo."],
        'nat' => ['name' => 'Conocimiento de la naturaleza', 'program' => "Los seres vivos del entorno cercano: pequeños animales del patio y sus hábitats.\nNecesidades de los seres vivos y cuidado del ambiente.\nExploración con los sentidos y registro con dibujos."],
        'ast' => ['name' => 'Taller de astronomía', 'program' => null],
        'iys' => ['name' => 'Individuos y Sociedades', 'program' => "Migraciones: causas, procesos y consecuencias.\nLas migraciones en la historia del Uruguay.\nInvestigación: selección y uso de fuentes, comunicación de hallazgos con distintos formatos."],
        'care' => ['name' => 'CARE', 'program' => null],
        'fis' => ['name' => 'Física', 'program' => "Movimiento: velocidad, aceleración, gráficas distancia-tiempo y velocidad-tiempo.\nFuerzas: leyes de Newton, rozamiento, fuerza resultante.\nEnergía: formas, transferencias, conservación, trabajo y potencia."],
        'his' => ['name' => 'Historia', 'program' => "La Revolución Francesa: causas, etapas y consecuencias.\nDel Antiguo Régimen a la ciudadanía: derechos y participación.\nTrabajo con fuentes primarias y secundarias."],
    ];

    /**
     * Name parts are matched one word at a time (StudentNameMatcher), so none
     * of them is an ordinary Spanish word («Luna», «Máximo», «Franco»…):
     * otherwise «Fases de la luna» would count as naming a student.
     */
    protected const FIRST_NAMES = [
        'Bautista', 'Benicio', 'Candela', 'Ciro', 'Dante', 'Elena', 'Fausto',
        'Ignacio', 'Itatí', 'Jazmín', 'Lisandro', 'Maite', 'Noelia', 'Octavio',
        'Paula', 'Ramiro', 'Tadeo', 'Úrsula', 'Valentino', 'Vicente', 'Zoe',
    ];

    protected const LAST_NAMES = [
        'Alonso', 'Arocena', 'Bermúdez', 'Cardozo', 'Dalmao', 'Echeverría',
        'Etchegaray', 'Fagúndez', 'Iturralde', 'Laborde', 'Mendaro', 'Ottonello',
        'Piñeyro', 'Saravia', 'Tabárez', 'Urioste', 'Vidart', 'Zubiría',
    ];

    public function __construct(
        protected SchoolYearCalendar $calendar,
        protected SchoolDataEraser $eraser,
    ) {}

    /** Wipes the evaluation school (when it built it) and builds it again. */
    public function build(): EvalSchool
    {
        return DB::transaction(function (): EvalSchool {
            $existing = School::query()->where('slug', self::SLUG)->first();

            if ($existing !== null) {
                if ($existing->name !== self::NAME) {
                    throw new RuntimeException('A school with slug "'.self::SLUG.'" exists but is not the evaluation school. Nothing was deleted.');
                }

                $this->eraser->erase($existing);
            }

            return $this->create();
        });
    }

    /** The evaluation school as it is, or null when it was never built (or is not ours). */
    public function existing(): ?EvalSchool
    {
        $school = School::query()->where('slug', self::SLUG)->where('name', self::NAME)->first();

        return $school === null ? null : Tenancy::forSchool($school, fn () => $this->load($school));
    }

    protected function create(): EvalSchool
    {
        $school = School::query()->create([
            'name' => self::NAME,
            'slug' => self::SLUG,
            'levels_offered' => ['Inicial', 'Primaria', 'Secundaria'],
            'instruction_languages' => ['Español', 'Inglés'],
            'anep_authorization_type' => 'habilitado',
            'anep_primary_body' => AnepPrimaryBody::Dgeip,
            'anep_secondary_body' => AnepSecondaryBody::NotApplicable,
        ]);

        CurricularFramework::query()->where('planner_family', 'anep')->get()
            ->each(fn (CurricularFramework $anep) => $school->curricularFrameworks()
                ->syncWithoutDetaching([$anep->id => ['active' => true, 'mandatory' => true]]));
        foreach (['IB MYP', 'IGCSE'] as $name) {
            $school->curricularFrameworks()->syncWithoutDetaching([
                CurricularFramework::query()->where('name', $name)->firstOrFail()->id => ['active' => true],
            ]);
        }

        return Tenancy::forSchool($school, function () use ($school): EvalSchool {
            $teacher = $this->user($school, Role::Teacher, 'Docente (evaluación)', 'docente');
            $psychopedagogue = $this->user($school, Role::Psychopedagogue, 'Psicopedagogía (evaluación)', 'psicopedagogia');
            $year = $this->calendar->current($school->id)->year;

            $subjects = [];
            foreach (self::SUBJECTS as $key => $definition) {
                $subject = Subject::query()->create(['name' => $definition['name']]);
                if ($definition['program'] !== null) {
                    $subject->forceFill(['syllabus_text' => $definition['program'], 'syllabus_text_extracted_at' => now()])->save();
                }
                $subjects[$key] = $subject;
            }

            $names = $this->nameSequence();

            foreach (self::GROUPS as $key => $definition) {
                $grade = SchoolGrade::query()->where('key', $definition['grade'])->firstOrFail();
                $group = Group::query()->create([
                    'name' => $definition['name'],
                    'level' => $definition['level'],
                    'education_level_id' => $grade->education_level_id,
                    'school_grade_id' => $grade->id,
                    'school_year' => $year,
                ]);

                $levelKey = EducationLevel::query()->whereKey($grade->education_level_id)->value('key');
                $anep = $levelKey === 'upper_secondary' ? 'ANEP Bachillerato' : 'ANEP EBI';
                $group->curricularFrameworks()->attach(
                    CurricularFramework::query()->whereIn('name', [$anep, ...$definition['frameworks']])->pluck('id')
                );

                foreach (range(1, $definition['students']) as $i) {
                    $student = Student::query()->create([
                        'full_name' => $names->current(),
                        'birth_date' => sprintf('%d-%02d-%02d', $year - 10, ($i % 12) + 1, ($i % 27) + 1),
                        'enrollment_year' => $year,
                        'has_therapeutic_companion' => false,
                    ]);
                    $names->next();
                    $student->groups()->attach($group, ['school_year' => $year]);
                }

                foreach ($definition['subjects'] as $subjectKey) {
                    $group->teachers()->attach($teacher, ['subject_id' => $subjects[$subjectKey]->id]);
                }
            }

            $groups = Group::query()->where('school_year', $year)->get()->keyBy('name');
            $group = fn (string $key): Group => $groups[self::GROUPS[$key]['name']];

            $this->seedCases($group, $subjects, $teacher, $psychopedagogue, $year);

            return $this->load($school);
        });
    }

    /**
     * What each case needs beyond groups and subjects: the unit of C02/C13,
     * accommodations in force (C02, C03, C05, C09, C12) and a therapeutic
     * companion as the app models it today (C06).
     *
     * @param  callable(string): Group  $group
     * @param  array<string, Subject>  $subjects
     */
    protected function seedCases(callable $group, array $subjects, User $teacher, User $psychopedagogue, int $year): void
    {
        $plan = AnnualPlan::query()->create([
            'group_id' => $group('5b')->id,
            'subject_id' => $subjects['mat']->id,
            'curricular_framework_id' => CurricularFramework::query()->where('name', 'ANEP EBI')->value('id'),
            'teacher_id' => $teacher->id,
            'description' => 'Programa anual de Matemática de 5.° (ficticio).',
            'language' => 'Español',
            'year' => $year,
        ]);
        $unit = Unit::query()->create([
            'annual_plan_id' => $plan->id,
            'name' => 'Unidad 4 · Fracciones',
            'position' => 4,
            'start_date' => SchoolTime::today()->subWeeks(2)->toDateString(),
            'end_date' => SchoolTime::today()->addWeeks(4)->toDateString(),
        ]);
        foreach (['Comparar fracciones de distinto denominador', 'Ubicar fracciones en la recta numérica'] as $position => $description) {
            $unit->objectives()->create(['description' => $description, 'position' => $position + 1]);
        }

        $this->accommodation($group('5a'), 0, 'Apoyo visual y vocabulario previo', AccommodationCategory::Access, 'Lenguaje', $psychopedagogue);
        $this->accommodation($group('5b'), 0, 'Objetivos priorizados en Matemática', AccommodationCategory::Content, 'Matemática', $psychopedagogue);
        $this->accommodation($group('5b'), 1, 'Enriquecimiento curricular', AccommodationCategory::Content, 'Matemática', $psychopedagogue);
        $this->accommodation($group('1a'), 0, 'Espacio tranquilo, con pocos estímulos', AccommodationCategory::Access, 'Atención', $psychopedagogue);
        $this->accommodation($group('1a'), 1, 'Movimiento y material concreto', AccommodationCategory::Access, 'Atención', $psychopedagogue);
        $this->accommodation($group('1ems'), 0, 'Tiempo extra en evaluaciones', AccommodationCategory::Access, 'Atención', $psychopedagogue);

        $accompanied = $this->student($group('i5'), 0);
        TherapeuticCompanion::query()->create([
            'student_id' => $accompanied->id,
            'name' => 'Acompañante (ficticio)',
            'weekly_hours' => 10,
            'days' => ['monday', 'wednesday', 'friday'],
            'role' => 'Acompañamiento en el aula',
            'created_by_id' => $psychopedagogue->id,
        ]);
        TherapeuticCompanion::syncStudentFlag($accompanied);
    }

    /** An accommodation in force for the n-th student of the group, confirmed by psychopedagogy. */
    protected function accommodation(Group $group, int $nth, string $type, AccommodationCategory $category, string $focusArea, User $psychopedagogue): void
    {
        $student = $this->student($group, $nth);

        $barrier = Barrier::query()->create([
            'student_id' => $student->id,
            'description' => 'Barrera ficticia para la evaluación de la IA.',
            'coping_strategy' => $type.'.',
            'active' => true,
            'created_by_id' => $psychopedagogue->id,
        ]);

        $accommodation = Accommodation::query()->create([
            'student_id' => $student->id,
            'type' => $type,
            'category' => $category->value,
            'starts_on' => SchoolTime::today()->startOfYear()->toDateString(),
            'active' => true,
            'description' => $type.' (ajuste ficticio).',
            'focus_area' => $focusArea,
            'requires_external_approval' => false,
            'created_by_id' => $psychopedagogue->id,
        ]);

        $barrier->accommodations()->attach($accommodation, ['proposed_by_id' => $psychopedagogue->id, 'validated' => true, 'validated_by_id' => $psychopedagogue->id]);
    }

    protected function student(Group $group, int $nth): Student
    {
        return $group->students()->orderBy('students.id')->skip($nth)->firstOrFail();
    }

    protected function user(School $school, Role $role, string $name, string $mailbox): User
    {
        $user = User::query()->create([
            'school_id' => $school->id,
            'name' => $name,
            'email' => $mailbox.'@'.self::SLUG.'.invalid',
            'password' => Hash::make(Str::password(32)),
        ]);
        $user->assignRole($role->value);

        return $user;
    }

    protected function load(School $school): EvalSchool
    {
        $year = $this->calendar->current($school->id)->year;
        $byName = Group::query()->where('school_year', $year)->get()->keyBy('name');
        $subjectsByName = Subject::query()->get()->keyBy('name');

        $groups = [];
        $subjects = [];
        foreach (self::GROUPS as $key => $definition) {
            $groups[$key] = $byName[$definition['name']];
            foreach ($definition['subjects'] as $subjectKey) {
                $subjects["{$key}.{$subjectKey}"] = $subjectsByName[self::SUBJECTS[$subjectKey]['name']];
            }
        }

        $teacher = User::query()->where('school_id', $school->id)->where('email', 'docente@'.self::SLUG.'.invalid')->firstOrFail();
        $unit = Unit::query()->whereHas('annualPlan', fn ($query) => $query->where('group_id', $groups['5b']->id))
            ->where('name', 'Unidad 4 · Fracciones')->firstOrFail();

        return new EvalSchool($school, $teacher, $groups, $subjects, ['u4' => $unit]);
    }

    /**
     * Distinct made-up names in a fixed order: the same build always yields
     * the same students.
     *
     * @return \Generator<int, string>
     */
    protected function nameSequence(): \Generator
    {
        $lastCount = count(self::LAST_NAMES);

        foreach (range(0, count(self::FIRST_NAMES) * $lastCount - 1) as $n) {
            $first = self::FIRST_NAMES[$n % count(self::FIRST_NAMES)];
            $last = self::LAST_NAMES[($n * 5 + intdiv($n, count(self::FIRST_NAMES))) % $lastCount];

            yield "{$first} {$last}";
        }
    }
}
