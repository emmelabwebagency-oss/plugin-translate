<?php
/**
 * WPAT_Frontend — intercetta l'HTML della pagina e lo traduce al volo
 *
 * Strategia:
 * 1. Rimuove temporaneamente <script> e <style> sostituendoli con placeholder
 * 2. Raccoglie tutti i testi traducibili in un unico array
 * 3. Fa UNA SOLA chiamata batch all'API Google Translate
 * 4. Reinserisce le traduzioni nell'HTML
 * 5. Ripristina script e style originali intatti
 *
 * Shortcode disponibili:
 *   [wpat_switcher]        — dropdown a tendina con bandiera + nome lingua
 *   [wpat_flags]           — solo bandierine inline cliccabili
 *   [wpat_flags size="32"] — bandierine con dimensione personalizzata (px)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WPAT_Frontend {

    private static string $source_lang;
    private static string $current_lang;

    public static function init(): void {
        self::$source_lang  = get_option( 'wpat_source_lang', 'en' );
        self::$current_lang = WPAT_Switcher::get_current_lang();

        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

        // Selettore lingua nel menu di navigazione (aggiunta automatica)
        add_filter( 'wp_nav_menu_items', array( __CLASS__, 'add_lang_switcher_to_menu' ), 10, 2 );

        // Permette shortcode nelle etichette delle voci di menu WP
        // (es. aggiungendo [wpat_flags] come etichetta di un link personalizzato)
        add_filter( 'nav_menu_item_title', array( __CLASS__, 'parse_menu_item_shortcode' ), 10, 1 );
        add_filter( 'walker_nav_menu_start_el', array( __CLASS__, 'parse_menu_el_shortcode' ), 10, 1 );

        // Shortcode [wpat_switcher] — dropdown a tendina
        add_shortcode( 'wpat_switcher', array( __CLASS__, 'render_switcher_shortcode' ) );

        // Shortcode [wpat_flags] — solo bandierine inline
        add_shortcode( 'wpat_flags', array( __CLASS__, 'render_flags_shortcode' ) );

        // Shortcode [wpat_select] — dropdown con solo bandiera nel trigger
        add_shortcode( 'wpat_select', array( __CLASS__, 'render_select_shortcode' ) );

        // Avvia output buffer solo se la lingua richiesta è diversa dalla sorgente
        if ( self::$current_lang !== self::$source_lang && ! is_admin() ) {
            add_action( 'template_redirect', array( __CLASS__, 'start_buffer' ), 0 );
        }
    }

    // -------------------------------------------------------------------------
    // Output buffering
    // -------------------------------------------------------------------------

    public static function start_buffer(): void {
        ob_start( array( __CLASS__, 'translate_output' ) );
    }

    public static function translate_output( string $html ): string {
        if ( empty( trim( $html ) ) ) {
            return $html;
        }
        return self::process_html( $html, self::$source_lang, self::$current_lang );
    }

    // -------------------------------------------------------------------------
    // Logica di traduzione
    // -------------------------------------------------------------------------

    private static function process_html( string $html, string $source, string $target ): string {

        $excluded_map = array_flip( array_map( 'mb_strtolower', self::get_excluded_words() ) );

        // === FASE 1: proteggi <script> e <style> con placeholder ===
        $protected_blocks = array();
        $counter          = 0;

        $html = preg_replace_callback(
            '/<script(\s[^>]*)?>.*?<\/script>/is',
            function ( $m ) use ( &$protected_blocks, &$counter ) {
                $placeholder                    = '<!--WPAT_PROTECTED_' . $counter . '-->';
                $protected_blocks[ $counter++ ] = $m[0];
                return $placeholder;
            },
            $html
        );

        $html = preg_replace_callback(
            '/<style(\s[^>]*)?>.*?<\/style>/is',
            function ( $m ) use ( &$protected_blocks, &$counter ) {
                $placeholder                    = '<!--WPAT_PROTECTED_' . $counter . '-->';
                $protected_blocks[ $counter++ ] = $m[0];
                return $placeholder;
            },
            $html
        );

        // === FASE 1a: proteggi sezioni con ID/classi escluse ===
        $html = self::protect_excluded_sections( $html, $protected_blocks, $counter );

        // === FASE 1b: proteggi sostituzioni personalizzate con placeholder ===
        // I testi con sostituzione preferita vengono rimpiazzati PRIMA di Google
        // così Google non li vede e non li traduce male.
        // Un solo passaggio regex sull'HTML (O(n+m)) con contatore separato da FASE 1.
        $overrides_map    = self::get_overrides_map( $target );
        $override_slots   = array(); // ovr_index => array(leading, trailing, replacement)
        $override_counter = 0;
        if ( ! empty( $overrides_map ) ) {
            $html = preg_replace_callback(
                '/(?<=>)([^<]+)(?=<)/u',
                function ( $m ) use ( $overrides_map, &$override_slots, &$override_counter ) {
                    $text    = $m[1];
                    $trimmed = trim( $text );
                    $lower   = mb_strtolower( $trimmed );
                    if ( isset( $overrides_map[ $lower ] ) ) {
                        $idx                    = $override_counter++;
                        $override_slots[ $idx ] = array(
                            'leading'     => mb_strlen( $text ) - mb_strlen( ltrim( $text ) ),
                            'trailing'    => mb_strlen( $text ) - mb_strlen( rtrim( $text ) ),
                            'replacement' => $overrides_map[ $lower ],
                        );
                        return '<!--WPAT_OVERRIDE_' . $idx . '-->';
                    }
                    return $text;
                },
                $html
            ) ?? $html;
        }

        // === FASE 2: raccogli testi traducibili ===
        $texts_to_translate = array();

        preg_match_all( '/(?<=>)([^<]{2,})(?=<)/u', $html, $text_matches );
        if ( ! empty( $text_matches[1] ) ) {
            foreach ( $text_matches[1] as $t ) {
                $trimmed = trim( $t );
                if ( self::is_translatable( $trimmed ) && ! isset( $excluded_map[ mb_strtolower( $trimmed ) ] ) ) {
                    $texts_to_translate[ $trimmed ] = true;
                }
            }
        }

        preg_match_all( '/\b(?:alt|title|placeholder)="([^"]{2,})"/iu', $html, $attr_matches );
        if ( ! empty( $attr_matches[1] ) ) {
            foreach ( $attr_matches[1] as $t ) {
                $trimmed = trim( $t );
                if ( self::is_translatable( $trimmed ) && ! isset( $excluded_map[ mb_strtolower( $trimmed ) ] ) ) {
                    $texts_to_translate[ $trimmed ] = true;
                }
            }
        }

        // Raccoglie meta description (description + og:description + twitter:description)
        preg_match_all(
            '/<meta\s[^>]*\bname=["\'](?:description|twitter:description)["\'][^>]*\bcontent=["\']([^"\']{2,})["\'][^>]*>/iu',
            $html,
            $meta_matches_name
        );
        preg_match_all(
            '/<meta\s[^>]*\bcontent=["\']([^"\']{2,})["\'][^>]*\bname=["\'](?:description|twitter:description)["\'][^>]*>/iu',
            $html,
            $meta_matches_name_rev
        );
        preg_match_all(
            '/<meta\s[^>]*\bproperty=["\']og:description["\'][^>]*\bcontent=["\']([^"\']{2,})["\'][^>]*>/iu',
            $html,
            $meta_matches_og
        );
        preg_match_all(
            '/<meta\s[^>]*\bcontent=["\']([^"\']{2,})["\'][^>]*\bproperty=["\']og:description["\'][^>]*>/iu',
            $html,
            $meta_matches_og_rev
        );
        $all_meta_texts = array_merge(
            $meta_matches_name[1] ?? array(),
            $meta_matches_name_rev[1] ?? array(),
            $meta_matches_og[1] ?? array(),
            $meta_matches_og_rev[1] ?? array()
        );
        foreach ( $all_meta_texts as $t ) {
            $trimmed = trim( $t );
            if ( self::is_translatable( $trimmed ) && ! isset( $excluded_map[ mb_strtolower( $trimmed ) ] ) ) {
                $texts_to_translate[ $trimmed ] = true;
            }
        }

        if ( ! empty( $texts_to_translate ) ) {

            // === FASE 3: traduzione batch (1 sola chiamata API) ===
            $unique_texts = array_keys( $texts_to_translate );
            $translations = WPAT_Translator::translate_batch( $unique_texts, $source, $target );

            // === FASE 4: reinserimento testi tra tag ===
            $html = preg_replace_callback(
                '/(?<=>)([^<]{2,})(?=<)/u',
                function ( $matches ) use ( $translations, $excluded_map ) {
                    $original = $matches[1];
                    $trimmed  = trim( $original );
                    // Priorità assoluta: parole escluse non vengono mai sostituite
                    if ( isset( $excluded_map[ mb_strtolower( $trimmed ) ] ) ) {
                        return $original;
                    }
                    if ( isset( $translations[ $trimmed ] ) && $translations[ $trimmed ] !== $trimmed ) {
                        $leading  = mb_strlen( $original ) - mb_strlen( ltrim( $original ) );
                        $trailing = mb_strlen( $original ) - mb_strlen( rtrim( $original ) );
                        return str_repeat( ' ', $leading )
                             . $translations[ $trimmed ]
                             . str_repeat( ' ', $trailing );
                    }
                    return $original;
                },
                $html
            ) ?? $html;

            // === FASE 5: reinserimento attributi ===
            $html = preg_replace_callback(
                '/(\b(?:alt|title|placeholder)=")([^"]{2,})(")/iu',
                function ( $matches ) use ( $translations, $excluded_map ) {
                    $trimmed = trim( $matches[2] );
                    // Priorità assoluta: parole escluse non vengono mai sostituite
                    if ( isset( $excluded_map[ mb_strtolower( $trimmed ) ] ) ) {
                        return $matches[0];
                    }
                    if ( isset( $translations[ $trimmed ] ) && $translations[ $trimmed ] !== $trimmed ) {
                        return $matches[1] . esc_attr( $translations[ $trimmed ] ) . $matches[3];
                    }
                    return $matches[0];
                },
                $html
            ) ?? $html;
            // === FASE 5b: reinserimento meta description (description, og:description, twitter:description) ===
            $html = preg_replace_callback(
                '/<meta(\s[^>]*)\bcontent=(["\'])([^"\']{2,})\2([^>]*)>/iu',
                function ( $matches ) use ( $translations, $excluded_map ) {
                    // Controlla se questo tag meta è una description
                    $all_attrs = $matches[1] . $matches[4];
                    $is_desc   = preg_match(
                        '/\b(?:name|property)=["\'](?:description|og:description|twitter:description)["\']/i',
                        $all_attrs
                    );
                    if ( ! $is_desc ) {
                        return $matches[0];
                    }
                    $trimmed = trim( $matches[3] );
                    // Priorità assoluta: parole escluse non vengono mai sostituite
                    if ( isset( $excluded_map[ mb_strtolower( $trimmed ) ] ) ) {
                        return $matches[0];
                    }
                    if ( isset( $translations[ $trimmed ] ) && $translations[ $trimmed ] !== $trimmed ) {
                        return '<meta' . $matches[1] . 'content=' . $matches[2]
                            . esc_attr( $translations[ $trimmed ] )
                            . $matches[2] . $matches[4] . '>';
                    }
                    return $matches[0];
                },
                $html
            ) ?? $html;
        }

        // === FASE 6: ripristina script e style originali ===
        foreach ( $protected_blocks as $i => $block ) {
            $html = str_replace( '<!--WPAT_PROTECTED_' . $i . '-->', $block, $html );
        }

        // === FASE 6b: ripristina placeholder sostituzioni personalizzate ===
        // I placeholder WPAT_OVERRIDE_* vengono rimpiazzati con la traduzione preferita
        if ( ! empty( $override_slots ) ) {
            foreach ( $override_slots as $idx => $slot ) {
                $replacement = str_repeat( ' ', $slot['leading'] )
                             . $slot['replacement']
                             . str_repeat( ' ', $slot['trailing'] );
                $html = str_replace( '<!--WPAT_OVERRIDE_' . $idx . '-->', $replacement, $html );
            }
        }
        // Cleanup: rimuovi eventuali placeholder override orfani (sicurezza)
        if ( ! empty( $override_slots ) ) {
            $html = preg_replace( '/<!--WPAT_OVERRIDE_\d+-->/', '', $html );
        }
        return $html;
    }

    private static function get_excluded_words(): array {
        static $cache = null;
        if ( $cache !== null ) {
            return $cache;
        }
        $raw = get_option( 'wpat_excluded_words', '' );
        if ( empty( trim( $raw ) ) ) {
            $cache = array();
            return $cache;
        }
        $result = array();
        foreach ( explode( "\n", $raw ) as $line ) {
            $word = trim( $line );
            if ( $word !== '' ) {
                $result[] = $word;
            }
        }
        $cache = $result;
        return $cache;
    }

    /**
     * Restituisce la lista dei selettori CSS (ID/classi) da escludere dalla traduzione.
     * Formato: uno per riga, es. "#my-id", ".my-class", "my-class".
     *
     * @return array{ids: string[], classes: string[]}
     */
    private static function get_excluded_selectors(): array {
        static $cache = null;
        if ( $cache !== null ) {
            return $cache;
        }
        $raw = get_option( 'wpat_excluded_selectors', '' );
        $ids     = array();
        $classes = array();
        if ( ! empty( trim( $raw ) ) ) {
            foreach ( explode( "\n", $raw ) as $line ) {
                $sel = trim( $line );
                if ( $sel === '' ) {
                    continue;
                }
                if ( $sel[0] === '#' ) {
                    $id = substr( $sel, 1 );
                    if ( $id !== '' ) {
                        $ids[] = $id;
                    }
                } elseif ( $sel[0] === '.' ) {
                    $cls = substr( $sel, 1 );
                    if ( $cls !== '' ) {
                        $classes[] = $cls;
                    }
                } else {
                    // Senza prefisso: tratta come classe
                    $classes[] = $sel;
                }
            }
        }
        $cache = array( 'ids' => $ids, 'classes' => $classes );
        return $cache;
    }

    /**
     * Protegge le sezioni HTML con ID/classi escluse dalla traduzione.
     * Sostituisce il contenuto degli elementi corrispondenti con placeholder.
     *
     * @param string $html              L'HTML da processare.
     * @param array  $protected_blocks  Array dei blocchi protetti (per riferimento).
     * @param int    $counter           Contatore placeholder (per riferimento).
     * @return string L'HTML con le sezioni escluse protette.
     */
    private static function protect_excluded_sections( string $html, array &$protected_blocks, int &$counter ): string {
        $selectors = self::get_excluded_selectors();

        if ( empty( $selectors['ids'] ) && empty( $selectors['classes'] ) ) {
            return $html;
        }

        // Costruisce un pattern regex che matcha tag di apertura con ID o classi escluse.
        // Usa un approccio a due fasi:
        // 1. Trova il tag di apertura con l'attributo corrispondente
        // 2. Usa un parser per trovare il tag di chiusura corrispondente (gestisce nidificazione)
        $patterns = array();

        foreach ( $selectors['ids'] as $id ) {
            $id_escaped = preg_quote( $id, '/' );
            // id="value" o id='value'
            $patterns[] = '\\bid=["\']' . $id_escaped . '["\']';
        }

        foreach ( $selectors['classes'] as $class ) {
            $cls_escaped = preg_quote( $class, '/' );
            // class="... value ..." — la classe deve essere una parola intera
            $patterns[] = '\\bclass=["\'][^"\']*(?<=\\s|["\'])' . $cls_escaped . '(?=\\s|["\'])[^"\']*["\']';
        }

        if ( empty( $patterns ) ) {
            return $html;
        }

        $combined = implode( '|', $patterns );

        // Trova tutti i tag di apertura con attributi corrispondenti
        // e proteggi l'intero blocco fino al tag di chiusura corrispondente.
        $offset = 0;
        while ( preg_match( '/<([a-z][a-z0-9]*)\b([^>]*(?:' . $combined . ')[^>]*)>/is', $html, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
            $tag_name    = strtolower( $match[1][0] );
            $full_open   = $match[0][0];
            $start_pos   = $match[0][1];
            $after_open  = $start_pos + strlen( $full_open );

            // Cerca il tag di chiusura corrispondente gestendo la nidificazione
            $depth       = 1;
            $search_pos  = $after_open;
            $found_end   = false;

            while ( $depth > 0 && preg_match( '/<(\\/?)(' . preg_quote( $tag_name, '/' ) . ')\\b[^>]*>/is', $html, $inner, PREG_OFFSET_CAPTURE, $search_pos ) ) {
                $is_closing  = ( $inner[1][0] === '/' );
                $inner_pos   = $inner[0][1];
                $inner_len   = strlen( $inner[0][0] );

                if ( $is_closing ) {
                    $depth--;
                    if ( $depth === 0 ) {
                        $end_pos     = $inner_pos + $inner_len;
                        $block       = substr( $html, $start_pos, $end_pos - $start_pos );
                        $placeholder = '<!--WPAT_PROTECTED_' . $counter . '-->';
                        $protected_blocks[ $counter++ ] = $block;
                        $html        = substr_replace( $html, $placeholder, $start_pos, strlen( $block ) );
                        $offset      = $start_pos + strlen( $placeholder );
                        $found_end   = true;
                        break;
                    }
                } else {
                    $depth++;
                }
                $search_pos = $inner_pos + $inner_len;
            }

            if ( ! $found_end ) {
                // Nessun tag di chiusura trovato: avanza oltre il tag di apertura
                $offset = $after_open;
            }
        }

        return $html;
    }



    /**
     * Restituisce la mappa delle sostituzioni personalizzate per una lingua target.
     * Formato opzione: "originale | lang | sostituzione" (una per riga).
     * La mappa è indicizzata per mb_strtolower(originale).
     *
     * @param string $target Codice lingua target (es. 'en').
     * @return array<string,string> Mappa originale_lower => sostituzione.
     */
    private static function get_overrides_map( string $target ): array {
        static $cache = array();
        if ( isset( $cache[ $target ] ) ) {
            return $cache[ $target ];
        }
        $raw = get_option( 'wpat_overrides', '' );
        $map = array();
        if ( ! empty( trim( $raw ) ) ) {
            foreach ( explode( "\n", $raw ) as $line ) {
                $line = trim( $line );
                if ( empty( $line ) ) {
                    continue;
                }
                $parts = array_map( 'trim', explode( '|', $line ) );
                if ( count( $parts ) !== 3 ) {
                    continue;
                }
                list( $original, $lang, $replacement ) = $parts;
                if ( strtolower( $lang ) !== strtolower( $target ) ) {
                    continue;
                }
                if ( $original !== '' && $replacement !== '' ) {
                    $map[ mb_strtolower( $original ) ] = $replacement;
                }
            }
        }
        $cache[ $target ] = $map;
        return $map;
    }

    private static function is_translatable( string $text ): bool {
        if ( strlen( $text ) < 2 )                                      return false;
        if ( ! preg_match( '/\p{L}/u', $text ) )                        return false;
        if ( preg_match( '/^[\d\s\.\,\:\-\_\/\#\@\(\)]+$/', $text ) )   return false;
        if ( preg_match( '/^https?:\/\//i', $text ) )                   return false;
        if ( preg_match( '/^\s*[\{\}\[\]<>\/\\\\]/u', $text ) )         return false;
        if ( preg_match( '/WPAT_PROTECTED/i', $text ) )                 return false;
        if ( preg_match( '/WPAT_OVERRIDE/i', $text ) )                  return false;
        return true;
    }

    // -------------------------------------------------------------------------
    // Selettore lingua — menu di navigazione
    // -------------------------------------------------------------------------

    public static function add_lang_switcher_to_menu( string $items, object $args ): string {
        $location = trim( get_option( 'wpat_menu_locations', '' ) );

        // 'none' = non aggiungere automaticamente a nessun menu
        if ( strtolower( $location ) === 'none' ) {
            return $items;
        }

        // Vuoto = aggiunge a tutti i menu; altrimenti solo al menu specificato
        if ( empty( $location ) || $args->theme_location === $location ) {
            $items .= self::render_switcher_html();
        }
        return $items;
    }

    /**
     * Esegue gli shortcode nelle etichette delle voci di menu.
     * Filtro: nav_menu_item_title (WordPress 5.4+)
     */
    public static function parse_menu_item_shortcode( string $title ): string {
        if ( strpos( $title, '[wpat_' ) !== false ) {
            // Rimuove il tag <a> wrapper che WP aggiunge attorno al titolo
            // e restituisce solo l'output dello shortcode
            return do_shortcode( $title );
        }
        return $title;
    }

    /**
     * Esegue gli shortcode nell'HTML completo della voce di menu.
     * Filtro: walker_nav_menu_start_el — cattura tutto l'<li> generato
     */
    public static function parse_menu_el_shortcode( string $item_output ): string {
        if ( strpos( $item_output, '[wpat_' ) !== false ) {
            // Sostituisce [wpat_flags] o [wpat_switcher] dentro l'<a> del menu
            $item_output = preg_replace_callback(
                '/\[wpat_[^\]]*\]/',
                function( $m ) {
                    return do_shortcode( $m[0] );
                },
                $item_output
            );
        }
        return $item_output;
    }

    // -------------------------------------------------------------------------
    // Shortcode [wpat_flags] — solo bandierine inline cliccabili
    // Uso: [wpat_flags] oppure [wpat_flags size="32"]
    // -------------------------------------------------------------------------

    public static function render_flags_shortcode( array $atts ): string {
        $atts     = shortcode_atts( array( 'size' => '28' ), $atts, 'wpat_flags' );
        $size     = absint( $atts['size'] );
        $langs    = WPAT_Switcher::get_supported_langs();
        $current  = self::$current_lang;
        $base_url = remove_query_arg( 'lang' );

        $html = '<div class="wpat-flags-inline" style="--wpat-flag-size:' . $size . 'px;">';
        foreach ( $langs as $code => $label ) {
            $flag   = WPAT_Switcher::get_flag_emoji( $code );
            $url    = add_query_arg( 'lang', $code, $base_url );
            $active = ( $code === $current ) ? ' wpat-flag-active' : '';
            $html  .= '<a href="' . esc_url( $url ) . '" '
                    . 'class="wpat-flag-btn' . $active . '" '
                    . 'title="' . esc_attr( $label ) . '" '
                    . 'aria-label="' . esc_attr( $label ) . '">';
            $html  .= '<span class="wpat-flag-emoji">' . $flag . '</span>';
            $html  .= '</a>';
        }
        $html .= '</div>';
        return $html;
    }

    // -------------------------------------------------------------------------
    // Shortcode [wpat_select] — dropdown: solo bandiera nel trigger,
    //                            bandiera + nome + spunta nel menu
    // -------------------------------------------------------------------------

    public static function render_select_shortcode( array $atts ): string {
        $langs    = WPAT_Switcher::get_supported_langs();
        $current  = self::$current_lang;
        $base_url = remove_query_arg( 'lang' );

        $current_flag = WPAT_Switcher::get_flag_emoji( $current );

        $html  = '<div class="wpat-select-wrap">';
        // Trigger: solo bandiera + freccia
        $html .= '<button type="button" class="wpat-select-trigger" aria-haspopup="listbox" aria-expanded="false">';
        $html .= '<span class="wpat-select-flag">' . $current_flag . '</span>';
        $html .= '<span class="wpat-select-arrow">&#9660;</span>';
        $html .= '</button>';
        // Dropdown
        $html .= '<ul class="wpat-select-dropdown" role="listbox">';
        foreach ( $langs as $code => $label ) {
            $flag   = WPAT_Switcher::get_flag_emoji( $code );
            $url    = add_query_arg( 'lang', $code, $base_url );
            $active = ( $code === $current );
            $html  .= '<li class="wpat-select-option' . ( $active ? ' wpat-select-active' : '' ) . '" role="option" aria-selected="' . ( $active ? 'true' : 'false' ) . '">';
            $html  .= '<a href="' . esc_url( $url ) . '">';
            $html  .= '<span class="wpat-select-item-flag">' . $flag . '</span>';
            $html  .= '<span class="wpat-select-item-label">' . esc_html( $label ) . '</span>';
            if ( $active ) {
                $html .= '<span class="wpat-select-check">&#10003;</span>';
            }
            $html  .= '</a>';
            $html  .= '</li>';
        }
        $html .= '</ul>';
        $html .= '</div>';
        return $html;
    }

    // -------------------------------------------------------------------------
    // Shortcode [wpat_switcher] — dropdown a tendina con bandiera + nome lingua
    // -------------------------------------------------------------------------

    public static function render_switcher_shortcode( array $atts ): string {
        $langs    = WPAT_Switcher::get_supported_langs();
        $current  = self::$current_lang;
        $base_url = remove_query_arg( 'lang' );

        $current_flag  = WPAT_Switcher::get_flag_emoji( $current );
        $current_label = isset( $langs[ $current ] ) ? $langs[ $current ] : strtoupper( $current );

        $html  = '<div class="wpat-lang-switcher wpat-inline">';
        $html .= '<span class="wpat-current-lang">';
        $html .= '<span class="wpat-flag">' . $current_flag . '</span> ';
        $html .= '<span class="wpat-lang-label">' . esc_html( $current_label ) . '</span>';
        $html .= ' <span class="wpat-arrow">&#9660;</span>';
        $html .= '</span>';
        $html .= '<ul class="wpat-dropdown">';
        foreach ( $langs as $code => $label ) {
            $flag   = WPAT_Switcher::get_flag_emoji( $code );
            $url    = add_query_arg( 'lang', $code, $base_url );
            $active = ( $code === $current ) ? ' wpat-active' : '';
            $html  .= '<li class="wpat-lang-option' . $active . '">';
            $html  .= '<a href="' . esc_url( $url ) . '">';
            $html  .= '<span class="wpat-flag">' . $flag . '</span> ';
            $html  .= '<span class="wpat-lang-label">' . esc_html( $label ) . '</span>';
            $html  .= '</a></li>';
        }
        $html .= '</ul></div>';
        return $html;
    }

    // -------------------------------------------------------------------------
    // Selettore nel menu (versione <li> per nav menu)
    // -------------------------------------------------------------------------

    public static function render_switcher_html(): string {
        $langs    = WPAT_Switcher::get_supported_langs();
        $current  = self::$current_lang;
        $base_url = remove_query_arg( 'lang' );

        $current_flag  = WPAT_Switcher::get_flag_emoji( $current );
        $current_label = isset( $langs[ $current ] ) ? $langs[ $current ] : strtoupper( $current );

        $html  = '<li class="menu-item wpat-lang-switcher">';
        $html .= '<span class="wpat-current-lang">';
        $html .= '<span class="wpat-flag">' . $current_flag . '</span> ';
        $html .= '<span class="wpat-lang-label">' . esc_html( $current_label ) . '</span>';
        $html .= ' <span class="wpat-arrow">&#9660;</span>';
        $html .= '</span>';
        $html .= '<ul class="wpat-dropdown">';
        foreach ( $langs as $code => $label ) {
            $flag   = WPAT_Switcher::get_flag_emoji( $code );
            $url    = add_query_arg( 'lang', $code, $base_url );
            $active = ( $code === $current ) ? ' wpat-active' : '';
            $html  .= '<li class="wpat-lang-option' . $active . '">';
            $html  .= '<a href="' . esc_url( $url ) . '">';
            $html  .= '<span class="wpat-flag">' . $flag . '</span> ';
            $html  .= '<span class="wpat-lang-label">' . esc_html( $label ) . '</span>';
            $html  .= '</a></li>';
        }
        $html .= '</ul></li>';
        return $html;
    }

    // -------------------------------------------------------------------------
    // Assets
    // -------------------------------------------------------------------------

    public static function enqueue_assets(): void {
        wp_enqueue_style( 'wpat-style', WPAT_URL . 'assets/css/wpat-style.css', array(), WPAT_VERSION );
        wp_enqueue_script( 'wpat-script', WPAT_URL . 'assets/js/wpat-script.js', array(), WPAT_VERSION, true );
        $supported_langs = array_keys( WPAT_Switcher::get_supported_langs() );
        wp_localize_script( 'wpat-script', 'wpat_config', array(
            'source_lang'      => get_option( 'wpat_source_lang', 'en' ),
            'auto_detect_lang' => (bool) get_option( 'wpat_auto_detect_lang', 0 ),
            'is_logged_in'     => is_user_logged_in(),
            'supported_langs'  => $supported_langs,
        ) );
    }
}
