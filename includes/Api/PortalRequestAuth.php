<?php
namespace AnotherStep\Api;

class PortalRequestAuth
{
    public static function authorize( \WP_REST_Request $request ) {
        $actor_id  = absint( $request->get_header( 'x-as-portal-actor' ) );
        $timestamp = (string) $request->get_header( 'x-as-portal-timestamp' );
        $nonce     = (string) $request->get_header( 'x-as-portal-nonce' );
        $signature = (string) $request->get_header( 'x-as-portal-signature' );

        if (
            ! $actor_id
            || ! ctype_digit( $timestamp )
            || abs( time() - (int) $timestamp ) > 300
            || ! preg_match( '/^[a-f0-9]{32}$/', $nonce )
            || ! preg_match( '/^[a-f0-9]{64}$/', $signature )
        ) {
            return new \WP_Error( 'as_portal_invalid_signature', 'Portal authentication failed.', [ 'status' => 403 ] );
        }

        $secret = defined( 'AS_PORTAL_SHARED_SECRET' )
            ? AS_PORTAL_SHARED_SECRET
            : getenv( 'WORDPRESS_PORTAL_SHARED_SECRET' );
        if ( ! is_string( $secret ) || strlen( $secret ) < 32 ) {
            return new \WP_Error(
                'as_portal_not_configured',
                'The Admin Portal integration is not configured.',
                [ 'status' => 503 ]
            );
        }

        $route     = $request->get_route();
        $body_hash = hash( 'sha256', (string) $request->get_body() );
        $canonical = implode(
            "\n",
            [
                $actor_id,
                $timestamp,
                $nonce,
                strtoupper( $request->get_method() ),
                $route,
                $body_hash,
            ]
        );
        $expected  = hash_hmac( 'sha256', $canonical, $secret );

        if ( ! hash_equals( $expected, $signature ) ) {
            return new \WP_Error( 'as_portal_invalid_signature', 'Portal authentication failed.', [ 'status' => 403 ] );
        }

        $nonce_key = 'as_portal_' . $nonce;
        if ( false !== get_transient( $nonce_key ) ) {
            return new \WP_Error( 'as_portal_replayed_request', 'This Portal request has already been used.', [ 'status' => 403 ] );
        }
        set_transient( $nonce_key, 1, 5 * MINUTE_IN_SECONDS );

        $user = get_userdata( $actor_id );
        if ( ! $user || ! $user->exists || (int) $user->user_status !== 0 ) {
            return new \WP_Error( 'as_portal_unknown_user', 'The WordPress user no longer exists.', [ 'status' => 403 ] );
        }

        wp_set_current_user( $actor_id );
        if ( ! current_user_can( 'read' ) ) {
            return new \WP_Error( 'as_portal_user_inactive', 'The WordPress user is no longer active.', [ 'status' => 403 ] );
        }
        return true;
    }

    public static function identity(): array
    {
        $user = wp_get_current_user();
        $caps = [];
        $capabilities = [
            'edit_posts',
            'edit_pages',
            'publish_posts',
            'publish_pages',
            'approve_content_merge',
            'approve_dev_stage_1',
            'approve_dev_stage_2',
            'approve_dev_stage_3',
            'approve_dev_stage_4',
        ];

        foreach ( [ 'services', 'values', 'promos' ] as $post_type_name ) {
            $post_type = get_post_type_object( $post_type_name );
            if ( ! $post_type ) {
                continue;
            }
            $capabilities[] = $post_type->cap->edit_posts;
            $capabilities[] = $post_type->cap->publish_posts;
        }

        foreach ( array_unique( $capabilities ) as $capability ) {
            $caps[ $capability ] = current_user_can( $capability );
        }

        return [
            'id'           => (int) $user->ID,
            'email'        => (string) $user->user_email,
            'name'         => (string) ( $user->display_name ?: $user->user_login ),
            'roles'        => array_values( (array) $user->roles ),
            'capabilities' => $caps,
        ];
    }
}
