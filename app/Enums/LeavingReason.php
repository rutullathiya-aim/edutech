<?php

namespace App\Enums;

/**
 * Why a student left the school, as recorded in the admission-withdrawal register and on the transfer certificate.
 */
enum LeavingReason: string
{
    case Transfer = 'transfer';
    case Relocation = 'relocation';
    case CompletedSchooling = 'completed_schooling';
    case Financial = 'financial';
    case Medical = 'medical';
    case LongAbsence = 'long_absence';
    case Disciplinary = 'disciplinary';
    case Deceased = 'deceased';
    case AdmissionWithdrawn = 'admission_withdrawn';
    case Other = 'other';

    /**
     * Get the human-readable label for this leaving reason.
     */
    public function label(): string
    {
        return match ($this) {
            self::Transfer => __('Transfer to another school'),
            self::Relocation => __('Family relocated'),
            self::CompletedSchooling => __('Completed schooling (passed out)'),
            self::Financial => __('Financial reasons'),
            self::Medical => __('Medical reasons'),
            self::LongAbsence => __('Struck off for long absence'),
            self::Disciplinary => __('Disciplinary action'),
            self::Deceased => __('Deceased'),
            self::AdmissionWithdrawn => __('Admission withdrawn before joining'),
            self::Other => __('Other'),
        };
    }

    /**
     * Get the reasons staff may pick when marking a student as left (withdrawal has its own action).
     *
     * @return list<self>
     */
    public static function leavingCases(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $reason): bool => $reason !== self::AdmissionWithdrawn,
        ));
    }

    /**
     * Determine whether this reason needs a written remark.
     */
    public function requiresRemarks(): bool
    {
        return in_array($this, [self::Disciplinary, self::Other], true);
    }
}
