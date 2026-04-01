<?php
/**
 * WPAT_Switcher — gestione della lingua attiva via cookie/sessione
 *
 * La lingua scelta dall'utente viene salvata in un cookie leggero.
 * Nessun dato viene scritto nel database.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WPAT_Switcher {

    const COOKIE_NAME = 'wpat_lang';
    const COOKIE_DAYS = 30;

    /**
     * Restituisce la lingua attiva per l'utente corrente.
     * Priorità: parametro GET > cookie > lingua di default del sito.
     */
    public static function get_current_lang(): string {
        $supported = self::get_supported_langs();

        // 1. Parametro GET (es. ?lang=it) — imposta anche il cookie
        if ( isset( $_GET['lang'] ) ) {
            $lang        = sanitize_key( $_GET['lang'] );
            $source_lang = get_option( 'wpat_source_lang', 'en' );
            if ( array_key_exists( $lang, $supported ) ) {
                if ( $lang === $source_lang ) {
                    // Lingua sorgente: cancella il cookie (URL puliti)
                    self::clear_cookie();
                } else {
                    self::set_cookie( $lang );
                }
                return $lang;
            }
        }

        // 2. Cookie esistente
        if ( isset( $_COOKIE[ self::COOKIE_NAME ] ) ) {
            $lang = sanitize_key( $_COOKIE[ self::COOKIE_NAME ] );
            if ( array_key_exists( $lang, $supported ) ) {
                return $lang;
            }
        }

        // 3. Default: lingua sorgente configurata
        return get_option( 'wpat_source_lang', 'en' );
    }

    /**
     * Imposta il cookie di lingua.
     */
    public static function set_cookie( string $lang ): void {
        if ( ! headers_sent() ) {
            setcookie(
                self::COOKIE_NAME,
                $lang,
                time() + ( self::COOKIE_DAYS * DAY_IN_SECONDS ),
                COOKIEPATH,
                COOKIE_DOMAIN,
                is_ssl(),
                true // httponly
            );
            $_COOKIE[ self::COOKIE_NAME ] = $lang;
        }
    }

    /**
     * Cancella il cookie di lingua (usato quando si torna alla lingua sorgente).
     */
    public static function clear_cookie(): void {
        if ( ! headers_sent() ) {
            setcookie(
                self::COOKIE_NAME,
                '',
                time() - DAY_IN_SECONDS,
                COOKIEPATH,
                COOKIE_DOMAIN,
                is_ssl(),
                true
            );
        }
        unset( $_COOKIE[ self::COOKIE_NAME ] );
    }

    /**
     * Restituisce l'array delle lingue supportate: codice => etichetta.
     * Configurabile dall'admin; di default EN e IT.
     */
    public static function get_supported_langs(): array {
        static $cache = null;
        if ( $cache !== null ) {
            return $cache;
        }

        $raw = get_option( 'wpat_languages', '' );
        if ( ! empty( $raw ) ) {
            $lines  = explode( "\n", trim( $raw ) );
            $result = array();
            foreach ( $lines as $line ) {
                $parts = explode( '|', trim( $line ) );
                if ( count( $parts ) === 2 ) {
                    $result[ trim( $parts[0] ) ] = trim( $parts[1] );
                }
            }
            if ( ! empty( $result ) ) {
                $cache = $result;
                return $cache;
            }
        }
        // Default
        $cache = array(
            'en' => 'English',
            'it' => 'Italiano',
        );
        return $cache;
    }

    /**
     * Restituisce il codice emoji bandiera per una lingua (Unicode flag).
     * Mappa estendibile.
     */
    public static function get_flag_emoji( string $lang ): string {
        $flags = array(
            'en' => '🇬🇧',
            'it' => '🇮🇹',
            'fr' => '🇫🇷',
            'de' => '🇩🇪',
            'es' => '🇪🇸',
            'pt' => '🇵🇹',
            'ru' => '🇷🇺',
            'zh' => '🇨🇳',
            'ja' => '🇯🇵',
            'ar' => '🇸🇦',
            'nl' => '🇳🇱',
            'pl' => '🇵🇱',
            'sv' => '🇸🇪',
            'tr' => '🇹🇷',
        );
        return isset( $flags[ $lang ] ) ? $flags[ $lang ] : '🌐';
    }
}
