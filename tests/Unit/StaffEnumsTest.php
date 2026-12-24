<?php

use App\Enums\MembershipStatus;
use App\Enums\SchoolRole;
use App\Enums\StaffStatusFilter;
use App\Enums\StaffTab;

test('SchoolRole encodes staff classification, hierarchy ranks, management rights, and badge colors', function () {
    expect(SchoolRole::staffCases())->toBe([
        SchoolRole::Owner,
        SchoolRole::Admin,
        SchoolRole::Accountant,
        SchoolRole::Teacher,
    ])->and(SchoolRole::staffValues())->toBe(['Owner', 'Admin', 'Accountant', 'Teacher'])
        ->and(SchoolRole::Owner->isStaff())->toBeTrue()
        ->and(SchoolRole::Teacher->isStaff())->toBeTrue()
        ->and(SchoolRole::Parent->isStaff())->toBeFalse()
        ->and(SchoolRole::Student->isStaff())->toBeFalse()
        ->and(SchoolRole::Owner->rank())->toBeGreaterThan(SchoolRole::Admin->rank())
        ->and(SchoolRole::Admin->rank())->toBeGreaterThan(SchoolRole::Accountant->rank())
        ->and(SchoolRole::Accountant->rank())->toBeGreaterThan(SchoolRole::Teacher->rank())
        ->and(SchoolRole::Teacher->rank())->toBeGreaterThan(SchoolRole::Parent->rank())
        ->and(SchoolRole::assignableBy(SchoolRole::Owner))->toBe([
            SchoolRole::Admin,
            SchoolRole::Accountant,
            SchoolRole::Teacher,
        ])->and(SchoolRole::assignableBy(SchoolRole::Admin))->toBe([
            SchoolRole::Accountant,
            SchoolRole::Teacher,
        ])->and(SchoolRole::assignableBy(SchoolRole::Teacher))->toBe([])
        ->and(SchoolRole::Owner->canManage(SchoolRole::Admin))->toBeTrue()
        ->and(SchoolRole::Admin->canManage(SchoolRole::Owner))->toBeFalse()
        ->and(SchoolRole::Admin->canManage(SchoolRole::Admin))->toBeFalse()
        ->and(SchoolRole::Owner->badgeColor())->toBe('purple')
        ->and(SchoolRole::Admin->badgeColor())->toBe('blue')
        ->and(SchoolRole::Accountant->badgeColor())->toBe('teal')
        ->and(SchoolRole::Teacher->badgeColor())->toBe('orange')
        ->and(SchoolRole::Parent->badgeColor())->toBe('zinc')
        ->and(SchoolRole::Student->badgeColor())->toBe('zinc');
});

test('StaffTab exposes only built tabs and falls back to Overview for unbuilt or invalid values', function () {
    expect(StaffTab::default())->toBe(StaffTab::Overview)
        ->and(StaffTab::available())->toBe([StaffTab::Overview])
        ->and(StaffTab::resolve('  OVERVIEW  '))->toBe(StaffTab::Overview)
        ->and(StaffTab::resolve(StaffTab::Documents))->toBe(StaffTab::Overview)
        ->and(StaffTab::resolve('role-access'))->toBe(StaffTab::Overview)
        ->and(StaffTab::resolve('unknown'))->toBe(StaffTab::Overview)
        ->and(StaffTab::resolve(null))->toBe(StaffTab::Overview)
        ->and(StaffTab::resolve(['invalid']))->toBe(StaffTab::Overview);
});

test('StaffStatusFilter maps cleanly to MembershipStatus and pending state', function () {
    expect(StaffStatusFilter::Active->toMembershipStatus())->toBe(MembershipStatus::Active)
        ->and(StaffStatusFilter::Disabled->toMembershipStatus())->toBe(MembershipStatus::Disabled)
        ->and(StaffStatusFilter::Pending->toMembershipStatus())->toBeNull()
        ->and(StaffStatusFilter::Expired->toMembershipStatus())->toBeNull();
});
