<?php
/**
 * Plugin Name: WP AutoTranslate
 * Plugin URI:  https://emmelab.it
 * Description: Traduzione automatica EN↔IT (e viceversa) tramite Google Translate API con cache interna su file. Nessun dato nel database, nessuna duplicazione di contenuti.
 * Version:           1.5.0
 * Author:      emmelab.it
 * License:     GPL-2.0+
 * Text Domain: wp-autotranslate
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'WPAT_VERSION', '1.5.0' );
define( 'WPAT_DIR',       plugin_dir_path( __FILE__ ) );
define( 'WPAT_URL',       plugin_dir_url( __FILE__ ) );
define( 'WPAT_CACHE_DIR', WPAT_DIR . 'cache/' );

// Carica i moduli
require_once WPAT_DIR . 'includes/class-wpat-cache.php';
require_once WPAT_DIR . 'includes/class-wpat-translator.php';
require_once WPAT_DIR . 'includes/class-wpat-switcher.php';
require_once WPAT_DIR . 'includes/class-wpat-admin.php';
require_once WPAT_DIR . 'includes/class-wpat-frontend.php';
require_once WPAT_DIR . 'includes/class-wpat-sitemap.php';

// Auto-flush cache al cambio versione
add_action( 'plugins_loaded', function() {
    $saved = get_option( 'wpat_version', '' );
    if ( $saved !== WPAT_VERSION ) {
        $files = glob( WPAT_CACHE_DIR . '*.json' );
        if ( $files ) {
            foreach ( $files as $f ) {
                if ( is_file( $f ) && is_writable( $f ) ) {
                    unlink( $f );
                }
            }
        }
        update_option( 'wpat_version', WPAT_VERSION );
    }
}, 1 );

// Internazionalizzazione
add_action( 'plugins_loaded', function() {
    load_plugin_textdomain( 'wp-autotranslate', false, dirname( plugin_basename( __FILE__ ) ) . '/languages/' );
} );

// Avvio plugin
add_action( 'plugins_loaded', array( 'WPAT_Frontend', 'init' ) );
add_action( 'plugins_loaded', array( 'WPAT_Admin',    'init' ) );
add_action( 'plugins_loaded', array( 'WPAT_Sitemap',  'init' ) );

// Attivazione: crea la cartella cache e il file .htaccess di protezione
register_activation_hook( __FILE__, 'wpat_activate' );
function wpat_activate() {
    if ( ! file_exists( WPAT_CACHE_DIR ) ) {
        wp_mkdir_p( WPAT_CACHE_DIR );
    }
    // Protegge la cartella cache da accesso diretto
    $htaccess = WPAT_CACHE_DIR . '.htaccess';
    if ( ! file_exists( $htaccess ) ) {
        file_put_contents( $htaccess, "Deny from all\n" );
    }
}

// Disattivazione: pulizia opzionale
register_deactivation_hook( __FILE__, 'wpat_deactivate' );
function wpat_deactivate() {
    // Non eliminiamo la cache alla disattivazione — l'utente può farlo dal pannello admin
}
