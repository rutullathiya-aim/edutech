<?php

namespace App\Enums;

use App\Models\Exam;
use App\Models\GradeScale;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabs on the Exams page, each shown only to users whose permissions cover it.
 */
enum ExamsTab: string
{
    case Exams = 'exams';
    case MarksEntry = 'marks-entry';
    case GradeScales = 'grade-scales';

    /**
     * Get the default tab shown when no valid tab is specified.
     */
    public static function default(): self
    {
        return self::Exams;
    }

    /**
     * Resolve a tab key from client input, falling back to the default tab for anything invalid.
     */
    public static function resolve(mixed $tab): self
    {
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
        return array_values(array_filter(
            self::cases(),
            static fn (self $tab): bool => $tab->isVisibleTo($user),
        ));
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
            self::Exams => 'viewSetup',
            self::MarksEntry => 'enterAnyMarks',
            self::GradeScales => 'viewAny',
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
            self::Exams, self::MarksEntry => Exam::class,
            self::GradeScales => GradeScale::class,
        };
    }

    /**
     * Get the user-facing navigation label for this tab.
     */
    public function label(): string
    {
        return match ($this) {
            self::Exams => __('Exams'),
            self::MarksEntry => __('My marks entry'),
            self::GradeScales => __('Grade scales'),
        };
    }

    /**
     * Get the Heroicon name for this tab.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Exams => 'document-text',
            self::MarksEntry => 'pencil-square',
            self::GradeScales => 'chart-bar',
        };
    }
}
