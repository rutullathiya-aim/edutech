<?php

namespace App\Enums;

use App\Models\AcademicYear;
use App\Models\Holiday;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

enum AcademicsTab: string
{
    case AcademicYears = 'academic-years';
    case Classes = 'classes';
    case Sections = 'sections';
    case Subjects = 'subjects';
    case Holidays = 'holidays';
    case Settings = 'settings';

    /**
     * Gate ability granted when the user may open at least one academics tab.
     */
    public const string ABILITY = 'academics.view';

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
        $authorizedChecks = [];

        return array_values(array_filter(
            self::cases(),
            static function (self $tab) use ($user, &$authorizedChecks): bool {
                $cacheKey = $tab->authorizationAbility().':'.$tab->authorizationModel();

                return $authorizedChecks[$cacheKey] ??= $tab->isVisibleTo($user);
            },
        ));
    }

    /**
     * Determine whether the user may open at least one tab, stopping at the first permitted tab.
     */
    public static function anyVisibleTo(User $user): bool
    {
        $checkedKeys = [];

        foreach (self::cases() as $tab) {
            $cacheKey = $tab->authorizationAbility().':'.$tab->authorizationModel();

            if (array_key_exists($cacheKey, $checkedKeys)) {
                continue;
            }

            if ($tab->isVisibleTo($user)) {
                return true;
            }

            $checkedKeys[$cacheKey] = false;
        }

        return false;
    }

    /**
     * Determine whether the user may open this tab, using the same policy ability that guards the tab's component.
     */
    public function isVisibleTo(User $user): bool
    {
        return $user->can($this->authorizationAbility(), $this->authorizationModel());
    }

    /**
     * Get the policy ability checked to authorize access to this tab.
     */
    public function authorizationAbility(): string
    {
        return match ($this) {
            self::Settings => 'manageSettings',
            default => 'viewAny',
        };
    }

    /**
     * Get the model whose policy guards this tab.
     *
     * @return class-string<Model>
     */
    public function authorizationModel(): string
    {
        return match ($this) {
            self::AcademicYears => AcademicYear::class,
            self::Classes => SchoolClass::class,
            self::Sections => Section::class,
            self::Subjects => Subject::class,
            self::Holidays => Holiday::class,
            self::Settings => School::class,
        };
    }

    /**
     * Get the user-facing navigation label for this academics tab.
     */
    public function label(): string
    {
        return match ($this) {
            self::AcademicYears => __('Academic years'),
            self::Classes => __('Classes'),
            self::Sections => __('Sections'),
            self::Subjects => __('Subjects'),
            self::Holidays => __('Holidays'),
            self::Settings => __('Settings'),
        };
    }

    /**
     * Get the Heroicon name for this academics tab.
     */
    public function icon(): string
    {
        return match ($this) {
            self::AcademicYears => 'calendar-days',
            self::Classes => 'academic-cap',
            self::Sections => 'squares-2x2',
            self::Subjects => 'book-open',
            self::Holidays => 'calendar',
            self::Settings => 'cog-6-tooth',
        };
    }
}
