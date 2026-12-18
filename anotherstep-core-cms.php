<?php
/**
 * Plugin Name: Another Step Core CMS
 * Description: Core WordPress infrastructure for a headless Astro integration. Registers essential Custom Post Types, extends REST and GraphQL APIs, stages content for Admin Portal review, and handles automated Gutenberg block registration.
 * Version: 1.0
 * Author: IT Department
 */

if ( ! defined('ABSPATH') ) exit;

define( 'AS_CORE_PATH', plugin_dir_path( __FILE__) );
define( 'AS_CORE_URL', plugin_dir_path( __FILE__) );

// Load Autoloader
require_once AS_CORE_PATH . 'includes/Autoloader.php';

use AnotherStep\Autoloader;

// Core
use AnotherStep\Core\Capabilities;
use AnotherStep\Core\AdminUI;

// Shop Integration Subsystem
use AnotherStep\Shop\ShopCapabilities;
use AnotherStep\Shop\ShopAdminUI;

// PostTypes
use AnotherStep\PostTypes\ServicePostType;
use AnotherStep\PostTypes\ValuesPostType;

// MetaBoxes
use AnotherStep\MetaBoxes\ServiceMetaBox;
use AnotherStep\MetaBoxes\ValuesMetaBox;

// API
use AnotherStep\Api\RestRegistrations;
use AnotherStep\Api\GraphQLRegistrations;
use AnotherStep\Api\ContactFormHandler;
use AnotherStep\Api\ComplianceFormHandler;
use AnotherStep\Api\IncidentFormHandler;

// Track 1: Content Staging Subsystem
use AnotherStep\Staging\StagingInterceptor;
use AnotherStep\Staging\MergeHandler;
use AnotherStep\Staging\StagingRestController;
use AnotherStep\DevWorkflow\DevTaskPostType;

// Blocks
use AnotherStep\Blocks\BlockRegistrar;

// Integrations
use AnotherStep\Integrations\FooterSettings;

Autoloader::register();

require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';

// Register Activation Hooks
register_activation_hook(__FILE__, function() {
    Capabilities::add_approval_capabilities();
    ShopCapabilities::register_shop_roles();
});

// Initialize Subsystems
add_action( 'plugins_loaded', function() {
    Capabilities::add_approval_capabilities();

    // 1. Post Types & Custom Fields
    ( new ServicePostType() )->init();
    ( new ValuesPostType() )->init();
    ( new DevTaskPostType() )->init(); // Retain legacy records without the former WP workflow UI.

    ( new ServiceMetaBox() )->init();
    ( new ValuesMetaBox() )->init();

    // 2. API Extensions 
    ( new RestRegistrations() )->init();
    ( new GraphQLRegistrations() )->init();
    ( new ContactFormHandler() )->init();
    ( new ComplianceFormHandler() )->init();
    ( new IncidentFormHandler() )->init();

    // 3. Track 1: Content Staging Engine
    ( new StagingInterceptor() )->init();
    $merge_handler = new MergeHandler();
    ( new StagingRestController( $merge_handler ) )->init();

    // 4. System UI & Block Integrations
    ( new BlockRegistrar() )->init();
    ( new AdminUI() )->init();
    ( new FooterSettings() )->init();

    // 5. Shop & E-commerce Subsystem
    ( new ShopAdminUI() )->init();
});
