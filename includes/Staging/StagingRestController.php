<?php
namespace AnotherStep\Staging;

class StagingRestController {
    private $merge_handler;

    public function __construct( MergeHandler $merge_handler ) {
        $this->merge_handler = $merge_handler;
    }

    public function init(): void {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes(): void {
        register_rest_route(
            'anotherstep/v1',
            '/staging/pending',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'list_pending' ],
                'permission_callback' => [ $this, 'can_approve' ],
            ]
        );

        register_rest_route(
            'anotherstep/v1',
            '/staging/(?P<post_id>\d+)/submit',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'submit' ],
                'permission_callback' => [ $this, 'can_edit_post' ],
                'args'                => [
                    'title'   => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
                    'content' => [ 'type' => 'string', 'sanitize_callback' => 'wp_kses_post' ],
                ],
            ]
        );

        register_rest_route(
            'anotherstep/v1',
            '/staging/(?P<post_id>\d+)/decision',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'decide' ],
                'permission_callback' => [ $this, 'can_approve' ],
                'args'                => [
                    'decision' => [
                        'required'          => true,
                        'type'              => 'string',
                        'enum'              => [ 'approve', 'reject', 'request_changes' ],
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    'note'     => [ 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field' ],
                ],
            ]
        );
    }

    public function can_approve(): bool {
        return current_user_can( 'approve_content_merge' );
    }

    public function can_edit_post( \WP_REST_Request $request ): bool {
        return current_user_can( 'edit_post', (int) $request['post_id'] );
    }

    public function list_pending(): array {
        $posts = get_posts(
            [
                'post_type'      => [ 'post', 'page', 'services', 'values', 'promos' ],
                'post_status'    => 'any',
                'posts_per_page' => 100,
                'orderby'        => 'modified',
                'order'          => 'DESC',
                'meta_query'     => [
                    [
                        'key'     => '_as_pending_approval_data',
                        'compare' => 'EXISTS',
                    ],
                ],
            ]
        );

        $submissions = [];
        foreach ( $posts as $post ) {
            $staged_data = get_post_meta( $post->ID, '_as_pending_approval_data', true );
            if ( ! is_array( $staged_data ) || ( $staged_data['approval_status'] ?? 'pending' ) !== 'pending' ) {
                continue;
            }

            $author_id = (int) ( $staged_data['submitted_by'] ?? $post->post_author );
            $author    = get_userdata( $author_id );

            $submissions[] = [
                'id'              => (int) $post->ID,
                'status'          => 'pending',
                'title'           => $staged_data['post_title'] ?? '',
                'author'          => [
                    'id'   => $author_id,
                    'name' => $author ? $author->display_name : '',
                ],
                'submitted_at'    => $staged_data['submitted_at'] ?? '',
                'diff'            => [
                    'previous' => [
                        'title'   => $post->post_title,
                        'content' => $post->post_content,
                    ],
                    'submitted' => [
                        'title'   => $staged_data['post_title'] ?? '',
                        'content' => $staged_data['post_content'] ?? '',
                    ],
                ],
            ];
        }

        return $submissions;
    }

    public function submit( \WP_REST_Request $request ) {
        $post_id     = (int) $request['post_id'];
        $post        = get_post( $post_id );
        $staged_data = get_post_meta( $post_id, '_as_pending_approval_data', true );

        if ( ! $post ) {
            return new \WP_Error( 'as_post_not_found', 'The content item was not found.', [ 'status' => 404 ] );
        }
        if ( 'trash' === $post->post_status ) {
            return new \WP_Error( 'as_post_trashed', 'Trashed content cannot be submitted for approval.', [ 'status' => 400 ] );
        }

        $staged_data = is_array( $staged_data ) ? $staged_data : [];
        if ( ! isset( $staged_data['previous_post_status'] ) ) {
            $staged_data['previous_post_status'] = $post->post_status;
        }
        if ( $request->has_param( 'title' ) ) {
            $staged_data['post_title'] = $request->get_param( 'title' );
        } elseif ( ! isset( $staged_data['post_title'] ) ) {
            $staged_data['post_title'] = $post->post_title;
        }

        if ( $request->has_param( 'content' ) ) {
            $staged_data['post_content'] = $request->get_param( 'content' );
        } elseif ( ! isset( $staged_data['post_content'] ) ) {
            $staged_data['post_content'] = $post->post_content;
        }

        $staged_data['submitted_by']     = get_current_user_id();
        $staged_data['submitted_at']     = current_time( 'mysql' );
        $staged_data['approval_status']  = 'pending';
        $staged_data['revision_cnt']     = (int) ( $staged_data['revision_cnt'] ?? 0 ) + 1;
        unset( $staged_data['review_feedback'] );

        if ( 'publish' !== $post->post_status && 'pending' !== $post->post_status ) {
            $updated = wp_update_post( [ 'ID' => $post_id, 'post_status' => 'pending' ], true );
            if ( is_wp_error( $updated ) ) {
                return $updated;
            }
        }

        update_post_meta( $post_id, '_as_pending_approval_data', wp_slash( $staged_data ) );

        return rest_ensure_response(
            [
                'id'     => $post_id,
                'status' => 'pending',
            ]
        );
    }

    public function decide( \WP_REST_Request $request ) {
        $post_id    = (int) $request['post_id'];
        $staged_data = get_post_meta( $post_id, '_as_pending_approval_data', true );

        if ( ! is_array( $staged_data ) || ( $staged_data['approval_status'] ?? 'pending' ) !== 'pending' ) {
            return new \WP_Error( 'as_no_pending_submission', 'No staged submission is awaiting approval.', [ 'status' => 404 ] );
        }

        $decision = $request->get_param( 'decision' );
        $note     = sanitize_textarea_field( (string) ( $request->get_param( 'note' ) ?? '' ) );

        if ( 'request_changes' === $decision && '' === trim( $note ) ) {
            return new \WP_Error( 'as_feedback_required', 'Add a note explaining the requested changes.', [ 'status' => 400 ] );
        }

        if ( 'approve' === $decision ) {
            $result = $this->merge_handler->approve_post( $post_id );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
        } elseif ( 'reject' === $decision ) {
            $post = get_post( $post_id );
            $previous_status = $staged_data['previous_post_status'] ?? '';
            if ( $post && 'pending' === $post->post_status && in_array( $previous_status, [ 'draft', 'private', 'future' ], true ) ) {
                $updated = wp_update_post( [ 'ID' => $post_id, 'post_status' => $previous_status ], true );
                if ( is_wp_error( $updated ) ) {
                    return $updated;
                }
            }

            update_post_meta(
                $post_id,
                '_as_last_staging_decision',
                [
                    'decision' => 'rejected',
                    'note'     => $note,
                    'by'       => get_current_user_id(),
                    'at'       => current_time( 'mysql' ),
                ]
            );
            delete_post_meta( $post_id, '_as_pending_approval_data' );
        } else {
            $staged_data['approval_status'] = 'changes_requested';
            $staged_data['review_feedback'] = $note;
            update_post_meta( $post_id, '_as_pending_approval_data', wp_slash( $staged_data ) );
            update_post_meta(
                $post_id,
                '_as_last_staging_decision',
                [
                    'decision' => 'changes_requested',
                    'note'     => $note,
                    'by'       => get_current_user_id(),
                    'at'       => current_time( 'mysql' ),
                ]
            );
        }

        return rest_ensure_response(
            [
                'id'       => $post_id,
                'decision' => $decision,
                'status'   => 'approve' === $decision ? 'published' : ( 'reject' === $decision ? 'rejected' : 'changes_requested' ),
            ]
        );
    }
}
