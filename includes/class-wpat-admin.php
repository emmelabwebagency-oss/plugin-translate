<?php
/**
 * WPAT_Admin — pannello di configurazione nel backend WordPress
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WPAT_Admin {

    public static function init(): void {
        add_action( 'admin_menu',    array( __CLASS__, 'add_menu' ) );
        add_action( 'admin_init',    array( __CLASS__, 'register_settings' ) );
        add_action( 'admin_post_wpat_flush_cache', array( __CLASS__, 'handle_flush_cache' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
        add_action( 'wp_ajax_wpat_test_api', array( __CLASS__, 'ajax_test_api' ) );
        add_action( 'admin_notices',         array( __CLASS__, 'notice_missing_api_key' ) );
    }

    public static function add_menu(): void {
        add_options_page(
            'WP AutoTranslate',
            'AutoTranslate',
            'manage_options',
            'wp-autotranslate',
            array( __CLASS__, 'render_settings_page' )
        );
    }

    public static function register_settings(): void {
        register_setting( 'wpat_settings', 'wpat_api_key',        array( 'sanitize_callback' => 'sanitize_text_field' ) );
        register_setting( 'wpat_settings', 'wpat_source_lang',    array( 'sanitize_callback' => 'sanitize_key' ) );
        register_setting( 'wpat_settings', 'wpat_languages', array(
            'sanitize_callback' => function( $value ) {
                $lines = explode( "\n", sanitize_textarea_field( $value ) );
                $valid = array();
                foreach ( $lines as $line ) {
                    $line = trim( $line );
                    if ( preg_match( '/^[a-z]{2,10}(-[A-Za-z]{2})?\|.+$/u', $line ) ) {
                        $valid[] = $line;
                    }
                }
                return implode( "\n", $valid );
            },
        ) );
        register_setting( 'wpat_settings', 'wpat_cache_ttl',      array( 'sanitize_callback' => 'absint' ) );
        register_setting( 'wpat_settings', 'wpat_menu_locations',   array( 'sanitize_callback' => 'sanitize_text_field' ) );
        register_setting( 'wpat_settings', 'wpat_auto_detect_lang', array( 'sanitize_callback' => 'absint' ) );
        register_setting( 'wpat_settings', 'wpat_overrides', array(
            'sanitize_callback' => function( $value ) {
                // Valida e normalizza: solo righe con formato "originale | lang | sostituzione"
                $lines = explode( "\n", sanitize_textarea_field( $value ) );
                $valid = array();
                foreach ( $lines as $line ) {
                    $line = trim( $line );
                    if ( empty( $line ) ) {
                        continue;
                    }
                    if ( preg_match( '/^[^|]+\s*\|\s*[a-z]{2,10}(-[A-Za-z]{2})?\s*\|\s*.+$/u', $line ) ) {
                        $valid[] = $line;
                    }
                }
                return implode( "\n", $valid );
            }
        ) );
        add_action( 'update_option_wpat_overrides',       array( __CLASS__, 'on_settings_update' ), 10, 2 );
        register_setting( 'wpat_settings', 'wpat_excluded_words',   array(
            'sanitize_callback' => 'sanitize_textarea_field',
        ) );
        add_action( 'update_option_wpat_excluded_words',  array( __CLASS__, 'on_settings_update' ), 10, 2 );
        register_setting( 'wpat_settings', 'wpat_excluded_selectors', array(
            'sanitize_callback' => function( $value ) {
                // Valida e normalizza: solo righe con formato #id, .classe o nome-classe
                $lines = explode( "\n", sanitize_textarea_field( $value ) );
                $valid = array();
                foreach ( $lines as $line ) {
                    $line = trim( $line );
                    if ( empty( $line ) ) {
                        continue;
                    }
                    // Accetta: #id, .classe, classe (solo caratteri validi per CSS)
                    if ( preg_match( '/^[#.]?[a-zA-Z_-][a-zA-Z0-9_-]*$/', $line ) ) {
                        $valid[] = $line;
                    }
                }
                return implode( "\n", $valid );
            },
        ) );
        add_action( 'update_option_wpat_excluded_selectors', array( __CLASS__, 'on_settings_update' ), 10, 2 );
        // Flush cache anche quando cambiano lingua sorgente o lingue disponibili
        add_action( 'update_option_wpat_source_lang', array( __CLASS__, 'on_settings_update' ), 10, 2 );
        add_action( 'update_option_wpat_languages',   array( __CLASS__, 'on_settings_update' ), 10, 2 );
    }

    public static function handle_flush_cache(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Permesso negato.' );
        }
        check_admin_referer( 'wpat_flush_cache' );
        $count = WPAT_Cache::flush();
        wp_redirect( add_query_arg(
            array( 'page' => 'wp-autotranslate', 'flushed' => $count ),
            admin_url( 'options-general.php' )
        ) );
        exit;
    }

    /**
     * Avviso admin se la chiave API non è configurata.
     * Visibile solo agli amministratori, solo nel backend.
     */
    public static function notice_missing_api_key(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $api_key = get_option( 'wpat_api_key', '' );
        if ( ! empty( trim( $api_key ) ) ) {
            return;
        }
        // Non mostrare il notice nella pagina delle impostazioni del plugin (è già ovvio)
        $screen = get_current_screen();
        if ( $screen && $screen->id === 'settings_page_wp-autotranslate' ) {
            return;
        }
        $settings_url = admin_url( 'options-general.php?page=wp-autotranslate' );
        echo '<div class="notice notice-warning is-dismissible">';
        echo '<p><strong>WP AutoTranslate</strong>: chiave API Google Translate non configurata. ';
        echo '<a href="' . esc_url( $settings_url ) . '">Vai alle impostazioni</a> per abilitare la traduzione automatica.</p>';
        echo '</div>';
    }

    /**
     * AJAX: testa la chiave API traducendo una stringa di prova.
     */
    public static function ajax_test_api(): void {
        check_ajax_referer( 'wpat_test_api', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Permesso negato.' );
        }

        $api_key = get_option( 'wpat_api_key', '' );
        if ( empty( $api_key ) ) {
            wp_send_json_error( 'Chiave API non configurata. Salva le impostazioni prima di testare.' );
        }

        $source = get_option( 'wpat_source_lang', 'en' );
        // Determina la lingua target (la prima diversa dalla sorgente)
        $langs  = WPAT_Switcher::get_supported_langs();
        $target = $source;
        foreach ( $langs as $code => $label ) {
            if ( $code !== $source ) {
                $target = $code;
                break;
            }
        }

        if ( $target === $source ) {
            wp_send_json_error( 'Configura almeno due lingue diverse.' );
        }

        $test_text = ( $source === 'en' ) ? 'Hello, this is a translation test.' : 'Ciao, questo è un test di traduzione.';

        $url  = add_query_arg( 'key', $api_key, 'https://translation.googleapis.com/language/translate/v2' );
        $body = array(
            'q'      => array( $test_text ),
            'source' => $source,
            'target' => $target,
            'format' => 'text',
        );

        $response = wp_remote_post( $url, array(
            'timeout' => 15,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => json_encode( $body ),
        ) );

        if ( is_wp_error( $response ) ) {
            wp_send_json_error( 'Errore di connessione: ' . $response->get_error_message() );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code === 200 && isset( $data['data']['translations'][0]['translatedText'] ) ) {
            $translated = $data['data']['translations'][0]['translatedText'];
            wp_send_json_success( array(
                'original'   => $test_text,
                'translated' => html_entity_decode( $translated, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
                'from'       => $source,
                'to'         => $target,
            ) );
        } else {
            $error_msg = isset( $data['error']['message'] ) ? $data['error']['message'] : 'Risposta API non valida (HTTP ' . $code . ')';
            wp_send_json_error( $error_msg );
        }
    }

    public static function enqueue_admin_assets( string $hook ): void {
        if ( $hook !== 'settings_page_wp-autotranslate' ) {
            return;
        }
        wp_enqueue_style( 'wpat-admin-style', WPAT_URL . 'assets/css/wpat-admin.css', array(), WPAT_VERSION );
        wp_enqueue_script( 'wpat-admin-script', WPAT_URL . 'assets/js/wpat-admin.js', array( 'jquery' ), WPAT_VERSION, true );
        wp_localize_script( 'wpat-admin-script', 'wpat_admin', array(
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'wpat_test_api' ),
        ) );
    }

    public static function render_settings_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $stats = WPAT_Cache::stats();

        if ( isset( $_GET['flushed'] ) && is_numeric( $_GET['flushed'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>Cache svuotata: <strong>' . absint( $_GET['flushed'] ) . '</strong> voci eliminate.</p></div>';
        }
        if ( isset( $_GET['settings-updated'] ) && 'true' === $_GET['settings-updated'] ) {
            echo '<div class="notice notice-success is-dismissible"><p>Impostazioni salvate correttamente.</p></div>';
        }
        ?>
        <div class="wrap wpat-admin-wrap">
            <h1>🌐 WP AutoTranslate</h1>
            <p class="wpat-subtitle">Traduzione automatica con Google Translate API — cache interna su file, nessun dato nel database.</p>

            <div class="wpat-grid">

                <!-- Colonna sinistra: impostazioni -->
                <div class="wpat-card wpat-settings-card">
                    <h2>Impostazioni</h2>
                    <form method="post" action="options.php">
                        <?php settings_fields( 'wpat_settings' ); ?>
                        <table class="form-table">
                            <tr>
                                <th scope="row"><label for="wpat_api_key">Chiave API Google Translate</label></th>
                                <td>
                                    <div style="display:flex;gap:8px;align-items:center;">
                                        <input type="password" id="wpat_api_key" name="wpat_api_key"
                                               value="<?php echo esc_attr( get_option( 'wpat_api_key', '' ) ); ?>"
                                               class="regular-text" autocomplete="off" />
                                        <button type="button" id="wpat-test-btn" class="button button-secondary">
                                            🔍 Testa connessione
                                        </button>
                                    </div>
                                    <div id="wpat-test-result" style="margin-top:8px;display:none;"></div>
                                    <p class="description">
                                        Ottieni la chiave su
                                        <a href="https://console.cloud.google.com/apis/library/translate.googleapis.com" target="_blank">Google Cloud Console</a>
                                        → abilita <strong>Cloud Translation API</strong> → Credenziali → Crea chiave API.
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="wpat_source_lang">Lingua sorgente del sito</label></th>
                                <td>
                                    <select id="wpat_source_lang" name="wpat_source_lang">
                                        <?php
                                        $source  = get_option( 'wpat_source_lang', 'en' );
                                        $options = array(
                                            'en' => '🇬🇧 English',
                                            'it' => '🇮🇹 Italiano',
                                            'fr' => '🇫🇷 Français',
                                            'de' => '🇩🇪 Deutsch',
                                            'es' => '🇪🇸 Español',
                                            'pt' => '🇵🇹 Português',
                                        );
                                        foreach ( $options as $code => $label ) {
                                            printf(
                                                '<option value="%s"%s>%s</option>',
                                                esc_attr( $code ),
                                                selected( $source, $code, false ),
                                                esc_html( $label )
                                            );
                                        }
                                        ?>
                                    </select>
                                    <p class="description">La lingua in cui è scritto il tuo sito.</p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label>Lingue disponibili</label></th>
                                <td>
                                    <?php
                                    $all_langs = array(
                                        'af'    => 'Afrikaans',
                                        'sq'    => 'Albanese',
                                        'am'    => 'Amarico',
                                        'ar'    => 'عربي (Arabo)',
                                        'hy'    => 'Armeno',
                                        'az'    => 'Azerbaigiano',
                                        'eu'    => 'Basco',
                                        'be'    => 'Bielorusso',
                                        'bn'    => 'Bengalese',
                                        'bs'    => 'Bosniaco',
                                        'bg'    => 'Bulgaro',
                                        'ca'    => 'Catalano',
                                        'ceb'   => 'Cebuano',
                                        'cs'    => 'Čeština (Ceco)',
                                        'zh'    => '中文 (Cinese semplificato)',
                                        'zh-TW' => '中文繁體 (Cinese tradizionale)',
                                        'ko'    => '한국어 (Coreano)',
                                        'hr'    => 'Hrvatski (Croato)',
                                        'da'    => 'Dansk (Danese)',
                                        'he'    => 'עברית (Ebraico)',
                                        'en'    => 'English (Inglese)',
                                        'et'    => 'Eesti (Estone)',
                                        'fi'    => 'Suomi (Finlandese)',
                                        'fr'    => 'Français',
                                        'gl'    => 'Galego (Galiziano)',
                                        'cy'    => 'Cymraeg (Gallese)',
                                        'ka'    => 'Georgiano',
                                        'ja'    => '日本語 (Giapponese)',
                                        'el'    => 'Ελληνικά (Greco)',
                                        'gu'    => 'Gujarati',
                                        'ht'    => 'Haitiano',
                                        'hi'    => 'हिन्दी (Hindi)',
                                        'id'    => 'Bahasa Indonesia',
                                        'ga'    => 'Gaeilge (Irlandese)',
                                        'is'    => 'Íslenska (Islandese)',
                                        'it'    => 'Italiano',
                                        'kn'    => 'Kannada',
                                        'kk'    => 'Kazako',
                                        'km'    => 'Khmer',
                                        'la'    => 'Latina',
                                        'lv'    => 'Latviešu (Lettone)',
                                        'lt'    => 'Lietuvių (Lituano)',
                                        'mk'    => 'Macedone',
                                        'ms'    => 'Bahasa Melayu (Malese)',
                                        'ml'    => 'Malayalam',
                                        'mt'    => 'Malti (Maltese)',
                                        'mr'    => 'Marathi',
                                        'mn'    => 'Mongolo',
                                        'ne'    => 'Nepalese',
                                        'nl'    => 'Nederlands (Olandese)',
                                        'no'    => 'Norsk (Norvegese)',
                                        'fa'    => 'فارسی (Persiano)',
                                        'pl'    => 'Polski (Polacco)',
                                        'pt'    => 'Português',
                                        'pa'    => 'Punjabi',
                                        'ro'    => 'Română (Rumeno)',
                                        'ru'    => 'Русский (Russo)',
                                        'sr'    => 'Srpski (Serbo)',
                                        'sk'    => 'Slovenčina (Slovacco)',
                                        'sl'    => 'Slovenščina (Sloveno)',
                                        'so'    => 'Somalo',
                                        'es'    => 'Español (Spagnolo)',
                                        'sw'    => 'Kiswahili (Swahili)',
                                        'sv'    => 'Svenska (Svedese)',
                                        'tl'    => 'Filipino (Tagalog)',
                                        'th'    => 'ไทย (Tailandese)',
                                        'ta'    => 'Tamil',
                                        'te'    => 'Telugu',
                                        'tr'    => 'Türkçe (Turco)',
                                        'uk'    => 'Українська (Ucraino)',
                                        'hu'    => 'Magyar (Ungherese)',
                                        'ur'    => 'اردو (Urdu)',
                                        'uz'    => "O'zbek (Uzbeko)",
                                        'vi'    => 'Tiếng Việt (Vietnamita)',
                                        'yi'    => 'Yiddish',
                                        'zu'    => 'Zulu',
                                    );
                                    $saved_raw   = get_option( 'wpat_languages', "en|English\nit|Italiano" );
                                    $saved_langs = array();
                                    foreach ( explode( "\n", trim( $saved_raw ) ) as $line ) {
                                        $parts = explode( '|', trim( $line ) );
                                        if ( count( $parts ) === 2 && $parts[0] !== '' ) {
                                            $saved_langs[ $parts[0] ] = $parts[1];
                                        }
                                    }
                                    ?>
                                    <input type="hidden" id="wpat_languages" name="wpat_languages"
                                           value="<?php echo esc_attr( $saved_raw ); ?>" />
                                    <div id="wpat-lang-active" style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:8px;min-height:32px;padding:6px;border:1px solid #ddd;border-radius:4px;background:#fafafa;">
                                        <?php if ( empty( $saved_langs ) ) : ?>
                                            <span style="color:#999;font-size:0.9em;">Nessuna lingua selezionata.</span>
                                        <?php else : ?>
                                            <?php foreach ( $saved_langs as $code => $label ) : ?>
                                                <span class="wpat-lang-badge" data-code="<?php echo esc_attr( $code ); ?>"
                                                      style="display:inline-flex;align-items:center;gap:4px;background:#0073aa;color:#fff;padding:3px 8px;border-radius:12px;font-size:0.85em;">
                                                    <strong><?php echo esc_html( $code ); ?></strong>
                                                    <span style="opacity:.8"><?php echo esc_html( $label ); ?></span>
                                                    <button type="button" class="wpat-lang-remove" title="Rimuovi"
                                                            style="background:none;border:none;color:#fff;cursor:pointer;font-size:1em;padding:0 0 0 4px;line-height:1;">&#x2715;</button>
                                                </span>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </div>
                                    <div style="display:flex;gap:6px;align-items:center;">
                                        <select id="wpat-lang-add-select" style="max-width:280px;">
                                            <option value="">-- Seleziona lingua --</option>
                                            <?php foreach ( $all_langs as $code => $label ) : ?>
                                                <option value="<?php echo esc_attr( $code ); ?>"
                                                        data-label="<?php echo esc_attr( $label ); ?>">
                                                    <?php echo esc_html( $code . ' — ' . $label ); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="button" id="wpat-lang-add-btn" class="button">+ Aggiungi</button>
                                    </div>
                                    <p class="description" style="margin-top:6px;">La lingua sorgente del sito è sempre inclusa automaticamente.</p>
                                    <script>
                                    (function(){
                                        var select = document.getElementById('wpat-lang-add-select');
                                        var addBtn = document.getElementById('wpat-lang-add-btn');
                                        var active = document.getElementById('wpat-lang-active');
                                        var hidden = document.getElementById('wpat_languages');
                                        function escapeHtml(t){var d=document.createElement('div');d.textContent=t;return d.innerHTML;}
                                        function updateHidden(){
                                            var lines=[];
                                            active.querySelectorAll('.wpat-lang-badge').forEach(function(b){
                                                lines.push(b.getAttribute('data-code')+'|'+b.querySelector('span').textContent.trim());
                                            });
                                            hidden.value=lines.join('\n');
                                        }
                                        function addBadge(code,label){
                                            var ph=active.querySelector('span[style*="color:#999"]');
                                            if(ph)ph.remove();
                                            var badge=document.createElement('span');
                                            badge.className='wpat-lang-badge';
                                            badge.setAttribute('data-code',code);
                                            badge.style.cssText='display:inline-flex;align-items:center;gap:4px;background:#0073aa;color:#fff;padding:3px 8px;border-radius:12px;font-size:0.85em;';
                                            badge.innerHTML='<strong>'+escapeHtml(code)+'</strong> <span style="opacity:.8">'+escapeHtml(label)+'</span> <button type="button" class="wpat-lang-remove" title="Rimuovi" style="background:none;border:none;color:#fff;cursor:pointer;font-size:1em;padding:0 0 0 4px;line-height:1;">&#x2715;</button>';
                                            badge.querySelector('.wpat-lang-remove').addEventListener('click',function(){
                                                badge.remove();
                                                if(!active.querySelector('.wpat-lang-badge'))active.innerHTML='<span style="color:#999;font-size:0.9em;">Nessuna lingua selezionata.</span>';
                                                updateHidden();
                                            });
                                            active.appendChild(badge);
                                            updateHidden();
                                        }
                                        addBtn.addEventListener('click',function(){
                                            var opt=select.options[select.selectedIndex];
                                            if(!opt||!opt.value)return;
                                            if(active.querySelector('[data-code="'+CSS.escape(opt.value)+'"]'))return;
                                            addBadge(opt.value,opt.getAttribute('data-label'));
                                            select.selectedIndex=0;
                                        });
                                        active.querySelectorAll('.wpat-lang-remove').forEach(function(btn){
                                            btn.addEventListener('click',function(){
                                                var badge=btn.closest('.wpat-lang-badge');
                                                badge.remove();
                                                if(!active.querySelector('.wpat-lang-badge'))active.innerHTML='<span style="color:#999;font-size:0.9em;">Nessuna lingua selezionata.</span>';
                                                updateHidden();
                                            });
                                        });
                                    })();
                                    </script>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="wpat_cache_ttl">Durata cache (giorni)</label></th>
                                <td>
                                    <input type="number" id="wpat_cache_ttl" name="wpat_cache_ttl"
                                           value="<?php echo esc_attr( get_option( 'wpat_cache_ttl', 30 ) ); ?>"
                                           min="0" max="365" class="small-text" />
                                    <p class="description">0 = cache permanente (non scade mai). Consigliato: 30.</p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="wpat_menu_locations">Posizione menu</label></th>
                                <td>
                                    <input type="text" id="wpat_menu_locations" name="wpat_menu_locations"
                                           value="<?php echo esc_attr( get_option( 'wpat_menu_locations', '' ) ); ?>"
                                           class="regular-text" placeholder="primary" />
                                    <p class="description">
                                        Il <code>theme_location</code> del menu (es. <code>primary</code>).<br>
                                        <strong>Lascia vuoto</strong> per aggiungerlo automaticamente a tutti i menu.<br>
                                        Scrivi <code>none</code> per <strong>non aggiungerlo ad alcun menu</strong> (usa solo gli shortcode).
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">Rilevamento lingua browser</th>
                                <td>
                                    <label>
                                        <input type="checkbox" id="wpat_auto_detect_lang" name="wpat_auto_detect_lang" value="1"
                                               <?php checked( 1, get_option( 'wpat_auto_detect_lang', 0 ) ); ?> />
                                        <strong>Attiva rilevamento automatico</strong>
                                    </label>
                                    <p class="description">
                                        Se abilitato, alla <strong>prima visita</strong> del visitatore il plugin rileva la lingua del browser (<code>navigator.language</code>)
                                        e reindirizza automaticamente alla lingua corrispondente (se disponibile).<br>
                                        Se la lingua del browser non è tra quelle configurate, viene usata la <strong>lingua di default</strong> del sito.<br>
                                        Il reindirizzamento avviene <strong>una sola volta per sessione</strong> — non interferisce con la scelta manuale dell'utente.
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="wpat_excluded_words">Parole da NON tradurre</label></th>
                                <td>
                                    <textarea id="wpat_excluded_words" name="wpat_excluded_words" rows="6" class="large-text"><?php
                                        echo esc_textarea( get_option( 'wpat_excluded_words', '' ) );
                                    ?></textarea>
                                    <p class="description">
                                        Una parola o frase per riga. Queste verranno lasciate <strong>nella lingua originale</strong>, senza traduzione.<br>
                                        Utile per nomi di prodotto, brand, termini tecnici, sigle.<br>
                                        Esempio: <code>Weco</code> &nbsp;·&nbsp; <code>IP66</code> &nbsp;·&nbsp; <code>Plug &amp; Play</code> &nbsp;·&nbsp; <code>Download</code>
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="wpat_overrides">Sostituzioni personalizzate</label></th>
                                <td>
                                    <textarea id="wpat_overrides" name="wpat_overrides" rows="8" class="large-text"><?php
                                        echo esc_textarea( get_option( 'wpat_overrides', '' ) );
                                    ?></textarea>
                                    <p class="description">
                                        Sostituisci una traduzione automatica con una tua preferita.<br>
                                        Formato: <code>testo nella lingua del sito | codice lingua target | tua traduzione preferita</code><br>
                                        <strong>Esempio:</strong> sito in italiano, vuoi che "prodotti" in inglese sia "products" invece di "libri": <code>prodotti | en | products</code><br>
                                        Una riga per sostituzione. Il confronto è case-insensitive.<br>
                                        <strong>Nota:</strong> le righe con formato errato vengono ignorate automaticamente.<br>
                                        Esempi:<br>
                                        <code>prodotti | en | products</code> &nbsp;·&nbsp;
                                        <code>Chirurgia Plastica | en | Plastic Surgery</code> &nbsp;·&nbsp;
                                        <code>prodotti | fr | produits</code>
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><label for="wpat_excluded_selectors">Sezioni da NON tradurre</label></th>
                                <td>
                                    <textarea id="wpat_excluded_selectors" name="wpat_excluded_selectors" rows="6" class="large-text"><?php
                                        echo esc_textarea( get_option( 'wpat_excluded_selectors', '' ) );
                                    ?></textarea>
                                    <p class="description">
                                        Inserisci gli <strong>ID</strong> o le <strong>classi CSS</strong> delle sezioni HTML da escludere dalla traduzione.<br>
                                        Un selettore per riga. Formato:<br>
                                        &bull; <code>#mio-id</code> — esclude l'elemento con <code>id="mio-id"</code><br>
                                        &bull; <code>.mia-classe</code> — esclude gli elementi con <code>class="mia-classe"</code><br>
                                        &bull; <code>mia-classe</code> — equivalente a <code>.mia-classe</code> (il punto &egrave; opzionale)<br>
                                        <strong>Esempio:</strong><br>
                                        <code>#footer-contacts</code><br>
                                        <code>.no-translate</code><br>
                                        <code>brand-name</code><br>
                                        <br>
                                        L'intero contenuto dell'elemento (inclusi i sotto-elementi) verr&agrave; preservato nella lingua originale.
                                    </p>
                                </td>
                            </tr>
                        </table>
                        <?php submit_button( 'Salva impostazioni' ); ?>
                    </form>
                </div>

                <!-- Colonna destra -->
                <div class="wpat-sidebar">

                    <div class="wpat-card wpat-cache-card">
                        <h2>Stato cache</h2>
                        <div class="wpat-stat-row">
                            <span class="wpat-stat-label">Voci in cache</span>
                            <span class="wpat-stat-value"><?php echo number_format( $stats['entries'] ); ?></span>
                        </div>
                        <div class="wpat-stat-row">
                            <span class="wpat-stat-label">Dimensione totale</span>
                            <span class="wpat-stat-value"><?php echo $stats['size_kb']; ?> KB</span>
                        </div>
                        <div class="wpat-stat-row">
                            <span class="wpat-stat-label">Cartella</span>
                            <span class="wpat-stat-value wpat-path"><?php echo esc_html( str_replace( ABSPATH, '/', WPAT_CACHE_DIR ) ); ?></span>
                        </div>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px;">
                            <input type="hidden" name="action" value="wpat_flush_cache" />
                            <?php wp_nonce_field( 'wpat_flush_cache' ); ?>
                            <button type="submit" class="button button-secondary wpat-flush-btn"
                                    onclick="return confirm('Svuotare tutta la cache? Le traduzioni verranno rigenerate alla prossima visita.');">
                                🗑️ Svuota cache
                            </button>
                        </form>
                    </div>

                    <div class="wpat-card wpat-sitemap-card">
                        <h2>Sitemap &amp; SEO</h2>
                        <p style="font-size:0.9em;margin-top:4px;">
                            Il plugin genera automaticamente una sitemap XML dedicata per ogni lingua extra configurata, con i tag <code>hreflang</code> corretti per il posizionamento SEO multilingua.
                        </p>
                        <?php
                        $source_lang  = get_option( 'wpat_source_lang', 'en' );
                        $langs        = WPAT_Switcher::get_supported_langs();
                        $site_url     = trailingslashit( get_option( 'siteurl' ) );
                        $extra_langs  = array_filter( $langs, fn( $code ) => $code !== $source_lang, ARRAY_FILTER_USE_KEY );
                        if ( ! empty( $extra_langs ) ) :
                        ?>
                        <div style="margin:12px 0;">
                            <strong>Sitemap generate per le lingue extra:</strong>
                            <ul style="margin:8px 0 0 0;padding:0;list-style:none;">
                            <?php foreach ( $extra_langs as $code => $label ) :
                                $sitemap_url = $site_url . 'sitemap-lang-' . $code . '.xml';
                            ?>
                                <li style="margin:6px 0;display:flex;align-items:center;gap:8px;">
                                    <code style="background:#f0f0f0;padding:3px 7px;border-radius:4px;font-size:0.88em;"><?php echo esc_html( $sitemap_url ); ?></code>
                                    <a href="<?php echo esc_url( $sitemap_url ); ?>" target="_blank" class="button button-small">Apri ↗</a>
                                </li>
                            <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php else : ?>
                        <p style="font-size:0.9em;color:#888;">Nessuna lingua extra configurata. Aggiungi almeno una lingua extra nel campo "Lingue disponibili" per generare le sitemap.</p>
                        <?php endif; ?>
                    </div>

                    <div class="wpat-card wpat-info-card">
                        <h2>Come funziona</h2>
                        <ol>
                            <li>L'utente clicca su una lingua nel menu.</li>
                            <li>Il plugin raccoglie <strong>tutti i testi</strong> della pagina.</li>
                            <li>Controlla la cache: se esistono, li usa subito.</li>
                            <li>Per i testi mancanti, fa <strong>una sola chiamata batch</strong> all'API.</li>
                            <li>Salva tutto in cache → dalla 2ª visita è <strong>istantaneo</strong>.</li>
                        </ol>
                    </div>

                    <div class="wpat-card wpat-shortcodes-card">
                        <h2>Shortcode disponibili</h2>

                        <p class="wpat-sc-label"><strong>Dropdown a tendina</strong> (bandiera + nome lingua)</p>
                        <div class="wpat-sc-row">
                            <code class="wpat-sc-code" data-copy="[wpat_switcher]">[wpat_switcher]</code>
                            <button type="button" class="wpat-sc-copy button button-small">Copia</button>
                        </div>

                        <p class="wpat-sc-label" style="margin-top:14px;"><strong>Dropdown compatto</strong> (solo bandiera nel trigger, nome + spunta nel menu)</p>
                        <div class="wpat-sc-row">
                            <code class="wpat-sc-code" data-copy="[wpat_select]">[wpat_select]</code>
                            <button type="button" class="wpat-sc-copy button button-small">Copia</button>
                        </div>

                        <p class="wpat-sc-label" style="margin-top:14px;"><strong>Bandierine inline</strong> (solo emoji, cliccabili)</p>
                        <div class="wpat-sc-row">
                            <code class="wpat-sc-code" data-copy="[wpat_flags]">[wpat_flags]</code>
                            <button type="button" class="wpat-sc-copy button button-small">Copia</button>
                        </div>
                        <div class="wpat-sc-row" style="margin-top:6px;">
                            <code class="wpat-sc-code" data-copy='[wpat_flags size="36"]'>[wpat_flags size="36"]</code>
                            <button type="button" class="wpat-sc-copy button button-small">Copia</button>
                        </div>

                        <p class="description" style="margin-top:10px;">
                            Inserisci in qualsiasi pagina, widget Elementor, o come <strong>etichetta di una voce di menu</strong>
                            (Link personalizzato → URL: <code>#</code> → Etichetta: <code>[wpat_flags]</code>).
                        </p>
                    </div>

                </div>
            </div>
        </div>
        <?php
    }
    /**
     * Flag per evitare flush multipli nello stesso salvataggio.
     */
    private static bool $cache_flushed = false;

    /**
     * Callback per update_option_wpat_overrides e update_option_wpat_excluded_words.
     * Svuota la cache solo se il valore è effettivamente cambiato.
     *
     * @param mixed $old_value Valore precedente.
     * @param mixed $new_value Nuovo valore.
     * @return void
     */
    public static function on_settings_update( $old_value, $new_value ): void {
        if ( trim( (string) $old_value ) !== trim( (string) $new_value ) ) {
            self::maybe_flush_caches();
        }
    }

    /**
     * Svuota cache interna e cache esterne una sola volta per richiesta.
     *
     * @return void
     */
    private static function maybe_flush_caches(): void {
        if ( self::$cache_flushed ) {
            return;
        }
        self::$cache_flushed = true;
        WPAT_Cache::flush();
        self::flush_external_caches();
    }

    /**
     * Svuota le cache dei plugin di caching più comuni.
     * Chiamato automaticamente quando le parole escluse o le impostazioni cambiano.
     */
    public static function flush_external_caches(): void {
        // WP Rocket
        if ( function_exists( 'rocket_clean_domain' ) ) {
            rocket_clean_domain();
        }
        // W3 Total Cache
        if ( function_exists( 'w3tc_flush_all' ) ) {
            w3tc_flush_all();
        }
        // WP Super Cache
        if ( function_exists( 'wp_cache_clear_cache' ) ) {
            wp_cache_clear_cache();
        }
        // LiteSpeed Cache (v3 legacy + v4+ nuovo namespace)
        if ( class_exists( 'LiteSpeed_Cache_API' ) && method_exists( 'LiteSpeed_Cache_API', 'purge_all' ) ) {
            LiteSpeed_Cache_API::purge_all();
        } elseif ( class_exists( '\LiteSpeed\Purge' ) && method_exists( '\LiteSpeed\Purge', 'purge_all' ) ) {
            \LiteSpeed\Purge::purge_all();
        }
        // Autoptimize
        if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
            autoptimizeCache::clearall();
        }
        // SG Optimizer (SiteGround)
        if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
            sg_cachepress_purge_cache();
        }
        // Cloudflare (via WordPress plugin - supporta tutte le versioni)
        if ( class_exists( '\CF\WordPress\Hooks' ) || class_exists( 'CF\Integration\DefaultIntegration' ) ) {
            do_action( 'cloudflare_purge_everything' );
        }
        // Cache Enabler
        if ( class_exists( 'Cache_Enabler' ) && method_exists( 'Cache_Enabler', 'clear_total_cache' ) ) {
            Cache_Enabler::clear_total_cache();
        }
        // Breeze (Cloudways)
        if ( class_exists( 'Breeze_Admin' ) ) {
            do_action( 'breeze_clear_all_cache' );
        }
        // Hummingbird
        if ( class_exists( '\Hummingbird\Core\Utils' ) ) {
            do_action( 'wphb_clear_page_cache' );
        }
        // WP Fastest Cache
        if ( function_exists( 'wpfc_clear_all_cache' ) ) {
            wpfc_clear_all_cache();
        }
    }

}
