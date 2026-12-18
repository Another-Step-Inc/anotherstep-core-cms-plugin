<?php
namespace AnotherStep\Staging;

use AnotherStep\Api\PortalRequestAuth;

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
            '/portal/identity',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'identity' ],
                'permission_callback' => [ $this, 'can_read_identity' ],
            ]
        );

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
            '/staging/(?P<post_id>\d+)/decision',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'decide' ],
                'permission_callback' => [ $this, 'can_decide' ],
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

    public function can_read_identity( \WP_REST_Request $request ) {
        if ( $request->get_header( 'x-as-portal-signature' ) ) {
            return PortalRequestAuth::authorize( $request );
        }
        return is_user_logged_in() && current_user_can( 'read' );
    }

    public function identity(): array {
        return PortalRequestAuth::identity();
    }

    public function can_approve( \WP_REST_Request $request ) {
        $authorized = PortalRequestAuth::authorize( $request );
        if ( is_wp_error( $authorized ) ) {
            return $authorized;
        }

        foreach ( [ 'post', 'page', 'services', 'values', 'promos' ] as $post_type_name ) {
            $post_type = get_post_type_object( $post_type_name );
            if (
                $post_type
                && (
                    current_user_can( $post_type->cap->publish_posts )
                    || current_user_can( 'approve_content_merge' )
                )
            ) {
                return true;
            }
        }
        return new \WP_Error( 'as_content_publish_forbidden', 'You cannot publish any supported content type.', [ 'status' => 403 ] );
    }

    public function can_decide( \WP_REST_Request $request ) {
        $authorized = PortalRequestAuth::authorize( $request );
        if ( is_wp_error( $authorized ) ) {
            return $authorized;
        }

        $post_id = (int) $request->get_param( 'post_id' );
        $post    = get_post( $post_id );
        if ( ! $post || ! $this->can_publish_post( $post ) ) {
            return new \WP_Error( 'as_content_publish_forbidden', 'You cannot publish this content item.', [ 'status' => 403 ] );
        }

        $staged_data = get_post_meta( $post_id, '_as_pending_approval_data', true );
        if ( is_array( $staged_data ) && (int) ( $staged_data['submitted_by'] ?? 0 ) === get_current_user_id() ) {
            return new \WP_Error( 'as_self_approval_not_allowed', 'A submission must be reviewed by someone other than its author.', [ 'status' => 403 ] );
        }
        return true;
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
            if ( ! $this->can_publish_post( $post ) ) {
                continue;
            }

            $staged_data = get_post_meta( $post->ID, '_as_pending_approval_data', true );
            if ( ! is_array( $staged_data ) || ( $staged_data['approval_status'] ?? 'pending' ) !== 'pending' ) {
                continue;
            }

            $author_id = (int) ( $staged_data['submitted_by'] ?? $post->post_author );
            if ( $author_id === get_current_user_id() ) {
                continue;
            }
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

    public function decide( \WP_REST_Request $request ) {
        $post_id    = (int) $request->get_param( 'post_id' );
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

    private function can_publish_post( \WP_Post $post ): bool {
        $post_type = get_post_type_object( $post->post_type );
        return $post_type
            && current_user_can( 'edit_post', $post->ID )
            && (
                current_user_can( $post_type->cap->publish_posts )
                || current_user_can( 'approve_content_merge' )
            );
    }
}
