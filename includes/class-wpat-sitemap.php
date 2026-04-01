<?php
/**
 * WPAT_Sitemap — genera sitemap XML dedicate per ogni lingua extra
 *
 * Intercetta le richieste sitemap-lang-{code}.xml usando l'hook 'init'
 * con priorità 1 (prima di qualsiasi altro plugin), leggendo direttamente
 * la REQUEST_URI e servendo l'XML prima che WordPress faccia redirect.
 *
 * NOTA: la raccolta degli URL usa query SQL dirette per evitare problemi
 * di ordine di caricamento dei plugin (es. WooCommerce registra 'product'
 * dopo init priorità 1, ma il database contiene già i record).
 *
 * URL sitemap generate:
 *   https://tuosito.com/sitemap-lang-en.xml  (per inglese)
 *   https://tuosito.com/sitemap-lang-fr.xml  (per francese)
 *   ecc.
 *
 * Il file XSL per la visualizzazione browser è servito da:
 *   https://tuosito.com/wpat-sitemap.xsl
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WPAT_Sitemap {

    public static function init(): void {
        // Intercetta PRIMA di qualsiasi routing WordPress
        add_action( 'init', array( __CLASS__, 'maybe_serve_sitemap' ), 1 );

        // Aggiunge le sitemap extra all'index di RankMath (se attivo)
        add_filter( 'rank_math/sitemap/index', array( __CLASS__, 'add_to_rankmath_index' ) );
    }

    // -------------------------------------------------------------------------
    // Serve il file XSL per la visualizzazione nel browser
    // -------------------------------------------------------------------------

    private static function maybe_serve_xsl( string $path ): void {
        if ( $path !== 'wpat-sitemap.xsl' ) {
            return;
        }

        $xsl_file = plugin_dir_path( dirname( __FILE__ ) ) . 'assets/sitemap.xsl';
        if ( ! file_exists( $xsl_file ) ) {
            status_header( 404 );
            exit;
        }

        while ( ob_get_level() ) {
            ob_end_clean();
        }
        status_header( 200 );
        header( 'Content-Type: application/xslt+xml; charset=UTF-8' );
        header( 'Cache-Control: public, max-age=86400' );
        readfile( $xsl_file );
        exit;
    }

    // -------------------------------------------------------------------------
    // Intercetta la richiesta via init con priorità 1
    // -------------------------------------------------------------------------

    public static function maybe_serve_sitemap(): void {
        // Legge il path dalla REQUEST_URI, rimuovendo query string e slash
        $request_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
        $path        = ltrim( strtok( $request_uri, '?' ), '/' );
        $path        = rtrim( $path, '/' );

        // Serve il file XSL se richiesto
        self::maybe_serve_xsl( $path );

        // Controlla se il path corrisponde al pattern sitemap-lang-{code}.xml
        if ( ! preg_match( '/^sitemap-lang-([a-z]{2,5})\.xml$/i', $path, $matches ) ) {
            return;
        }

        $lang        = strtolower( $matches[1] );
        $source_lang = get_option( 'wpat_source_lang', 'en' );
        $langs       = WPAT_Switcher::get_supported_langs();

        // Verifica che sia una lingua extra valida (non quella originale)
        if ( $lang === $source_lang || ! isset( $langs[ $lang ] ) ) {
            status_header( 404 );
            header( 'Content-Type: text/plain' );
            echo 'Sitemap not found.';
            exit;
        }

        $xml = self::generate_sitemap_xml( $lang, $source_lang );

        // Invia l'XML
        while ( ob_get_level() ) {
            ob_end_clean();
        }
        status_header( 200 );
        header( 'Content-Type: application/xml; charset=UTF-8' );
        header( 'Cache-Control: public, max-age=3600' );
        echo $xml;
        exit;
    }

    // -------------------------------------------------------------------------
    // Generazione XML della sitemap per una lingua extra
    // -------------------------------------------------------------------------

    private static function generate_sitemap_xml( string $lang, string $source_lang ): string {
        $urls    = self::get_all_public_urls();
        $xsl_url = home_url( '/' ) . 'wpat-sitemap.xsl';

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<?xml-stylesheet type="text/xsl" href="' . esc_url( $xsl_url ) . '"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
        $xml .= '        xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";

        foreach ( $urls as $item ) {
            $original_url   = esc_url( $item['loc'] );
            $translated_url = esc_url( add_query_arg( 'lang', $lang, $item['loc'] ) );
            $lastmod        = ! empty( $item['lastmod'] ) ? esc_html( $item['lastmod'] ) : '';

            $xml .= "\t<url>\n";
            $xml .= "\t\t<loc>" . $translated_url . "</loc>\n";
            if ( $lastmod ) {
                $xml .= "\t\t<lastmod>" . $lastmod . "</lastmod>\n";
            }
            $xml .= "\t\t<xhtml:link rel=\"alternate\" hreflang=\"" . esc_attr( $source_lang ) . "\" href=\"" . $original_url . "\"/>\n";
            $xml .= "\t\t<xhtml:link rel=\"alternate\" hreflang=\"" . esc_attr( $lang ) . "\" href=\"" . $translated_url . "\"/>\n";
            $xml .= "\t\t<xhtml:link rel=\"alternate\" hreflang=\"x-default\" href=\"" . $original_url . "\"/>\n";
            $xml .= "\t</url>\n";
        }

        $xml .= '</urlset>';
        return $xml;
    }

    // -------------------------------------------------------------------------
    // Post type da escludere sempre dalla sitemap
    // -------------------------------------------------------------------------

    private static function get_excluded_post_types(): array {
        return apply_filters( 'wpat_sitemap_excluded_post_types', array(
            'elementor_library',    // Template Elementor (header, footer, popup…)
            'e-landing-page',       // Landing page Elementor
            'revision',
            'nav_menu_item',
            'custom_css',
            'customize_changeset',
            'oembed_cache',
            'user_request',
            'wp_block',
            'wp_template',
            'wp_template_part',
            'wp_navigation',
            'wp_global_styles',
            'acf-field-group',      // Advanced Custom Fields
            'acf-field',
            'shop_order',           // WooCommerce ordini (non pubblici)
            'shop_order_refund',
            'shop_coupon',
            'wc_order',
            'product_variation',    // Varianti prodotto (non hanno URL propri)
        ) );
    }

    // -------------------------------------------------------------------------
    // Raccoglie tutti gli URL pubblici del sito tramite query SQL diretta
    //
    // Usiamo wpdb direttamente invece di get_posts() / get_post_types() perché
    // questa funzione viene chiamata durante 'init' priorità 1, prima che
    // WooCommerce e altri plugin abbiano registrato i loro post type.
    // La query SQL legge direttamente dal database e restituisce tutti i post
    // pubblicati indipendentemente dall'ordine di caricamento dei plugin.
    // -------------------------------------------------------------------------

    private static function get_all_public_urls(): array {
        global $wpdb;

        $urls     = array();
        $excluded = self::get_excluded_post_types();
        $site_url = home_url( '/' );

        // Homepage
        $urls[] = array(
            'loc'     => $site_url,
            'lastmod' => gmdate( 'Y-m-d' ),
        );

        // ---- 1. Tutti i post pubblicati (esclusi i post type interni) --------
        // Costruisce la clausola NOT IN per i post type esclusi
        $excluded_placeholders = implode( ', ', array_fill( 0, count( $excluded ), '%s' ) );

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, post_type, post_modified
                 FROM {$wpdb->posts}
                 WHERE post_status = 'publish'
                   AND post_type NOT IN ( {$excluded_placeholders} )
                   AND post_password = ''
                 ORDER BY post_modified DESC",
                ...$excluded
            )
        );

        if ( $rows ) {
            foreach ( $rows as $row ) {
                // get_permalink() funziona anche senza il post type registrato
                // perché legge direttamente dal DB tramite l'ID
                $permalink = self::get_permalink_safe( (int) $row->ID, $row->post_type );

                if ( ! $permalink ) {
                    continue;
                }

                // Escludi URL con parametri interni di Elementor
                if ( strpos( $permalink, 'elementor_library' ) !== false ) {
                    continue;
                }

                // Escludi URL che puntano alla homepage (già aggiunta)
                if ( rtrim( $permalink, '/' ) === rtrim( $site_url, '/' ) ) {
                    continue;
                }

                $lastmod = ! empty( $row->post_modified )
                    ? gmdate( 'Y-m-d', strtotime( $row->post_modified ) )
                    : gmdate( 'Y-m-d' );

                $urls[] = array(
                    'loc'     => $permalink,
                    'lastmod' => $lastmod,
                );
            }
        }

        // ---- 2. Tassonomie pubbliche (categorie, tag, cat. prodotti WC…) -----
        // Anche qui usiamo una query SQL per evitare problemi di ordine di caricamento
        $excluded_tax = apply_filters( 'wpat_sitemap_excluded_taxonomies', array(
            'nav_menu',
            'link_category',
            'post_format',
        ) );

        $tax_rows = $wpdb->get_results(
            "SELECT t.term_id, tt.taxonomy, tt.count
             FROM {$wpdb->terms} t
             INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
             WHERE tt.count > 0
             ORDER BY tt.taxonomy, t.term_id"
        );

        if ( $tax_rows ) {
            foreach ( $tax_rows as $tax_row ) {
                if ( in_array( $tax_row->taxonomy, $excluded_tax, true ) ) {
                    continue;
                }

                // get_term_link() richiede che la tassonomia sia registrata;
                // se non lo è ancora, costruiamo l'URL manualmente tramite slug
                $link = self::get_term_link_safe( (int) $tax_row->term_id, $tax_row->taxonomy );

                if ( $link && ! is_wp_error( $link ) ) {
                    $urls[] = array(
                        'loc'     => $link,
                        'lastmod' => gmdate( 'Y-m-d' ),
                    );
                }
            }
        }

        // ---- 3. Rimuovi duplicati e URL con query string interne -------------
        $seen  = array();
        $clean = array();
        foreach ( $urls as $item ) {
            // Normalizza: rimuovi trailing slash per confronto
            $key = rtrim( $item['loc'], '/' );
            // Escludi URL con ?elementor_library= o altri parametri interni
            if ( strpos( $key, 'elementor_library' ) !== false ) {
                continue;
            }
            if ( ! isset( $seen[ $key ] ) ) {
                $seen[ $key ] = true;
                $clean[]      = $item;
            }
        }

        return $clean;
    }

    // -------------------------------------------------------------------------
    // Recupera il permalink in modo sicuro anche se il post type non è registrato
    // -------------------------------------------------------------------------

    private static function get_permalink_safe( int $post_id, string $post_type ): string {
        // Per i post type standard di WordPress, get_permalink() funziona sempre
        $permalink = get_permalink( $post_id );

        // Se get_permalink() restituisce false o un URL con ?p= (post type non registrato),
        // proviamo a costruire l'URL manualmente tramite lo slug del post
        if ( ! $permalink || strpos( $permalink, '?p=' ) !== false || strpos( $permalink, '?post_type=' ) !== false ) {
            global $wpdb;
            $slug = $wpdb->get_var( $wpdb->prepare(
                "SELECT post_name FROM {$wpdb->posts} WHERE ID = %d",
                $post_id
            ) );

            if ( $slug ) {
                // Costruisci URL base: per i prodotti WooCommerce è /product/{slug}/
                $base = self::get_post_type_base( $post_type );
                $permalink = home_url( '/' ) . $base . $slug . '/';
            }
        }

        return $permalink ?: '';
    }

    // -------------------------------------------------------------------------
    // Restituisce il base URL per i post type comuni non ancora registrati
    // -------------------------------------------------------------------------

    private static function get_post_type_base( string $post_type ): string {
        // Mappa dei post type comuni con il loro base URL
        $bases = apply_filters( 'wpat_sitemap_post_type_bases', array(
            'product'      => 'product/',       // WooCommerce
            'dlm_download' => 'downloads/',     // Download Monitor
            'download'     => 'downloads/',     // Easy Digital Downloads
            'wpdm_package' => 'download/',      // WP File Download
            'post'         => '',               // Articoli (dipende dalla struttura permalink)
            'page'         => '',               // Pagine
        ) );

        return isset( $bases[ $post_type ] ) ? $bases[ $post_type ] : $post_type . '/';
    }

    // -------------------------------------------------------------------------
    // Recupera il link di un termine in modo sicuro
    // -------------------------------------------------------------------------

    private static function get_term_link_safe( int $term_id, string $taxonomy ): string {
        // Prova prima con get_term_link() standard
        $link = get_term_link( $term_id, $taxonomy );

        if ( ! is_wp_error( $link ) && $link ) {
            return $link;
        }

        // Se la tassonomia non è ancora registrata, costruiamo l'URL tramite slug
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT t.slug, tt.parent
             FROM {$wpdb->terms} t
             INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
             WHERE t.term_id = %d AND tt.taxonomy = %s",
            $term_id,
            $taxonomy
        ) );

        if ( ! $row || ! $row->slug ) {
            return '';
        }

        // Mappa delle tassonomie comuni
        $tax_bases = apply_filters( 'wpat_sitemap_taxonomy_bases', array(
            'category'           => 'category/',
            'post_tag'           => 'tag/',
            'product_cat'        => 'product-category/',   // WooCommerce
            'product_tag'        => 'product-tag/',        // WooCommerce
            'pa_'                => 'product-attribute/',  // Attributi WooCommerce (prefisso)
        ) );

        $base = '';
        foreach ( $tax_bases as $tax_key => $tax_base ) {
            if ( $taxonomy === $tax_key || strpos( $taxonomy, $tax_key ) === 0 ) {
                $base = $tax_base;
                break;
            }
        }

        if ( ! $base ) {
            $base = $taxonomy . '/';
        }

        return home_url( '/' ) . $base . $row->slug . '/';
    }

    // -------------------------------------------------------------------------
    // Aggiunge le sitemap extra all'index di RankMath (se attivo)
    // -------------------------------------------------------------------------

    public static function add_to_rankmath_index( string $index_xml ): string {
        $source_lang = get_option( 'wpat_source_lang', 'en' );
        $langs       = WPAT_Switcher::get_supported_langs();
        $site_url    = home_url( '/' );
        $today       = gmdate( 'Y-m-d\TH:i:s+00:00' );

        $extra = '';
        foreach ( $langs as $code => $label ) {
            if ( $code === $source_lang ) {
                continue;
            }
            $sitemap_url = $site_url . 'sitemap-lang-' . $code . '.xml';
            $extra .= "\t<sitemap>\n";
            $extra .= "\t\t<loc>" . esc_url( $sitemap_url ) . "</loc>\n";
            $extra .= "\t\t<lastmod>" . $today . "</lastmod>\n";
            $extra .= "\t</sitemap>\n";
        }

        if ( ! empty( $extra ) ) {
            $index_xml = str_replace( '</sitemapindex>', $extra . '</sitemapindex>', $index_xml );
        }

        return $index_xml;
    }
}
