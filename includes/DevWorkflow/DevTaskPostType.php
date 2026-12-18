<?php
namespace AnotherStep\DevWorkflow;

class DevTaskPostType
{
    public function init(): void
    {
        add_action( 'init', [ $this, 'register_legacy_archive' ] );
    }

    public function register_legacy_archive(): void
    {
        register_post_type(
            'dev_task',
            [
                'labels'          => [
                    'name'          => 'Archived Dev Change Requests',
                    'singular_name' => 'Archived Dev Change Request',
                ],
                'public'          => false,
                'show_ui'         => false,
                'show_in_menu'    => false,
                'show_in_rest'    => false,
                'capability_type' => [ 'dev_task', 'dev_tasks' ],
                'map_meta_cap'    => true,
                'supports'        => [ 'title', 'editor', 'author', 'revisions' ],
            ]
        );
    }
}
