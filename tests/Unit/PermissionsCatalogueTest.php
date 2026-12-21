<?php

namespace Tests\Unit;

use App\Services\Permissions;
use Tests\TestCase;

/**
 * The permission catalogue on its own (App\Services\Permissions): which
 * route belongs to which permission, what each role starts with, and which
 * permissions can never be given — nothing saved, no request.
 */
class PermissionsCatalogueTest extends TestCase
{
    public function test_an_exact_route_name_finds_its_permission(): void
    {
        $this->assertSame('leave.approve', Permissions::forRoute('leave.requests'));
        $this->assertSame('children.view', Permissions::forRoute('children.index'));
        $this->assertSame('chores.manage', Permissions::forRoute('chores.store'));
        $this->assertSame('chores.do', Permissions::forRoute('chores.toggle'));
    }

    public function test_a_group_covers_its_routes(): void
    {
        $this->assertSame('messages.send', Permissions::forRoute('messages.reply'));
        $this->assertSame('kitchen.use', Permissions::forRoute('kitchen.fridge.store'));
        $this->assertSame('payroll.run', Permissions::forRoute('payroll.send'));
    }

    public function test_an_exact_name_wins_over_a_group(): void
    {
        // attendance.* is the register; the room schedule inside it is the scheduler's.
        $this->assertSame('schedule.build', Permissions::forRoute('attendance.schedule.classroom'));
        $this->assertSame('attendance.take', Permissions::forRoute('attendance.schedule.update'));
        // The Family app invite code sits under children.people.* but is the invites permission.
        $this->assertSame('parent-app.invite', Permissions::forRoute('children.people.invite-code'));
    }

    public function test_a_longer_group_wins_over_a_shorter_one(): void
    {
        // teachers.rules.* (schedule) beats teachers.* (staff editing).
        $this->assertSame('schedule.build', Permissions::forRoute('teachers.rules.store'));
        $this->assertSame('staff.edit', Permissions::forRoute('teachers.update'));
    }

    public function test_routes_no_permission_names_are_left_alone(): void
    {
        foreach (['dashboard', 'profile.edit', 'clock.punch', 'leave.store', 'staff-schedule.mine', 'dss.index', 'notifications.index', '', null] as $name) {
            $this->assertNull(Permissions::forRoute($name), (string) $name);
        }
    }

    public function test_built_in_defaults_are_todays_roles(): void
    {
        $this->assertSame(
            ['children.view', 'children.edit', 'attendance.take', 'checkin.use', 'messages.send', 'schedule.view', 'kitchen.use', 'chores.do', 'calendar.view', 'reports.view'],
            Permissions::builtInDefaults('teacher'),
        );
        $this->assertSame(['checkin.use', 'messages.send', 'schedule.view', 'chores.do'], Permissions::builtInDefaults('chores'));
        $this->assertSame(['messages.send', 'kitchen.use'], Permissions::builtInDefaults('kitchen'));
        $this->assertSame([], Permissions::builtInDefaults('director'));
    }

    public function test_owner_only_permissions_are_marked_and_unknown_ones_are_not_grantable(): void
    {
        foreach (['staff.edit', 'payroll.run', 'settings.manage'] as $p) {
            $this->assertFalse(Permissions::grantable($p), $p);
        }
        $this->assertTrue(Permissions::grantable('leave.approve'));
        $this->assertFalse(Permissions::grantable('made.up'));
        $this->assertFalse(Permissions::exists('made.up'));
        $this->assertSame('made.up', Permissions::label('made.up'));
        $this->assertSame('Approve leave', Permissions::label('leave.approve'));
    }

    public function test_every_entry_is_well_formed(): void
    {
        foreach (Permissions::CATALOGUE as $key => $entry) {
            $this->assertCount(6, $entry, $key);
            $this->assertArrayHasKey($entry[0], Permissions::AREAS, $key);
            $this->assertNotSame('', $entry[1], $key);
            $this->assertNotEmpty($entry[3], $key);
            $this->assertEmpty(array_diff($entry[4], Permissions::ROLES), $key);
            $this->assertIsBool($entry[5], $key);
        }
    }
}
