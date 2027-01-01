<?php

namespace App\Enums;

/**
 * Admission documents the office collects, tracked on the student record so pending ones can be followed up.
 */
enum AdmissionDocument: string
{
    case BirthCertificate = 'birth_certificate';
    case TransferCertificate = 'transfer_certificate';
    case PreviousReportCard = 'previous_report_card';
    case CasteCertificate = 'caste_certificate';

    /**
     * Get the human-readable label for this document.
     */
    public function label(): string
    {
        return match ($this) {
            self::BirthCertificate => __('Birth certificate'),
            self::TransferCertificate => __('Transfer certificate (TC)'),
            self::PreviousReportCard => __('Report card of the last class'),
            self::CasteCertificate => __('Caste certificate'),
        };
    }

    /**
     * Determine whether holding this document reveals sensitive data (the social category), so its name must stay out of the audit log.
     */
    public function revealsSensitiveData(): bool
    {
        return match ($this) {
            self::CasteCertificate => true,
            self::BirthCertificate, self::TransferCertificate, self::PreviousReportCard => false,
        };
    }

    /**
     * Explain why the document is expected for a student.
     */
    public function reason(): string
    {
        return match ($this) {
            self::BirthCertificate => __('Proof of the date of birth in the admission register.'),
            self::TransferCertificate, self::PreviousReportCard => __('The student came from another school.'),
            self::CasteCertificate => __('The student is recorded as SC, ST or OBC.'),
        };
    }
}
