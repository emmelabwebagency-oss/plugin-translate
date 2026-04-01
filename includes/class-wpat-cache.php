<?php
/**
 * WPAT_Cache — gestione della cache su file
 *
 * Ogni voce di cache è un file JSON nella cartella /cache/.
 * Il nome del file è l'MD5 di (lingua_sorgente + lingua_target + testo_originale).
 * Non viene scritto nulla nel database WordPress.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WPAT_Cache {

    /**
     * Genera il percorso del file di cache per una combinazione specifica.
     */
    private static function get_path( string $text, string $source, string $target ): string {
        $key = md5( $source . '|' . $target . '|' . $text );
        return WPAT_CACHE_DIR . $key . '.json';
    }

    /**
     * Legge una traduzione dalla cache.
     * Restituisce null se non esiste o se è scaduta.
     */
    public static function get( string $text, string $source, string $target ): ?string {
        $path = self::get_path( $text, $source, $target );

        if ( ! file_exists( $path ) ) {
            return null;
        }

        // Controlla scadenza (TTL cached in static var per evitare get_option ripetute)
        static $ttl = null;
        if ( $ttl === null ) {
            $ttl = (int) get_option( 'wpat_cache_ttl', 30 );
        }
        if ( $ttl > 0 ) {
            $age_days = ( time() - filemtime( $path ) ) / DAY_IN_SECONDS;
            if ( $age_days > $ttl ) {
                @unlink( $path );
                return null;
            }
        }

        $data = json_decode( file_get_contents( $path ), true );
        return ( is_array( $data ) && isset( $data['translation'] ) )
            ? $data['translation']
            : null;
    }

    /**
     * Salva una traduzione nella cache.
     */
    public static function set( string $text, string $source, string $target, string $translation ): void {
        // Assicura che la cartella esista (può essere stata eliminata manualmente)
        if ( ! is_dir( WPAT_CACHE_DIR ) ) {
            wp_mkdir_p( WPAT_CACHE_DIR );
        }

        $path = self::get_path( $text, $source, $target );
        $data = array(
            'source'      => $source,
            'target'      => $target,
            'original'    => mb_substr( $text, 0, 200 ), // tronca per leggibilità
            'translation' => $translation,
            'cached_at'   => gmdate( 'Y-m-d H:i:s' ),
        );
        file_put_contents( $path, json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ), LOCK_EX );
    }

    /**
     * Elimina tutti i file di cache.
     * Restituisce il numero di file eliminati.
     */
    public static function flush(): int {
        $files = glob( WPAT_CACHE_DIR . '*.json' );
        $count = 0;
        if ( $files ) {
            foreach ( $files as $file ) {
                if ( @unlink( $file ) ) {
                    $count++;
                }
            }
        }
        return $count;
    }

    /**
     * Restituisce statistiche sulla cache.
     */
    public static function stats(): array {
        $files = glob( WPAT_CACHE_DIR . '*.json' );
        $count = $files ? count( $files ) : 0;
        $size  = 0;
        if ( $files ) {
            foreach ( $files as $f ) {
                $size += filesize( $f );
            }
        }
        return array(
            'entries' => $count,
            'size_kb' => round( $size / 1024, 1 ),
        );
    }
}
