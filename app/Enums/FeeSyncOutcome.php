<?php

namespace App\Enums;

/**
 * What happened when a student change tried to bring the student's fee charges up to date.
 */
enum FeeSyncOutcome: string
{
    case Synced = 'synced';
    case NotSetUp = 'not_set_up';
    case Failed = 'failed';
}
