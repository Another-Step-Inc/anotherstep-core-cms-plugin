<?php
namespace AnotherStep\Core;

class Capabilities
{
    /** Register Portal stage capabilities and retire the WordPress dev-task gate. */
    public static function add_approval_capabilities(): void {
        $legacy_dev_caps = [
            'edit_dev_task', 'read_dev_task', 'delete_dev_task',
            'edit_dev_tasks', 'edit_others_dev_tasks', 'publish_dev_tasks',
            'read_private_dev_tasks', 'delete_dev_tasks'
        ];

        $approvers = [
            'dev_approver_1' => [ 'Dev Approver (Level 1 - Lead Review)', 'approve_dev_stage_1' ],
            'dev_approver_2' => [ 'Dev Approver (Level 2 - QA & Functional)', 'approve_dev_stage_2' ],
            'dev_approver_3' => [ 'Dev Approver (Level 3 - Security & Compliance)', 'approve_dev_stage_3' ],
            'dev_approver_4' => [ 'Dev Approver (Level 4 - Final Sign-off)', 'approve_dev_stage_4' ],
        ];
        foreach ( $approvers as $role_key => [ $name, $stage_capability ] ) {
            if ( ! get_role( $role_key ) ) {
                $role_caps = [
                    'read' => true,
                    $stage_capability => true,
                ];
                add_role( $role_key, $name, $role_caps );
            }
            $role = get_role( $role_key );
            if ( $role ) {
                foreach ( $legacy_dev_caps as $capability ) {
                    $role->remove_cap( $capability );
                }
                $role->remove_cap( 'approve_dev_tasks' );
                $role->add_cap( $stage_capability );
            }
        }

        $sys_dev = get_role( 'systems_developer' );
        if ( $sys_dev ) {
            foreach ( $legacy_dev_caps as $capability ) {
                $sys_dev->remove_cap( $capability );
            }
            $sys_dev->remove_cap( 'approve_dev_tasks' );
        }

        $roles = [ 'editor', 'supervisor', 'administration_management', 'executive_director' ];
        foreach ( $roles as $role_name ) {
            $role = get_role( $role_name );
            if ($role && ! $role->has_cap( 'approve_content_merge' )) {
                $role->add_cap( 'approve_content_merge' );
            }
        }
    }
}