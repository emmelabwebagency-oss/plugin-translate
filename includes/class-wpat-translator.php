<?php
/**
 * WPAT_Translator — interfaccia con Google Cloud Translation API v2
 *
 * Strategia batch: raccoglie tutti i testi unici della pagina,
 * fa UNA SOLA chiamata API con array di stringhe, salva tutto in cache.
 * Dalla seconda visita in poi tutto viene dalla cache locale (velocità istantanea).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WPAT_Translator {

    const API_URL    = 'https://translation.googleapis.com/language/translate/v2';
    const BATCH_SIZE = 100; // max elementi per singola chiamata API

    /**
     * Traduce un array di stringhe da $source a $target.
     * Usa la cache per ogni elemento; chiama l'API solo per quelli non ancora in cache.
     * Restituisce un array associativo [ testo_originale => testo_tradotto ].
     *
     * @param string[] $texts   Array di stringhe da tradurre
     * @param string   $source  Codice lingua sorgente (es. 'en')
     * @param string   $target  Codice lingua target (es. 'it')
     * @return array<string,string>
     */
    public static function translate_batch( array $texts, string $source, string $target ): array {
        if ( empty( $texts ) || $source === $target ) {
            return array_combine( $texts, $texts );
        }

        $results   = array();
        $to_fetch  = array(); // testi non ancora in cache

        // 1. Controlla la cache per ogni testo
        foreach ( $texts as $text ) {
            $cached = WPAT_Cache::get( $text, $source, $target );
            if ( $cached !== null ) {
                $results[ $text ] = $cached;
            } else {
                $to_fetch[] = $text;
            }
        }

        // 2. Se tutti erano in cache, restituisce subito
        if ( empty( $to_fetch ) ) {
            return $results;
        }

        // 3. Chiama l'API in batch per i testi mancanti
        $api_key = get_option( 'wpat_api_key', '' );
        if ( empty( $api_key ) ) {
            // Nessuna chiave: restituisce i testi originali
            foreach ( $to_fetch as $text ) {
                $results[ $text ] = $text;
            }
            return $results;
        }

        // Spezza in batch da BATCH_SIZE elementi
        $chunks = array_chunk( $to_fetch, self::BATCH_SIZE );
        foreach ( $chunks as $chunk ) {
            $translated = self::call_api_batch( $chunk, $source, $target, $api_key );
            if ( $translated === null ) {
                // Errore API: usa testi originali come fallback
                foreach ( $chunk as $text ) {
                    $results[ $text ] = $text;
                }
            } else {
                foreach ( $chunk as $i => $text ) {
                    $translation      = isset( $translated[ $i ] ) ? $translated[ $i ] : $text;
                    $results[ $text ] = $translation;
                    // Salva in cache
                    WPAT_Cache::set( $text, $source, $target, $translation );
                }
            }
        }

        return $results;
    }

    /**
     * Singola chiamata batch all'API Google Translate.
     * Invia un array di stringhe, riceve un array di traduzioni nello stesso ordine.
     *
     * @param string[] $texts
     * @return string[]|null  Array di traduzioni oppure null in caso di errore
     */
    private static function call_api_batch( array $texts, string $source, string $target, string $api_key ): ?array {
        // Costruisce l'URL con la chiave come query param (metodo GET-style su POST)
        $url = add_query_arg( 'key', $api_key, self::API_URL );

        $body = array(
            'q'      => $texts,   // array di stringhe
            'source' => $source,
            'target' => $target,
            'format' => 'html',   // preserva tag HTML interni
        );

        $response = wp_remote_post(
            $url,
            array(
                'timeout' => 30,
                'headers' => array( 'Content-Type' => 'application/json' ),
                'body'    => json_encode( $body ),
            )
        );

        if ( is_wp_error( $response ) ) {
            error_log( '[WP AutoTranslate] API error: ' . $response->get_error_message() );
            return null;
        }

        $code = wp_remote_retrieve_response_code( $response );
        $raw  = wp_remote_retrieve_body( $response );
        $data = json_decode( $raw, true );

        if ( $code !== 200 || ! isset( $data['data']['translations'] ) ) {
            error_log( '[WP AutoTranslate] API response HTTP ' . $code . ': ' . $raw );
            return null;
        }

        // Estrae le traduzioni nell'ordine originale
        $translations = array();
        foreach ( $data['data']['translations'] as $item ) {
            $translations[] = html_entity_decode(
                $item['translatedText'],
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
        }

        return $translations;
    }
}
