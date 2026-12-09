<?php

namespace App\Enums;

use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

enum AcademicSetupTab: string
{
    case AcademicYears = 'academic-years';
    case Classes = 'classes';
    case Sections = 'sections';
    case Subjects = 'subjects';
    case Curriculum = 'curriculum';
    case Holidays = 'holidays';
    case Policies = 'policies';
    case Settings = 'settings';

    /**
     * Gate ability granted when the user may open at least one academic setup tab.
     */
    public const string ABILITY = 'academic_setup.view';

    /**
     * Get the default tab shown when no valid tab is specified.
     */
    public static function default(): self
    {
        return self::AcademicYears;
    }

    /**
     * Resolve a valid tab key, preserving enum instances and falling back to the default tab otherwise.
     */
    public static function resolve(mixed $tab): self
    {
        if ($tab instanceof self) {
            return $tab;
        }

        if (! is_string($tab)) {
            return self::default();
        }

        return self::tryFrom(strtolower(trim($tab))) ?? self::default();
    }

    /**
     * Get the tabs the user may open, in navigation order.
     *
     * @return list<self>
     */
    public static function visibleTo(User $user): array
    {
        $authorizedModels = [];

        return array_values(array_filter(
            self::cases(),
            static function (self $tab) use ($user, &$authorizedModels): bool {
                $model = $tab->authorizationModel();

                return $authorizedModels[$model] ??= $tab->isVisibleTo($user);
            },
        ));
    }

    /**
     * Determine whether the user may open at least one tab, stopping at the first permitted tab.
     */
    public static function anyVisibleTo(User $user): bool
    {
        $checkedModels = [];

        foreach (self::cases() as $tab) {
            $model = $tab->authorizationModel();

            if (array_key_exists($model, $checkedModels)) {
                continue;
            }

            if ($tab->isVisibleTo($user)) {
                return true;
            }

            $checkedModels[$model] = false;
        }

        return false;
    }

    /**
     * Determine whether the user may open this tab, using the same `viewAny` policy that guards the tab's component.
     */
    public function isVisibleTo(User $user): bool
    {
        return $user->can('viewAny', $this->authorizationModel());
    }

    /**
     * Get the model whose `viewAny` policy guards this tab.
     *
     * Policies and Settings are placeholders that reuse the academic year permission until they get their own components.
     *
     * @return class-string<Model>
     */
    public function authorizationModel(): string
    {
        return match ($this) {
            self::AcademicYears, self::Policies, self::Settings => AcademicYear::class,
            self::Classes => SchoolClass::class,
            self::Sections => Section::class,
            self::Subjects, self::Curriculum => Subject::class,
            self::Holidays => Holiday::class,
        };
    }

    /**
     * Get the user-facing navigation label for this setup tab.
     */
    public function label(): string
    {
        return match ($this) {
            self::AcademicYears => __('Academic years'),
            self::Classes => __('Classes'),
            self::Sections => __('Sections'),
            self::Subjects => __('Subjects'),
            self::Curriculum => __('Class curriculum'),
            self::Holidays => __('Holidays'),
            self::Policies => __('Policies'),
            self::Settings => __('Settings'),
        };
    }

    /**
     * Get the Heroicon name for this setup tab.
     */
    public function icon(): string
    {
        return match ($this) {
            self::AcademicYears => 'calendar-days',
            self::Classes => 'academic-cap',
            self::Sections => 'squares-2x2',
            self::Subjects => 'book-open',
            self::Curriculum => 'academic-cap',
            self::Holidays => 'calendar',
            self::Policies => 'clipboard-document-check',
            self::Settings => 'cog',
        };
    }
}
