<?php
namespace AnotherStep\Staging;

class MergeHandler {
    public function init(): void {
        add_action( 'admin_post_as_approve_content_merge', [ $this, 'handle_merge' ] );
    }

    public function handle_merge(): void {
        $post_id = isset( $_GET['post_id'] ) ? intval( $_GET['post_id'] ) : 0;

        if ( ! $post_id ) {
            wp_die( 'Invalid post ID.' );
        }

        check_admin_referer( 'as_approve_action_' . $post_id );

        if ( ! current_user_can( 'approve_content_merge' ) ) {
            wp_die( 'You do not have permission to approve content merges.' );
        }

        $result = $this->approve_post( $post_id );

        if ( is_wp_error( $result ) ) {
            wp_die( esc_html( $result->get_error_message() ) );
        }

        wp_safe_redirect( get_edit_post_link( $post_id, 'url' ) );
        exit;
    }

    public function approve_post( int $post_id ) {
        $staged_data = get_post_meta( $post_id, '_as_pending_approval_data', true );

        if ( ! is_array( $staged_data ) || ( $staged_data['approval_status'] ?? 'pending' ) !== 'pending' ) {
            return new \WP_Error( 'as_no_pending_submission', 'No staged submission is awaiting approval.', [ 'status' => 404 ] );
        }

        if ( (int) ( $staged_data['submitted_by'] ?? 0 ) === get_current_user_id() ) {
            return new \WP_Error( 'as_self_approval_not_allowed', 'A submission must be approved by someone other than its author.', [ 'status' => 403 ] );
        }

        if ( ! defined( 'AS_DOING_MERGE' ) ) {
            define( 'AS_DOING_MERGE', true );
        }

        $updated = wp_update_post(
            [
                'ID'           => $post_id,
                'post_title'   => wp_slash( $this->restore_unicode_escapes( $staged_data['post_title'] ?? '' ) ),
                'post_content' => wp_slash( $this->restore_unicode_escapes( $staged_data['post_content'] ?? '' ) ),
                'post_status'  => 'publish',
            ],
            true
        );

        if ( is_wp_error( $updated ) ) {
            return $updated;
        }

        delete_post_meta( $post_id, '_as_pending_approval_data' );
        update_post_meta( $post_id, '_as_last_approved_by', get_current_user_id() );
        update_post_meta( $post_id, '_as_last_approved_at', current_time( 'mysql' ) );
        update_post_meta(
            $post_id,
            '_as_last_staging_decision',
            [
                'decision' => 'approved',
                'note'     => '',
                'by'       => get_current_user_id(),
                'at'       => current_time( 'mysql' ),
            ]
        );

        return $updated;
    }

    private function restore_unicode_escapes( string $content ): string {
        return preg_replace_callback(
            '/(?<!\\\\)u([0-9a-fA-F]{4})/',
            static function ( array $match ): string {
                return '\\u' . $match[1];
            },
            $content
        ) ?: $content;
    }
}