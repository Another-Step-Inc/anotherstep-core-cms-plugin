<?php
namespace AnotherStep\Staging;

class StagingInterceptor 
{
    public function init(): void {
        $post_types = ['post', 'page', 'services', 'values', 'promos'];
        foreach ( $post_types as $type ) {
            add_filter( "rest_pre_insert_{$type}", [$this, 'intercept_staged_edits'], 10, 2 );
            add_filter( "rest_prepare_{$type}", [ $this, 'inject_staged_content_into_editor' ], 10, 3 );
        }

        add_filter( 'wp_insert_post_data', [ $this, 'prevent_direct_publication' ], 10, 2 );
        add_action( 'wp_after_insert_post', [ $this, 'stage_new_editor_content' ], 10, 3 );
        add_action( 'admin_head-post.php', [ $this, 'hide_publish_control_for_drafts' ] );
        add_action( 'admin_head-post-new.php', [ $this, 'hide_publish_control_for_drafts' ] );
        add_action( 'admin_notices', [ $this, 'show_staging_status' ] );
    }

    public function hide_publish_control_for_drafts(): void {
        global $post;
        $post_type = $post ? $post->post_type : sanitize_key( $_GET['post_type'] ?? 'post' );
        $status    = $post ? $post->post_status : 'draft';
        if ( ! in_array( $post_type, [ 'post', 'page', 'services', 'values', 'promos' ], true ) ) {
            return;
        }

        if ( 'publish' === $status ) {
            return;
        }
        ?>
        <style>
            #publishing-action #publish,
            #misc-publishing-actions .misc-pub-post-status,
            #editor-post-publish-button,
            #editor-post-publish-panel__toggle {
                display: none !important;
            }
        </style>
        <?php
    }

    public function show_staging_status(): void {
        $screen = get_current_screen();
        $post   = get_post( absint( $_GET['post'] ?? 0 ) );
        if (
            ! $screen
            || 'post' !== $screen->base
            || ! $post
            || ! in_array( $post->post_type, [ 'post', 'page', 'services', 'values', 'promos' ], true )
        ) {
            return;
        }

        $staged_data = get_post_meta( $post->ID, '_as_pending_approval_data', true );
        if ( ! is_array( $staged_data ) ) {
            return;
        }

        if ( 'changes_requested' === ( $staged_data['approval_status'] ?? '' ) ) {
            $message = 'Changes were requested in the Admin Portal. Edit and save this content again to resubmit it.';
            if ( ! empty( $staged_data['review_feedback'] ) ) {
                $message .= ' Reviewer note: ' . (string) $staged_data['review_feedback'];
            }
        } else {
            $message = 'Your changes are saved for Admin Portal review. The live content will not change until it is approved there.';
        }
        echo '<div class="notice notice-info"><p>' . esc_html( $message ) . '</p></div>';
    }

    public function inject_staged_content_into_editor( $response, $post, $request ) {
        if ( $request->get_method() === 'GET' && isset( $response->data ) ) {
            if ( ! current_user_can( 'edit_post', $post->ID ) ) {
                return $response;
            }

            $staged_data = get_post_meta( $post->ID, '_as_pending_approval_data', true );
            if ( ! empty( $staged_data ) && is_array( $staged_data ) ) {
                if ( isset( $staged_data['post_title'] ) ) {
                    $response->data['title']['raw']    = $staged_data['post_title'];
                    $response->data['title']['rendered'] = esc_html( $staged_data['post_title'] );
                }
                if ( isset( $staged_data['post_content'] ) ) {
                    $staged_content = $this->restore_unicode_escapes( $staged_data['post_content'] );
                    $response->data['content']['raw']      = $staged_content;
                    $response->data['content']['rendered'] = apply_filters( 'the_content', $staged_content );
                }
            }
        }
        return $response;
    }

    public function intercept_staged_edits( $prepared_post, $request ) {
        if ( defined( 'AS_DOING_MERGE' ) && AS_DOING_MERGE ) {
            return $prepared_post;
        }

        if ( empty( $prepared_post->ID ) ) {
            return $prepared_post;
        }

        $post_id    = $prepared_post->ID;
        $old_status = get_post_status( $post_id );

        $content_param = $request->has_param( 'content' ) ? $request->get_param( 'content' ) : null;

        if ( is_string( $content_param ) ) {
            $clean_content = $content_param;
        } elseif ( is_array( $content_param ) ) {
            $clean_content = $content_param['raw'] ?? $content_param['rendered'] ?? '';
        } elseif ( ! empty( $prepared_post->post_content ) ) {
            $clean_content = $prepared_post->post_content;
        } else {
            $clean_content = get_post_field( 'post_content', $post_id );
        }

        if ( is_string( $clean_content ) ) {
            $clean_content = $this->restore_unicode_escapes( $clean_content );
        }

        $staged_data = [
            'post_title'   => ! empty( $prepared_post->post_title ) ? $prepared_post->post_title : get_the_title( $post_id ),
            'post_content' => $clean_content,
            'submitted_by' => get_current_user_id(),
            'submitted_at' => current_time( 'mysql' ),
            'approval_status' => 'pending',
        ];

        update_post_meta( $post_id, '_as_pending_approval_data', wp_slash( $staged_data ) );

        if ( $old_status === 'publish' ) {
            $prepared_post->post_status  = 'publish';
            $live_post                   = get_post( $post_id );
            $prepared_post->post_title   = $live_post->post_title;
            $prepared_post->post_content = $live_post->post_content;
        }

        return $prepared_post;
    }

    public function prevent_direct_publication( array $data, array $postarr ): array {
        if ( defined( 'AS_DOING_MERGE' ) && AS_DOING_MERGE ) {
            return $data;
        }

        if (
            ! in_array( $data['post_type'] ?? '', [ 'post', 'page', 'services', 'values', 'promos' ], true )
            || ! in_array( $data['post_status'] ?? '', [ 'publish', 'future' ], true )
        ) {
            return $data;
        }

        $post_id       = absint( $postarr['ID'] ?? 0 );
        $existing_post = $post_id ? get_post( $post_id ) : null;

        if ( $existing_post && 'publish' === $existing_post->post_status ) {
            if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
                $staged_data = [
                    'post_title'   => (string) ( $data['post_title'] ?? $existing_post->post_title ),
                    'post_content' => (string) ( $data['post_content'] ?? $existing_post->post_content ),
                    'submitted_by' => get_current_user_id(),
                    'submitted_at' => current_time( 'mysql' ),
                    'approval_status' => 'pending',
                ];
                update_post_meta( $post_id, '_as_pending_approval_data', wp_slash( $staged_data ) );
                $data['post_title']   = $existing_post->post_title;
                $data['post_content'] = $existing_post->post_content;
            }
            $data['post_status'] = 'publish';
            return $data;
        }

        $data['post_status'] = 'draft';
        return $data;
    }

    public function stage_new_editor_content( \WP_Post $post, bool $update ): void {
        if (
            $update
            || ! defined( 'REST_REQUEST' )
            || ! REST_REQUEST
            || ( defined( 'AS_DOING_MERGE' ) && AS_DOING_MERGE )
            || ! in_array( $post->post_type, [ 'post', 'page', 'services', 'values', 'promos' ], true )
            || ! in_array( $post->post_status, [ 'draft', 'pending' ], true )
            || ! current_user_can( 'edit_post', $post->ID )
        ) {
            return;
        }

        update_post_meta(
            $post->ID,
            '_as_pending_approval_data',
            wp_slash(
                [
                    'post_title'      => $post->post_title,
                    'post_content'    => $post->post_content,
                    'submitted_by'    => get_current_user_id(),
                    'submitted_at'    => current_time( 'mysql' ),
                    'approval_status' => 'pending',
                ]
            )
        );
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